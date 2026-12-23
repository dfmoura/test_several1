<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Empresa;
use App\Models\Parceiro;
use App\Models\User;
use App\Services\Cadastros\ParceiroExclusaoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Exclusão de PAR sem vínculo — ADR_PARCEIRO_CICLO_VIDA.
 */
class ParceiroExclusaoTest extends TestCase
{
    use RefreshDatabase;

    private const CNPJ = '11222333000181';

    private Empresa $empresa;

    private Empresa $outraEmpresa;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('parceiro.ler', 'web');
        Permission::findOrCreate('parceiro.escrever', 'web');

        $this->empresa = $this->criarEmpresa('EMP-PAX', '00000000000794');
        $this->outraEmpresa = $this->criarEmpresa('EMP-PAX2', '00000000000875');

        $this->user = User::query()->create([
            'codigo' => 'USR-PAX',
            'name' => 'Escritor',
            'email' => 'pax@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->user->givePermissionTo(['parceiro.ler', 'parceiro.escrever']);
        $this->user->empresas()->attach([$this->empresa->id, $this->outraEmpresa->id]);

        Sanctum::actingAs($this->user);
        $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id]);
    }

    private function criarEmpresa(string $codigo, string $cnpj): Empresa
    {
        return Empresa::query()->create([
            'codigo' => $codigo,
            'razao_social' => $codigo,
            'nome_fantasia' => $codigo,
            'cnpj' => $cnpj,
            'situacao' => 'ATIVA',
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function criarParceiro(string $codigo = 'PAR-00901', array $extra = []): Parceiro
    {
        return Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => $codigo,
            'razao_social' => 'Parceiro '.$codigo,
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            ...$extra,
        ]);
    }

    /** @param  array<string, mixed>  $extra */
    private function inserirOrcamento(Parceiro $cliente, array $extra = []): void
    {
        DB::table('orcamentos')->insert([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => 1,
            'codigo' => 'ORC-PAX-001',
            'versao' => 1,
            'parceiro_id' => $cliente->id,
            'cliente_nome' => 'Cliente',
            'status' => 'RASCUNHO',
            'created_at' => now(),
            'updated_at' => now(),
            ...$extra,
        ]);
    }

    private function assertBloqueado(Parceiro $parceiro, string $trecho): void
    {
        $pre = $this->getJson("/api/v1/parceiros/{$parceiro->id}/exclusao-preflight")
            ->assertOk()
            ->assertJsonPath('data.pode_excluir', false);
        $this->assertStringContainsString($trecho, implode('; ', $pre->json('data.bloqueios')));

        $this->deleteJson("/api/v1/parceiros/{$parceiro->id}")
            ->assertStatus(422)
            ->assertJsonValidationErrors('parceiro');
        $this->assertNotSoftDeleted('parceiros', ['id' => $parceiro->id]);
    }

    public function test_exclui_sem_vinculo_audita_e_libera_documento_com_codigo_reservado(): void
    {
        $parceiro = $this->criarParceiro('PAR-00901', ['cnpj_cpf' => self::CNPJ]);
        $parceiro->contatos()->create(['nome' => 'Ana', 'principal' => true]);

        $this->getJson("/api/v1/parceiros/{$parceiro->id}/exclusao-preflight")
            ->assertOk()
            ->assertJsonPath('data.pode_excluir', true)
            ->assertJsonPath('data.bloqueios', []);

        $this->deleteJson("/api/v1/parceiros/{$parceiro->id}")
            ->assertOk()
            ->assertJsonPath('codigo', 'PAR-00901');

        $this->assertSoftDeleted('parceiros', [
            'id' => $parceiro->id,
            'codigo' => 'PAR-00901',
            'situacao' => 'INATIVO',
            'cnpj_cpf' => null,
        ]);
        $this->getJson('/api/v1/parceiros')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/v1/parceiros/{$parceiro->id}")->assertNotFound();

        $audit = AuditLog::query()->where('acao', 'EXCLUIR')->where('entidade', 'parceiro')->firstOrFail();
        $this->assertSame($parceiro->id, (int) $audit->entidade_id);
        $this->assertSame(self::CNPJ, $audit->de['cnpj_cpf']);

        $novo = $this->postJson('/api/v1/parceiros', [
            'tipo_pessoa' => 'PJ',
            'razao_social' => 'Recadastro',
            'cnpj_cpf' => self::CNPJ,
            'papel_cliente' => true,
        ])->assertCreated();
        $this->assertNotSame('PAR-00901', $novo->json('data.codigo'));
    }

    public function test_bloqueia_orcamento_inclusive_ja_excluido(): void
    {
        $parceiro = $this->criarParceiro();
        $this->inserirOrcamento($parceiro);
        $this->assertBloqueado($parceiro, '1 orçamento(s)');

        DB::table('orcamentos')->update(['deleted_at' => now()]);
        $this->assertBloqueado($parceiro, '1 já excluído(s)');
    }

    public function test_bloqueia_vendedor_e_usuario(): void
    {
        $vendedor = $this->criarParceiro('PAR-00902', ['papel_vendedor' => true]);
        $cliente = $this->criarParceiro('PAR-00903', ['vendedor_parceiro_id' => $vendedor->id]);
        $this->assertBloqueado($vendedor, 'como vendedor');

        $this->deleteJson("/api/v1/parceiros/{$cliente->id}")->assertOk();
        $this->getJson("/api/v1/parceiros/{$vendedor->id}/exclusao-preflight")
            ->assertJsonPath('data.pode_excluir', true);

        $this->user->update(['parceiro_id' => $vendedor->id]);
        $this->assertBloqueado($vendedor, 'usuário(s) do sistema');
    }

    public function test_bloqueia_transportadora_no_snapshot_do_orcamento_sem_confundir_ids(): void
    {
        $cliente = $this->criarParceiro('PAR-00904');
        $transportadora = $this->criarParceiro('PAR-00905', ['papel_transportadora' => true]);
        $this->inserirOrcamento($cliente, [
            'input_snapshot' => json_encode(['transportador_id' => (int) ($transportadora->id.'0')]),
        ]);

        $this->getJson("/api/v1/parceiros/{$transportadora->id}/exclusao-preflight")
            ->assertJsonPath('data.pode_excluir', true);

        DB::table('orcamentos')->update([
            'input_snapshot' => json_encode(['transportador_id' => $transportadora->id]),
        ]);
        $this->assertBloqueado($transportadora, 'orçamento(s) como transportadora');
    }

    public function test_bloqueia_fornecedor_no_volume_do_ajuste(): void
    {
        $fornecedor = $this->criarParceiro('PAR-00906', ['papel_fornecedor' => true]);

        $this->adiarChecagemDeFks();
        DB::table('estoque_ajustes')->insert($this->linhaMinima('estoque_ajustes', [
            'empresa_id' => $this->empresa->id,
            'lote_payload' => json_encode([
                ['codigo' => 'A', 'fornecedor_id' => null],
                ['codigo' => 'B', 'fornecedor_id' => $fornecedor->id],
            ]),
        ]));

        $this->assertBloqueado($fornecedor, 'volume deste fornecedor');
    }

    /** Cada vínculo declarado bloqueia de fato, com o próprio rótulo. */
    public function test_cada_vinculo_declarado_bloqueia(): void
    {
        $service = app(ParceiroExclusaoService::class);

        $this->adiarChecagemDeFks();

        foreach (ParceiroExclusaoService::VINCULOS as $i => $vinculo) {
            $parceiro = $this->criarParceiro('PAR-1'.str_pad((string) $i, 4, '0', STR_PAD_LEFT));
            $linha = $this->linhaMinima($vinculo['table'], [$vinculo['column'] => $parceiro->id]);

            DB::beginTransaction();
            try {
                DB::table($vinculo['table'])->insert($linha);
                $avaliacao = $service->avaliar($parceiro);
            } finally {
                DB::rollBack();
            }

            $onde = "{$vinculo['table']}.{$vinculo['column']}";
            $this->assertFalse($avaliacao['pode_excluir'], $onde);
            $this->assertContains("1 {$vinculo['label']}", $avaliacao['bloqueios'], $onde);
        }
    }

    /** Guarda: FK nova para `parceiros` sem decisão de bloqueio quebra este teste. */
    public function test_toda_fk_para_parceiros_esta_mapeada(): void
    {
        $mapeadas = array_map(
            static fn (array $v): string => "{$v['table']}.{$v['column']}",
            ParceiroExclusaoService::VINCULOS
        );
        foreach (ParceiroExclusaoService::SATELITES as $tabela) {
            $mapeadas[] = "{$tabela}.parceiro_id";
        }

        $reais = [];
        foreach (array_column(Schema::getTables(), 'name') as $tabela) {
            foreach (Schema::getForeignKeys($tabela) as $fk) {
                if ($fk['foreign_table'] === 'parceiros') {
                    $reais[] = $tabela.'.'.$fk['columns'][0];
                }
            }
        }

        $this->assertNotEmpty($reais);
        $this->assertEqualsCanonicalizing(array_values(array_unique($reais)), $mapeadas);
    }

    public function test_sem_permissao_403_e_outra_empresa_404(): void
    {
        $alheio = $this->criarParceiro('PAR-00907', ['empresa_id' => $this->outraEmpresa->id]);
        $this->getJson("/api/v1/parceiros/{$alheio->id}/exclusao-preflight")->assertNotFound();
        $this->deleteJson("/api/v1/parceiros/{$alheio->id}")->assertNotFound();
        $this->assertNotSoftDeleted('parceiros', ['id' => $alheio->id]);

        $parceiro = $this->criarParceiro('PAR-00908');
        $this->user->revokePermissionTo('parceiro.escrever');
        $this->getJson("/api/v1/parceiros/{$parceiro->id}/exclusao-preflight")->assertForbidden();
        $this->deleteJson("/api/v1/parceiros/{$parceiro->id}")->assertForbidden();
        $this->assertNotSoftDeleted('parceiros', ['id' => $parceiro->id]);
    }

    /**
     * SQLite ignora desligar FK dentro de transação. Adiar vale até o commit,
     * que não ocorre: RefreshDatabase desfaz a transação do teste.
     */
    private function adiarChecagemDeFks(): void
    {
        DB::statement('PRAGMA defer_foreign_keys = ON');
    }

    /**
     * Preenche só as colunas obrigatórias, para testar o gate sem montar a cadeia inteira.
     *
     * @param  array<string, mixed>  $valores
     * @return array<string, mixed>
     */
    private function linhaMinima(string $tabela, array $valores): array
    {
        foreach (Schema::getColumns($tabela) as $coluna) {
            $nome = $coluna['name'];
            if (array_key_exists($nome, $valores) || $coluna['nullable']
                || $coluna['default'] !== null || $coluna['auto_increment']) {
                continue;
            }
            $valores[$nome] = match (true) {
                $nome === 'empresa_id' => $this->empresa->id,
                in_array($coluna['type_name'], ['integer', 'numeric'], true) => 1,
                in_array($coluna['type_name'], ['date', 'datetime'], true) => now(),
                default => 'X',
            };
        }

        return $valores;
    }
}

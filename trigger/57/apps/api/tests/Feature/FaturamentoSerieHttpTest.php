<?php

namespace Tests\Feature;

use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Série gerencial de faturamento: valores, mercadoria, fuso e permissão. */
class FaturamentoSerieHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Produto $produto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->withoutMiddleware([ThrottleRequests::class, ValidateCsrfToken::class]);
        config([
            'literp.auth.mfa_required' => false,
            'literp.auth.max_usuarios_simultaneos' => 4,
            'literp.licenca.enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);
        $this->seed(RbacSeeder::class);

        $this->user = User::query()->create([
            'name' => 'Admin', 'email' => 'admin-fat-serie@test.local', 'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(), 'role_id' => Role::query()->where('codigo', 'ADMIN')->value('id'),
        ]);
        Empresa::query()->create([
            'codigo' => 'EMP-1', 'cnpj' => '67944764000106', 'razao_social' => 'Lab Ltda',
            'nome_fantasia' => 'Lab', 'crt' => 1, 'ie' => '123456789', 'cep' => '38400440',
            'logradouro' => 'Rua A', 'numero' => '100', 'bairro' => 'Centro',
            'municipio' => 'Uberlandia', 'municipio_ibge' => '3170206', 'uf' => 'MG', 'ativa' => true,
        ]);
        $this->produto = Produto::query()->create([
            'codigo' => 'PRD-1', 'descricao' => 'BOPP', 'ncm' => '39191090', 'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN', 'fator_conversao' => '1', 'origem' => 0, 'csosn' => '102',
            'cfop_saida_padrao' => '5102', 'estoqueavel' => true, 'ativo' => true,
        ]);
        EstoqueSaldo::query()->create(['produto_id' => $this->produto->id, 'qtde' => '50000', 'custo_medio' => '0.06']);

        $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/', 'Accept' => 'application/json']);
        $login = $this->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'SenhaForte1'])->assertOk();
        $nome = (string) config('session.cookie');
        $this->withCookie($nome, (string) $login->getCookie($nome)->getValue());
    }

    public function test_serie_mensal_soma_valor_e_mercadoria_do_fat_confirmado(): void
    {
        $this->faturar($this->produto, '39053344705', '10.00', '100');
        $this->faturar($this->produto, '15350946056', '2.50', '40');

        $hoje = now('America/Sao_Paulo');
        $this->getJson('/api/v1/faturamentos/serie?agrupar=mensal&de='.$hoje->copy()->startOfYear()->toDateString().'&ate='.$hoje->toDateString())
            ->assertOk()
            ->assertJsonPath('fat', 'CONFIRMADO')
            ->assertJsonPath('quantidade_comparavel', true)
            ->assertJsonPath('totais.fats', 2)
            ->assertJsonPath('totais.valor', '1100.00')
            ->assertJsonPath('totais.quantidade', '140')
            ->assertJsonPath('totais.rolos', 0)
            ->assertJsonPath('eixo_valor', 'fat');
    }

    public function test_fuso_sao_paulo_separa_o_dia_comercial(): void
    {
        $fat = $this->faturar($this->produto, '39053344705', '10.00', '10');
        // 08/12 01:30 UTC = 07/12 22:30 em Brasília.
        $fat->forceFill(['confirmado_em' => '2026-12-08 01:30:00'])->save();

        $this->getJson('/api/v1/faturamentos/serie?agrupar=diario&de=2026-12-07&ate=2026-12-07')
            ->assertOk()
            ->assertJsonPath('totais.fats', 1)
            ->assertJsonPath('totais.quantidade', '10')
            ->assertJsonPath('serie.0.periodo', '2026-12-07')
            ->assertJsonPath('serie.0.valor', '100.00');

        $this->getJson('/api/v1/faturamentos/serie?agrupar=diario&de=2026-12-08&ate=2026-12-08')
            ->assertOk()
            ->assertJsonPath('totais.fats', 0)
            ->assertJsonPath('serie.0.valor', '0.00');
    }

    public function test_estorno_sai_da_serie_confirmada_e_entra_no_kpi(): void
    {
        $fat = $this->faturar($this->produto, '11144477735', '4.00', '5');
        $fat->forceFill(['status' => 'ESTORNADO', 'estornado_em' => now()])->save();

        $this->getJson('/api/v1/faturamentos/serie?de='.now('America/Sao_Paulo')->toDateString().'&ate='.now('America/Sao_Paulo')->toDateString())
            ->assertOk()
            ->assertJsonPath('totais.fats', 0)
            ->assertJsonPath('totais.valor', '0.00')
            ->assertJsonPath('totais.estornado', '20.00');
    }

    public function test_filtro_de_produto_usa_quantidade_e_valor_da_linha(): void
    {
        $outro = Produto::query()->create([
            'codigo' => 'PRD-2', 'descricao' => 'Tinta', 'ncm' => '32151900', 'unidade_comercial' => 'KG',
            'unidade_interna' => 'KG', 'fator_conversao' => '1', 'origem' => 0, 'csosn' => '102',
            'cfop_saida_padrao' => '5102', 'estoqueavel' => true, 'ativo' => true,
        ]);
        EstoqueSaldo::query()->create(['produto_id' => $outro->id, 'qtde' => '80', 'custo_medio' => '3']);

        $this->faturar($this->produto, '39053344705', '10.00', '12');
        $this->faturar($outro, '15350946056', '8.00', '3');

        $hoje = now('America/Sao_Paulo')->toDateString();
        $this->getJson('/api/v1/faturamentos/serie?de='.$hoje.'&ate='.$hoje)
            ->assertOk()
            ->assertJsonPath('quantidade_comparavel', false)
            ->assertJsonPath('totais.quantidade', null);

        $this->getJson('/api/v1/faturamentos/serie?de='.$hoje.'&ate='.$hoje.'&produto_id='.$this->produto->id)
            ->assertOk()
            ->assertJsonPath('quantidade_comparavel', true)
            ->assertJsonPath('eixo_valor', 'linhas')
            ->assertJsonPath('totais.fats', 1)
            ->assertJsonPath('totais.quantidade', '12')
            ->assertJsonPath('totais.valor', '120.00')
            ->assertJsonPath('unidade_rotulo', 'UN');
    }

    public function test_nf_autorizada_restringe_a_serie(): void
    {
        $a = $this->faturar($this->produto, '39053344705', '10.00', '1');
        $b = $this->faturar($this->produto, '15350946056', '10.00', '2');
        DocumentoFiscalSaida::query()->where('faturamento_id', $b->id)->update(['status' => 'AUTORIZADO']);

        $hoje = now('America/Sao_Paulo')->toDateString();
        $this->getJson('/api/v1/faturamentos/serie?de='.$hoje.'&ate='.$hoje.'&nf=AUTORIZADO')
            ->assertOk()
            ->assertJsonPath('totais.fats', 1)
            ->assertJsonPath('totais.quantidade', '2');

        $this->assertSame('PLANEJADO', DocumentoFiscalSaida::query()->where('faturamento_id', $a->id)->value('status'));
    }

    public function test_periodo_invertido_e_teto_sao_rejeitados(): void
    {
        $this->getJson('/api/v1/faturamentos/serie?de=2026-12-10&ate=2026-12-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');

        $this->getJson('/api/v1/faturamentos/serie?agrupar=diario&de=2025-01-01&ate=2026-12-31')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');
    }

    public function test_compras_nao_le_a_serie(): void
    {
        $compras = User::query()->create([
            'name' => 'Compras', 'email' => 'compras-serie@test.local', 'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(), 'role_id' => Role::query()->where('codigo', 'COMPRAS')->value('id'),
        ]);
        $login = $this->postJson('/api/v1/auth/login', ['email' => $compras->email, 'password' => 'SenhaForte1'])->assertOk();
        $nome = (string) config('session.cookie');
        $this->withCookie($nome, (string) $login->getCookie($nome)->getValue());

        $this->getJson('/api/v1/faturamentos/serie')->assertForbidden();
    }

    public function test_serie_conta_rolos_sem_somar_com_etiquetas(): void
    {
        EstoqueSaldo::query()->where('produto_id', $this->produto->id)->update(['qtde' => '5000']);
        $v1 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-FAT-1', 'produto_id' => $this->produto->id, 'qtde' => '1000', 'status' => 'DISPONIVEL',
        ]);
        $v2 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-FAT-2', 'produto_id' => $this->produto->id, 'qtde' => '1000', 'status' => 'DISPONIVEL',
        ]);
        $v3 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-FAT-3', 'produto_id' => $this->produto->id, 'qtde' => '500', 'status' => 'DISPONIVEL',
        ]);
        $this->faturar($this->produto, '39053344705', '0.10', '2500', [$v1->id, $v2->id, $v3->id]);
        $this->faturar($this->produto, '15350946056', '10.00', '4');

        $hoje = now('America/Sao_Paulo')->toDateString();
        $this->getJson('/api/v1/faturamentos/serie?de='.$hoje.'&ate='.$hoje)
            ->assertOk()
            ->assertJsonPath('totais.fats', 2)
            ->assertJsonPath('totais.quantidade', '2504')
            ->assertJsonPath('totais.rolos', 3)
            ->assertJsonPath('quantidade_comparavel', true);

        $this->getJson('/api/v1/faturamentos/serie?de='.$hoje.'&ate='.$hoje.'&produto_id='.$this->produto->id)
            ->assertOk()
            ->assertJsonPath('totais.quantidade', '2504')
            ->assertJsonPath('totais.rolos', 3);
    }

    public function test_lista_de_faturamentos_permanece_intacta(): void
    {
        $this->faturar($this->produto, '39053344705', '10.00', '1');

        $this->getJson('/api/v1/faturamentos')
            ->assertOk()
            ->assertJsonPath('resumo.qtd', 1)
            ->assertJsonPath('resumo.total_faturamento', '10.00');
    }

    /**
     * @param  list<int>  $volumeIds
     */
    private function faturar(Produto $produto, string $documento, string $preco, string $qtde, array $volumeIds = []): Faturamento
    {
        $cli = Parceiro::query()->create([
            'codigo' => 'CLI-'.substr($documento, -4).'-'.$produto->id,
            'documento' => $documento,
            'nome' => 'Cliente '.$documento,
            'email' => 'cliente-'.substr($documento, -4).'-'.$produto->id.'@test.local',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'MG',
            'cep' => '38400000',
            'logradouro' => 'Rua B',
            'numero' => '10',
            'bairro' => 'Centro',
            'municipio' => 'Uberlandia',
            'municipio_ibge' => '3170206',
            'ind_ie_dest' => 9,
        ]);
        $item = ['produto_id' => $produto->id, 'qtde' => $qtde, 'preco_unitario' => $preco];
        if ($volumeIds !== []) {
            $item['volume_ids'] = $volumeIds;
        }
        $vendaId = $this->postJson('/api/v1/vendas', [
            'parceiro_id' => $cli->id,
            'tipo_entrega' => 'RETIRAR',
            'itens' => [$item],
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/vendas/{$vendaId}/checkout/dispensar")->assertOk();
        $this->postJson("/api/v1/vendas/{$vendaId}/confirmar")->assertOk();
        $id = $this->postJson("/api/v1/vendas/{$vendaId}/faturar", ['parcelas' => 1])->assertCreated()->json('id');

        return Faturamento::query()->findOrFail($id);
    }
}

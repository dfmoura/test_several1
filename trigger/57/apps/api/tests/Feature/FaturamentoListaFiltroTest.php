<?php

namespace Tests\Feature;

use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\Role;
use App\Models\Titulo;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lista de Emitir NF: filtros e total de faturamento. */
class FaturamentoListaFiltroTest extends TestCase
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
            'literp.licenca.enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);
        $this->seed(RbacSeeder::class);

        $this->user = User::query()->create([
            'name' => 'Admin', 'email' => 'admin-fat-lista@test.local', 'password' => Hash::make('SenhaForte1'),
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
        EstoqueSaldo::query()->create(['produto_id' => $this->produto->id, 'qtde' => '5000', 'custo_medio' => '0.06']);

        $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/', 'Accept' => 'application/json']);
        $login = $this->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'SenhaForte1'])->assertOk();
        $nome = (string) config('session.cookie');
        $this->withCookie($nome, (string) $login->getCookie($nome)->getValue());
    }

    public function test_lista_sem_filtro_preserva_contrato_e_soma_confirmados(): void
    {
        $this->faturarCliente('Cliente Alfa', '39053344705', '10.00');
        $this->faturarCliente('Cliente Beta', '15350946056', '25.50');

        $this->getJson('/api/v1/faturamentos')
            ->assertOk()
            ->assertJsonCount(2, 'faturamentos')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('resumo.total_geral', 2)
            ->assertJsonPath('resumo.qtd', 2)
            ->assertJsonPath('resumo.a_emitir', 2)
            ->assertJsonPath('resumo.total_faturamento', '35.50')
            ->assertJsonPath('resumo.total_estornado', '0.00');
    }

    public function test_filtra_por_busca_nf_pagamento_e_periodo_local(): void
    {
        $alfa = $this->faturarCliente('Cliente Alfa', '39053344705', '10.00');
        $beta = $this->faturarCliente('Cliente Beta', '15350946056', '25.50');

        // 08/12 01:30 UTC = 07/12 22:30 em Brasília.
        $alfa->forceFill(['confirmado_em' => '2026-12-08 01:30:00'])->save();
        $beta->forceFill(['confirmado_em' => '2026-12-08 20:00:00'])->save();
        DocumentoFiscalSaida::query()->where('faturamento_id', $beta->id)->update([
            'status' => 'AUTORIZADO',
            'numero' => 51,
            'autorizado_em' => '2026-12-08 20:10:00',
        ]);
        Titulo::query()->where('faturamento_id', $beta->id)->update([
            'status' => 'BAIXADO',
            'baixado_em' => '2026-12-08 21:00:00',
        ]);

        $this->getJson('/api/v1/faturamentos?q=Alfa')
            ->assertOk()
            ->assertJsonCount(1, 'faturamentos')
            ->assertJsonPath('faturamentos.0.id', $alfa->id)
            ->assertJsonPath('resumo.total_faturamento', '10.00');

        $this->getJson('/api/v1/faturamentos?nf=AUTORIZADO')
            ->assertOk()
            ->assertJsonCount(1, 'faturamentos')
            ->assertJsonPath('faturamentos.0.id', $beta->id)
            ->assertJsonPath('resumo.autorizadas', 1);

        $this->getJson('/api/v1/faturamentos?q=51')
            ->assertOk()
            ->assertJsonPath('faturamentos.0.id', $beta->id);

        $this->getJson('/api/v1/faturamentos?pagamento=ABERTO')
            ->assertOk()
            ->assertJsonCount(1, 'faturamentos')
            ->assertJsonPath('faturamentos.0.id', $alfa->id);

        $this->getJson('/api/v1/faturamentos?de=2026-12-07&ate=2026-12-07')
            ->assertOk()
            ->assertJsonCount(1, 'faturamentos')
            ->assertJsonPath('faturamentos.0.id', $alfa->id)
            ->assertJsonPath('resumo.total_faturamento', '10.00');

        $this->getJson('/api/v1/faturamentos?de=2026-12-08&ate=2026-12-08')
            ->assertOk()
            ->assertJsonCount(1, 'faturamentos')
            ->assertJsonPath('faturamentos.0.id', $beta->id);
    }

    public function test_estorno_sai_do_total_de_faturamento(): void
    {
        $fat = $this->faturarCliente('Cliente Gama', '11144477735', '40.00');
        $fat->forceFill(['status' => 'ESTORNADO', 'estornado_em' => now()])->save();

        $this->getJson('/api/v1/faturamentos?fat=ESTORNADO')
            ->assertOk()
            ->assertJsonCount(1, 'faturamentos')
            ->assertJsonPath('resumo.total_faturamento', '0.00')
            ->assertJsonPath('resumo.total_estornado', '40.00');
    }

    public function test_periodo_invertido_e_rejeitado(): void
    {
        $this->getJson('/api/v1/faturamentos?de=2026-12-10&ate=2026-12-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');
    }

    private function faturarCliente(string $nome, string $documento, string $preco): Faturamento
    {
        $cli = Parceiro::query()->create([
            'codigo' => 'CLI-'.substr($documento, -4),
            'documento' => $documento,
            'nome' => $nome,
            'email' => 'cliente-'.substr($documento, -4).'@test.local',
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
        $vendaId = $this->postJson('/api/v1/vendas', [
            'parceiro_id' => $cli->id,
            'tipo_entrega' => 'RETIRAR',
            'itens' => [['produto_id' => $this->produto->id, 'qtde' => 1, 'preco_unitario' => $preco]],
        ])->assertCreated()->json('id');
        $this->postJson("/api/v1/vendas/{$vendaId}/checkout/dispensar")->assertOk();
        $this->postJson("/api/v1/vendas/{$vendaId}/confirmar")->assertOk();
        $id = $this->postJson("/api/v1/vendas/{$vendaId}/faturar", ['parcelas' => 1])->assertCreated()->json('id');

        return Faturamento::query()->findOrFail($id);
    }
}

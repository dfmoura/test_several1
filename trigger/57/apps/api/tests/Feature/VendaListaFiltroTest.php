<?php

namespace Tests\Feature;

use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\Role;
use App\Models\User;
use App\Models\Venda;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Lista de Vendas: filtros e total do recorte. */
class VendaListaFiltroTest extends TestCase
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
            'name' => 'Admin', 'email' => 'admin-ven-lista@test.local', 'password' => Hash::make('SenhaForte1'),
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

    public function test_lista_sem_filtro_preserva_contrato_e_soma_sem_canceladas(): void
    {
        $this->criarRascunho('Cliente Alfa', '39053344705', '10.00');
        $cancelada = $this->criarRascunho('Cliente Beta', '15350946056', '25.50');
        $this->postJson("/api/v1/vendas/{$cancelada->id}/cancelar")->assertOk();

        $this->getJson('/api/v1/vendas')
            ->assertOk()
            ->assertJsonCount(2, 'vendas')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('resumo.total_geral', 2)
            ->assertJsonPath('resumo.qtd', 2)
            ->assertJsonPath('resumo.em_aberto', 1)
            ->assertJsonPath('resumo.nf_pendente', 0)
            ->assertJsonPath('resumo.total', '10.00')
            ->assertJsonPath('resumo.total_cancelado', '25.50');
    }

    public function test_filtra_por_busca_status_cobranca_e_periodo_local(): void
    {
        $alfa = $this->criarRascunho('Cliente Alfa', '39053344705', '10.00');
        $beta = $this->faturarCliente('Cliente Beta', '15350946056', '25.50');
        $alfa->forceFill([
            'created_at' => '2026-12-08 01:30:00',
            'cobranca_status' => 'PENDENTE',
        ])->save();
        $beta->forceFill(['created_at' => '2026-12-08 20:00:00'])->save();
        DocumentoFiscalSaida::query()->where('faturamento_id', $beta->faturamento->id)->update([
            'status' => 'AUTORIZADO',
            'numero' => 51,
            'autorizado_em' => '2026-12-08 20:10:00',
        ]);

        $this->getJson('/api/v1/vendas?q=Alfa')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $alfa->id)
            ->assertJsonPath('resumo.total', '10.00');

        $this->getJson('/api/v1/vendas?q='.$alfa->codigo)
            ->assertOk()
            ->assertJsonPath('vendas.0.id', $alfa->id);

        $this->getJson('/api/v1/vendas?status=RASCUNHO')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $alfa->id)
            ->assertJsonPath('resumo.em_aberto', 1);

        $this->getJson('/api/v1/vendas?status=FATURADA_NF_OK')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $beta->id)
            ->assertJsonPath('resumo.nf_pendente', 0);

        $this->getJson('/api/v1/vendas?cobranca=PENDENTE')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $alfa->id);

        $this->getJson('/api/v1/vendas?cobranca=DISPENSADA')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $beta->id);

        // 08/12 01:30 UTC = 07/12 22:30 em Brasília.
        $this->getJson('/api/v1/vendas?de=2026-12-07&ate=2026-12-07')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $alfa->id)
            ->assertJsonPath('resumo.total', '10.00');

        $this->getJson('/api/v1/vendas?de=2026-12-08&ate=2026-12-08')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $beta->id);
    }

    public function test_nf_pendente_usa_o_ultimo_faturamento_e_nao_duplica_venda(): void
    {
        $venda = $this->faturarCliente('Cliente Gama', '11144477735', '40.00');

        $this->getJson('/api/v1/vendas?status=FATURADA_NF_PENDENTE')
            ->assertOk()
            ->assertJsonCount(1, 'vendas')
            ->assertJsonPath('vendas.0.id', $venda->id)
            ->assertJsonPath('resumo.qtd', 1)
            ->assertJsonPath('resumo.nf_pendente', 1)
            ->assertJsonPath('resumo.total', '40.00');
    }

    public function test_periodo_invertido_e_rejeitado(): void
    {
        $this->getJson('/api/v1/vendas?de=2026-12-10&ate=2026-12-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');
    }

    private function criarRascunho(string $nome, string $documento, string $preco): Venda
    {
        $cli = $this->cliente($nome, $documento);
        $id = $this->postJson('/api/v1/vendas', [
            'parceiro_id' => $cli->id,
            'tipo_entrega' => 'RETIRAR',
            'itens' => [['produto_id' => $this->produto->id, 'qtde' => 1, 'preco_unitario' => $preco]],
        ])->assertCreated()->json('id');

        return Venda::query()->findOrFail($id);
    }

    private function faturarCliente(string $nome, string $documento, string $preco): Venda
    {
        $venda = $this->criarRascunho($nome, $documento, $preco);
        $this->postJson("/api/v1/vendas/{$venda->id}/checkout/dispensar")->assertOk();
        $this->postJson("/api/v1/vendas/{$venda->id}/confirmar")->assertOk();
        $this->postJson("/api/v1/vendas/{$venda->id}/faturar", ['parcelas' => 1])->assertCreated();

        return $venda->fresh(['faturamento']);
    }

    private function cliente(string $nome, string $documento): Parceiro
    {
        return Parceiro::query()->create([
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
    }
}

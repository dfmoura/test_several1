<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\Role;
use App\Models\User;
use App\Models\Venda;
use App\Services\Checkout\CheckoutLinkService;
use App\Services\Fiscal\NfeSaidaService;
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use App\Services\Frete\FakeSuperFreteClient;
use App\Services\Frete\FreteCotacaoService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** ADR-024 — endereços de entrega do cliente e destino da venda. */
class EnderecoEntregaTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Empresa $empresa;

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
            'name' => 'Admin', 'email' => 'admin-ent@test.local', 'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(), 'role_id' => Role::query()->where('codigo', 'ADMIN')->value('id'),
        ]);
        $this->empresa = Empresa::query()->create([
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

    public function test_cadastro_preserva_valida_e_sincroniza(): void
    {
        $cli = $this->postJson('/api/v1/clientes', $this->cliente([
            'enderecos_entrega' => [$this->endereco(['preferido' => true]), $this->endereco(['apelido' => 'Obra'])],
        ]))->assertOk()->assertJsonCount(2, 'enderecos_entrega')->json();
        $id = $cli['enderecos_entrega'][0]['id'];
        $this->assertSame('24020000', $cli['enderecos_entrega'][0]['cep']);

        $this->postJson('/api/v1/clientes', $this->cliente())->assertOk()->assertJsonCount(2, 'enderecos_entrega');

        $this->postJson('/api/v1/clientes', $this->cliente([
            'enderecos_entrega' => [$this->endereco(['uf' => 'SP', 'municipio_ibge' => '3550308'])],
        ]))->assertStatus(422)->assertJsonValidationErrors('enderecos_entrega.0.uf');
        $this->postJson('/api/v1/clientes', $this->cliente([
            'enderecos_entrega' => [$this->endereco(['municipio_ibge' => '3550308'])],
        ]))->assertStatus(422)->assertJsonValidationErrors('enderecos_entrega.0.municipio_ibge');
        $this->postJson('/api/v1/clientes', $this->cliente([
            'enderecos_entrega' => [$this->endereco(['preferido' => true]), $this->endereco(['preferido' => true])],
        ]))->assertStatus(422);

        $this->postJson('/api/v1/clientes', $this->cliente([
            'enderecos_entrega' => [$this->endereco(['id' => $id, 'apelido' => 'Filial'])],
        ]))->assertOk()->assertJsonCount(1, 'enderecos_entrega')->assertJsonPath('enderecos_entrega.0.id', $id);

        $this->postJson("/api/v1/clientes/{$cli['id']}/enderecos-entrega", $this->endereco(['apelido' => 'Loja']))->assertCreated();
        $this->getJson('/api/v1/clientes')->assertOk()->assertJsonCount(2, 'clientes.0.enderecos_entrega');
    }

    public function test_venda_guarda_copia_e_troca_descarta_frete(): void
    {
        $cli = $this->postJson('/api/v1/clientes', $this->cliente(['enderecos_entrega' => [$this->endereco()]]))->json();
        $endId = $cli['enderecos_entrega'][0]['id'];
        $frete = ['servico_id' => 1, 'servico_nome' => 'PAC', 'transportadora' => 'Correios', 'preco' => '20.00'];

        $this->postJson('/api/v1/vendas', $this->venda($cli['id'], 'RETIRAR', ['endereco_entrega_id' => $endId]))
            ->assertCreated()->assertJsonPath('endereco_entrega', null);
        $this->postJson('/api/v1/vendas', $this->venda($cli['id'], 'PROPRIA'))
            ->assertCreated()->assertJsonPath('endereco_entrega', null);

        $outro = Parceiro::query()->create(['codigo' => 'CLI-X', 'documento' => '24941974816', 'nome' => 'Outro', 'papel' => 'CLIENTE', 'ativo' => true, 'uf' => 'RJ']);
        $this->postJson('/api/v1/vendas', $this->venda($outro->id, 'PROPRIA', ['endereco_entrega_id' => $endId]))
            ->assertStatus(422)->assertJsonValidationErrors('endereco_entrega_id');

        $cot = new FreteCotacaoService(new FakeSuperFreteClient);
        $this->assertSame('24020000', $cot->cotar(['parceiro_id' => $cli['id'], 'n_rolos' => 1, 'endereco_entrega_id' => $endId])['destino_cep']);
        $this->assertSame('20040002', $cot->cotar(['parceiro_id' => $cli['id'], 'n_rolos' => 1])['destino_cep']);

        $vendaId = $this->postJson('/api/v1/vendas', $this->venda($cli['id'], 'TERCEIROS', ['endereco_entrega_id' => $endId, 'frete' => $frete]))
            ->assertCreated()->assertJsonPath('endereco_entrega.cep', '24020000')->json('id');

        $checkout = app(CheckoutLinkService::class);
        $link = $checkout->gerarLinkFrete(Venda::find($vendaId), [$frete]);
        $this->assertSame('Icarai · Niteroi/RJ', $checkout->resolverPublico($link['token'])['entrega']);

        $this->postJson('/api/v1/clientes', $this->cliente(['enderecos_entrega' => []]))->assertOk();
        $this->getJson("/api/v1/vendas/{$vendaId}")->assertOk()->assertJsonPath('endereco_entrega.cep', '24020000');
        $this->assertSame('24020000', $cot->cotar(['parceiro_id' => $cli['id'], 'n_rolos' => 1, 'venda_id' => $vendaId])['destino_cep']);

        $this->putJson("/api/v1/vendas/{$vendaId}", ['endereco_entrega_id' => null])
            ->assertOk()->assertJsonPath('endereco_entrega', null)
            ->assertJsonPath('frete.valor', '0.00')->assertJsonPath('checkout.frete_url', null)
            ->assertJsonPath('total', '10.00');

        Venda::query()->whereKey($vendaId)->update(['cobranca_status' => 'PENDENTE']);
        $this->putJson("/api/v1/vendas/{$vendaId}", ['endereco_entrega_id' => null])
            ->assertStatus(422)->assertJsonValidationErrors('endereco_entrega_id');
    }

    public function test_nfe_inclui_local_de_entrega_somente_quando_alternativo(): void
    {
        $cli = $this->postJson('/api/v1/clientes', $this->cliente(['enderecos_entrega' => [$this->endereco()]]))->json();
        $parceiro = Parceiro::find($cli['id']);

        $sem = $this->faturar($this->postJson('/api/v1/vendas', $this->venda($cli['id'], 'PROPRIA'))->json('id'));
        $xml = app(NfeXmlBuilderLite::class)->montar($this->empresa, $parceiro, $sem, ['serie' => 1, 'numero' => 1], 1)['xml'];
        $this->assertStringNotContainsString('<entrega>', $xml);

        $com = $this->faturar($this->postJson('/api/v1/vendas', $this->venda($cli['id'], 'PROPRIA', [
            'endereco_entrega_id' => $cli['enderecos_entrega'][0]['id'],
        ]))->json('id'));
        $xml = app(NfeXmlBuilderLite::class)->montar($this->empresa, $parceiro, $com, ['serie' => 1, 'numero' => 2], 1)['xml'];
        $this->assertStringContainsString('<CEP>20040002</CEP>', $xml);
        $this->assertStringContainsString(
            '</dest><entrega><CPF>52998224725</CPF><xNome>Maria Souza</xNome><xLgr>Rua Moreira Cesar</xLgr><nro>50</nro>'
            .'<xCpl>Sala 3</xCpl><xBairro>Icarai</xBairro><cMun>3303302</cMun><xMun>Niteroi</xMun><UF>RJ</UF>'
            .'<CEP>24020000</CEP><cPais>1058</cPais><xPais>Brasil</xPais><fone>21999998888</fone></entrega><det',
            $xml,
        );

        $com->dfs()->update(['status' => 'AUTORIZADO']);
        $danfe = app(NfeSaidaService::class)->danfeParaExibicao($com->fresh());
        $this->assertStringContainsString('Entrega: Rua Moreira Cesar, 50', $danfe['informacoes_adicionais']);
    }

    private function faturar(int $vendaId): Faturamento
    {
        $this->postJson("/api/v1/vendas/{$vendaId}/checkout/dispensar")->assertOk();
        $this->postJson("/api/v1/vendas/{$vendaId}/confirmar")->assertOk();
        $id = $this->postJson("/api/v1/vendas/{$vendaId}/faturar", ['parcelas' => 1])->assertCreated()->json('id');

        return Faturamento::findOrFail($id);
    }

    private function venda(int $clienteId, string $tipo, array $extra = []): array
    {
        return $extra + [
            'parceiro_id' => $clienteId,
            'tipo_entrega' => $tipo,
            'itens' => [['produto_id' => $this->produto->id, 'qtde' => 10, 'preco_unitario' => '1.00']],
        ];
    }

    private function cliente(array $extra = []): array
    {
        return $extra + [
            'documento' => '52998224725', 'nome' => 'Janderson Braga Alves', 'email' => 'cliente@test.local',
            'uf' => 'RJ', 'cep' => '20040002', 'logradouro' => 'Av Rio', 'numero' => '1', 'bairro' => 'Centro',
            'municipio' => 'Rio de Janeiro', 'municipio_ibge' => '3304557',
        ];
    }

    private function endereco(array $extra = []): array
    {
        return $extra + [
            'apelido' => 'Deposito', 'recebedor' => 'Maria Souza', 'telefone' => '(21) 99999-8888',
            'cep' => '24020-000', 'logradouro' => 'Rua Moreira Cesar', 'numero' => '50', 'complemento' => 'Sala 3',
            'bairro' => 'Icarai', 'municipio' => 'Niteroi', 'municipio_ibge' => '3303302', 'uf' => 'RJ',
        ];
    }
}

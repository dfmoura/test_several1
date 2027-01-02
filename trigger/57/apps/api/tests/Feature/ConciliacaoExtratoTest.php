<?php

namespace Tests\Feature;

use App\Models\AuditoriaEvento;
use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\FinanceiroConciliacao;
use App\Models\FinanceiroConta;
use App\Models\FinanceiroMovimento;
use App\Models\FinanceiroNatureza;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\Role;
use App\Models\Titulo;
use App\Models\User;
use App\Models\Venda;
use App\Services\Financeiro\ConciliacaoService;
use App\Services\Financeiro\FinanceiroService;
use App\Services\Financeiro\TituloBaixaService;
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** ADR-023 — conciliação do extrato e venda já recebida. */
class ConciliacaoExtratoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private FinanceiroConta $conta;

    private Parceiro $cliente;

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
            'name' => 'Admin', 'email' => 'admin-conc@test.local', 'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(), 'role_id' => Role::query()->where('codigo', 'ADMIN')->value('id'),
        ]);
        $this->conta = app(FinanceiroService::class)->criarConta(['nome' => 'Banco', 'origem' => 'OFX']);
        $this->cliente = Parceiro::query()->create([
            'codigo' => 'CLI-C', 'documento' => '52998224725', 'nome' => 'Janderson Braga Alves',
            'email' => 'cliente@test.local', 'papel' => 'CLIENTE', 'ativo' => true, 'uf' => 'RJ',
            'cep' => '20040002', 'logradouro' => 'Av Rio', 'numero' => '1', 'bairro' => 'Centro',
            'municipio' => 'Rio de Janeiro', 'municipio_ibge' => '3304557', 'ind_ie_dest' => 9,
        ]);
    }

    public function test_sugere_pelo_nome_fora_da_janela_e_preserva_baixa_manual(): void
    {
        $fin = app(FinanceiroService::class);
        $titulo = $this->titulo('621.00', '2026-12-28');
        app(TituloBaixaService::class)->baixar($titulo, $this->user);
        $titulo->fresh()->forceFill(['baixado_em' => '2026-12-28 12:00:00'])->save();
        $pix = $this->mov('2026-12-22', '621.00', 'PIX RECEBIDO - Cp :31872495-JANDERSON BRAGA ALVES');
        $outro = $this->mov('2026-12-22', '621.00', 'PIX RECEBIDO - Cp :1-MARIA SOUZA');

        $this->assertSame('valor e nome', $fin->sugestoes($pix)[0]['motivo']);
        $this->assertSame([], $fin->sugestoes($outro));
        $this->assertSame($titulo->id, app(ConciliacaoService::class)->candidatosTitulos($outro, 'janderson')[0]['titulo_id']);

        $fin->conciliar($pix, [$titulo->id], $this->user);
        $this->assertSame(Titulo::BAIXA_MANUAL, $titulo->fresh()->baixa_origem);
        $this->assertTrue(AuditoriaEvento::query()->where('acao', 'financeiro.conciliar')->exists());

        $this->assertSame('621.00', $fin->resultado('2026-12-22', '2026-12-22')['receitas']);

        $fin->desfazerMovimento($pix->fresh(), $this->user);
        $this->assertSame('BAIXADO', $titulo->fresh()->status);

        $titulo->fresh()->forceFill(['baixado_em' => now()])->save();
        $fin->conciliar($pix->fresh(), [$titulo->id], $this->user);
        $fin->desfazerMovimento($pix->fresh(), $this->user);
        $this->assertSame('BAIXADO', $titulo->fresh()->status);
    }

    public function test_valida_valor_direcao_e_duplicidade(): void
    {
        $svc = app(ConciliacaoService::class);
        $titulo = $this->titulo('100.00', '2026-12-10');
        $menor = $this->mov('2026-12-10', '90.00', 'PIX');
        $saida = $this->mov('2026-12-10', '-100.00', 'PIX');
        $certo = $this->mov('2026-12-10', '100.00', 'PIX');
        $repetido = $this->mov('2026-12-10', '100.00', 'PIX');

        $this->assertFalha(fn () => $svc->vincular([$menor->id], [$titulo->id], $this->user));
        $this->assertFalha(fn () => $svc->vincular([$saida->id], [$titulo->id], $this->user));
        $svc->vincular([$certo->id], [$titulo->id], $this->user);
        $this->assertFalha(fn () => $svc->vincular([$repetido->id], [$titulo->id], $this->user));

        $t = $titulo->fresh();
        $this->assertSame(Titulo::BAIXA_CONCILIACAO, $t->baixa_origem);
        $this->assertSame('PIX', $t->baixa_forma);
        $this->assertSame('2026-12-10', $t->baixado_em->toDateString());
    }

    public function test_soma_dois_lancamentos_e_desfaz_o_grupo(): void
    {
        $fin = app(FinanceiroService::class);
        $titulo = $this->titulo('207.00', '2026-12-28');
        $a = $this->mov('2026-12-23', '160.00', 'PIX RECEBIDO - JANDERSON BRAGA ALVES 52998224725');
        $b = $this->mov('2026-12-23', '47.00', 'PIX RECEBIDO - JANDERSON BRAGA ALVES 52998224725');

        $lista = collect($fin->movimentos(null, null))->keyBy('id');
        $this->assertEqualsCanonicalizing([$a->id, $b->id], $lista[$a->id]['sugestoes'][0]['movimento_ids']);

        $this->login();
        $this->postJson("/api/v1/financeiro/titulos/{$titulo->id}/vincular", ['movimento_ids' => [$a->id, $b->id]])->assertOk();
        $this->assertSame('207.00', number_format((float) FinanceiroConciliacao::query()->sum('valor'), 2, '.', ''));
        $this->getJson('/api/v1/financeiro/titulos')->assertOk()->assertJsonCount(2, 'titulos.0.extrato');

        $this->postJson("/api/v1/financeiro/movimentos/{$a->id}/desfazer")->assertOk();
        $this->assertSame('PENDENTE', $b->fresh()->status);
        $this->assertSame('ABERTO', $titulo->fresh()->status);
        $this->getJson("/api/v1/financeiro/titulos/{$titulo->id}/extrato")->assertOk()->assertJsonCount(2, 'movimentos');
        $this->getJson("/api/v1/financeiro/movimentos/{$a->id}/titulos?q=TIT")->assertOk()->assertJsonCount(1, 'titulos');
    }

    public function test_venda_ja_recebida_fatura_liquidada_e_estorno_devolve_reserva(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-1', 'cnpj' => '67944764000106', 'razao_social' => 'Lab Ltda',
            'nome_fantasia' => 'Lab', 'crt' => 1, 'ie' => '123456789', 'cep' => '38400440',
            'logradouro' => 'Rua A', 'numero' => '100', 'bairro' => 'Centro',
            'municipio' => 'Uberlandia', 'municipio_ibge' => '3170206', 'uf' => 'MG', 'ativa' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-1', 'descricao' => 'BOPP', 'ncm' => '39191090', 'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN', 'fator_conversao' => '1', 'origem' => 0, 'csosn' => '102',
            'cfop_saida_padrao' => '5102', 'estoqueavel' => true, 'ativo' => true,
        ]);
        EstoqueSaldo::query()->create(['produto_id' => $produto->id, 'qtde' => '5000', 'custo_medio' => '0.06']);
        $pix = $this->mov('2026-12-01', '150.00', 'PIX RECEBIDO - JANDERSON BRAGA ALVES');

        $this->login();
        $this->getJson("/api/v1/financeiro/movimentos/{$pix->id}/recebimento")
            ->assertOk()->assertJsonPath('cliente_id', $this->cliente->id)->assertJsonPath('disponivel', true);

        $vendaId = $this->postJson('/api/v1/vendas', [
            'parceiro_id' => $this->cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [['produto_id' => $produto->id, 'qtde' => 1000, 'preco_unitario' => '0.14']],
            'recebimento_ids' => [$pix->id],
        ])->assertCreated()->assertJsonPath('cobranca.status', 'DISPENSADA')->assertJsonCount(1, 'recebimentos')->json('id');

        $this->postJson("/api/v1/financeiro/movimentos/{$pix->id}/ignorar")->assertStatus(422);
        $this->postJson("/api/v1/vendas/{$vendaId}/checkout/cobranca")->assertStatus(422)->assertJsonValidationErrors('cobranca');
        $this->postJson("/api/v1/vendas/{$vendaId}/confirmar")->assertStatus(422);

        $this->putJson("/api/v1/vendas/{$vendaId}", [
            'itens' => [['produto_id' => $produto->id, 'qtde' => 1000, 'preco_unitario' => '0.15']],
        ])->assertOk();
        $this->getJson("/api/v1/vendas/{$vendaId}/recebimento")->assertOk()->assertJsonPath('movimentos.0.id', $pix->id);
        $this->putJson("/api/v1/vendas/{$vendaId}/recebimento", ['movimento_ids' => []])->assertOk()->assertJsonCount(0, 'recebimentos');
        $this->putJson("/api/v1/vendas/{$vendaId}/recebimento", ['movimento_ids' => [$pix->id]])->assertOk();

        $this->postJson("/api/v1/vendas/{$vendaId}/confirmar")->assertOk();
        $fatId = $this->postJson("/api/v1/vendas/{$vendaId}/faturar", ['parcelas' => 1])
            ->assertCreated()->assertJsonPath('titulos.0.extrato_em', '2026-12-01')->json('id');
        $this->getJson('/api/v1/faturamentos')->assertOk()->assertJsonPath('faturamentos.0.titulos.0.extrato_em', '2026-12-01');

        $titulo = Titulo::query()->where('faturamento_id', $fatId)->firstOrFail();
        $this->assertSame('BAIXADO', $titulo->status);
        $this->assertSame('2026-12-01', $titulo->baixado_em->toDateString());
        $this->assertSame('CONCILIADO', $pix->fresh()->status);
        $this->assertNull($pix->fresh()->venda_id);

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $this->cliente, Faturamento::find($fatId), ['serie' => 1, 'numero' => 1], 2)['xml'];
        $this->assertStringContainsString('<tPag>20</tPag><vPag>150.00</vPag>', $xml);

        $this->postJson("/api/v1/faturamentos/{$fatId}/estornar")->assertOk()->assertJsonPath('titulos.0.extrato_em', null);
        $this->assertSame('CANCELADO', $titulo->fresh()->status);
        $this->assertSame('PENDENTE', $pix->fresh()->status);
        $this->assertSame($vendaId, (int) $pix->fresh()->venda_id);

        $this->postJson("/api/v1/vendas/{$vendaId}/cancelar")->assertOk();
        $this->assertNull($pix->fresh()->venda_id);
    }

    public function test_recebimento_liquido_com_devolucao_fecha_a_venda(): void
    {
        Empresa::query()->create([
            'codigo' => 'EMP-L', 'cnpj' => '67944764000106', 'razao_social' => 'Lab Ltda',
            'nome_fantasia' => 'Lab', 'crt' => 1, 'ie' => '123456789', 'cep' => '38400440',
            'logradouro' => 'Rua A', 'numero' => '100', 'bairro' => 'Centro',
            'municipio' => 'Uberlandia', 'municipio_ibge' => '3170206', 'uf' => 'MG', 'ativa' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-L', 'descricao' => 'BOPP', 'ncm' => '39191090', 'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN', 'fator_conversao' => '1', 'origem' => 0, 'csosn' => '102',
            'cfop_saida_padrao' => '5102', 'estoqueavel' => true, 'ativo' => true,
        ]);
        EstoqueSaldo::query()->create(['produto_id' => $produto->id, 'qtde' => '5000', 'custo_medio' => '0.06']);
        $entrada = $this->mov('2026-12-08', '1400.00', 'PIX RECEBIDO - JANDERSON BRAGA ALVES');
        $devolucao = $this->mov('2026-12-08', '-280.00', 'PIX ENVIADO - JANDERSON BRAGA ALVES');
        $outraSaida = $this->mov('2026-12-08', '-50.00', 'PIX ENVIADO - SUPERFRETE');

        $this->login();
        $vendaId = $this->postJson('/api/v1/vendas', [
            'parceiro_id' => $this->cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [['produto_id' => $produto->id, 'qtde' => 4000, 'preco_unitario' => '0.28']],
        ])->assertCreated()->assertJsonPath('total', '1120.00')->json('id');

        $ids = collect($this->getJson("/api/v1/vendas/{$vendaId}/recebimento")->assertOk()->json('movimentos'))->pluck('id');
        $this->assertTrue($ids->contains($entrada->id));
        $this->assertTrue($ids->contains($devolucao->id));
        $this->assertFalse($ids->contains($outraSaida->id));

        $this->putJson("/api/v1/vendas/{$vendaId}/recebimento", [
            'movimento_ids' => [$entrada->id, $devolucao->id],
        ])->assertOk()->assertJsonCount(2, 'recebimentos')->assertJsonPath('cobranca.status', 'DISPENSADA');

        $this->putJson("/api/v1/vendas/{$vendaId}", [
            'itens' => [['produto_id' => $produto->id, 'qtde' => 4000, 'preco_unitario' => '0.30']],
        ])->assertStatus(422);

        $this->postJson("/api/v1/vendas/{$vendaId}/confirmar")->assertOk();
        $fatId = $this->postJson("/api/v1/vendas/{$vendaId}/faturar", ['parcelas' => 1])
            ->assertCreated()->json('id');

        $titulo = Titulo::query()->where('faturamento_id', $fatId)->firstOrFail();
        $this->assertSame('BAIXADO', $titulo->status);
        $this->assertSame('1120.00', number_format((float) $titulo->valor, 2, '.', ''));
        $this->assertSame('CONCILIADO', $entrada->fresh()->status);
        $this->assertSame('CONCILIADO', $devolucao->fresh()->status);
        $this->assertSame('1120.00', number_format((float) FinanceiroConciliacao::query()->sum('valor'), 2, '.', ''));

        $resultado = app(FinanceiroService::class)->resultado('2026-12-01', '2026-12-31');
        $this->assertSame('1120.00', $resultado['receitas']);

        $this->postJson("/api/v1/faturamentos/{$fatId}/estornar")->assertOk();
        $this->assertSame('PENDENTE', $entrada->fresh()->status);
        $this->assertSame('PENDENTE', $devolucao->fresh()->status);
        $this->assertSame($vendaId, (int) $entrada->fresh()->venda_id);
        $this->assertSame($vendaId, (int) $devolucao->fresh()->venda_id);
    }

    public function test_baixa_titulo_receber_pelo_liquido_com_devolucao(): void
    {
        $titulo = $this->titulo('1120.00', '2026-12-10');
        $entrada = $this->mov('2026-12-08', '1400.00', 'PIX RECEBIDO - JANDERSON BRAGA ALVES');
        $devolucao = $this->mov('2026-12-08', '-280.00', 'PIX ENVIADO - JANDERSON BRAGA ALVES');
        $outraSaida = $this->mov('2026-12-08', '-50.00', 'PIX ENVIADO - SUPERFRETE');
        $pagar = app(FinanceiroService::class)->criarAvulso([
            'tipo' => 'PAGAR',
            'natureza_id' => FinanceiroNatureza::query()->where('codigo', 'DESP-MERC')->value('id'),
            'valor' => '50.00',
            'vencimento' => '2026-12-10',
            'parceiro_id' => $this->cliente->id,
        ]);

        $this->login();
        $ids = collect($this->getJson("/api/v1/financeiro/titulos/{$titulo->id}/extrato")->assertOk()->json('movimentos'))->pluck('id');
        $this->assertTrue($ids->contains($entrada->id));
        $this->assertTrue($ids->contains($devolucao->id));
        $this->assertFalse($ids->contains($outraSaida->id));

        $idsPagar = collect($this->getJson("/api/v1/financeiro/titulos/{$pagar->id}/extrato")->assertOk()->json('movimentos'))->pluck('id');
        $this->assertTrue($idsPagar->contains($devolucao->id));
        $this->assertTrue($idsPagar->contains($outraSaida->id));
        $this->assertFalse($idsPagar->contains($entrada->id));

        $this->postJson("/api/v1/financeiro/titulos/{$titulo->id}/vincular", [
            'movimento_ids' => [$entrada->id, $devolucao->id],
        ])->assertOk();

        $this->assertSame('BAIXADO', $titulo->fresh()->status);
        $this->assertSame('CONCILIADO', $entrada->fresh()->status);
        $this->assertSame('CONCILIADO', $devolucao->fresh()->status);
        $this->assertSame('PENDENTE', $outraSaida->fresh()->status);
        $this->assertSame('1120.00', number_format((float) FinanceiroConciliacao::query()->sum('valor'), 2, '.', ''));
        $this->assertSame('1120.00', app(FinanceiroService::class)->resultado('2026-12-01', '2026-12-31')['receitas']);

        $this->postJson("/api/v1/financeiro/movimentos/{$entrada->id}/desfazer")->assertOk();
        $this->assertSame('ABERTO', $titulo->fresh()->status);
        $this->assertSame('PENDENTE', $entrada->fresh()->status);
        $this->assertSame('PENDENTE', $devolucao->fresh()->status);
    }

    public function test_baixa_titulo_recusa_liquido_diferente_e_mistura_em_pagar(): void
    {
        $svc = app(ConciliacaoService::class);
        $titulo = $this->titulo('1200.00', '2026-12-10');
        $entrada = $this->mov('2026-12-08', '1400.00', 'PIX RECEBIDO - JANDERSON BRAGA ALVES');
        $devolucao = $this->mov('2026-12-08', '-280.00', 'PIX ENVIADO - JANDERSON BRAGA ALVES');
        $pagar = app(FinanceiroService::class)->criarAvulso([
            'tipo' => 'PAGAR',
            'natureza_id' => FinanceiroNatureza::query()->where('codigo', 'DESP-MERC')->value('id'),
            'valor' => '1120.00',
            'vencimento' => '2026-12-10',
            'parceiro_id' => $this->cliente->id,
        ]);

        $this->assertFalha(fn () => $svc->vincular([$entrada->id, $devolucao->id], [$titulo->id], $this->user));
        $this->assertFalha(fn () => $svc->vincular([$devolucao->id], [$titulo->id], $this->user));
        $this->assertFalha(fn () => $svc->vincular([$entrada->id, $devolucao->id], [$pagar->id], $this->user));
        $this->assertSame('ABERTO', $titulo->fresh()->status);
        $this->assertSame('ABERTO', $pagar->fresh()->status);
        $this->assertSame('PENDENTE', $entrada->fresh()->status);
        $this->assertSame('PENDENTE', $devolucao->fresh()->status);
    }

    public function test_liquido_diferente_do_total_nao_confirma(): void
    {
        $produto = Produto::query()->create([
            'codigo' => 'PRD-D', 'descricao' => 'BOPP', 'ncm' => '39191090', 'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN', 'fator_conversao' => '1', 'origem' => 0, 'csosn' => '102',
            'cfop_saida_padrao' => '5102', 'estoqueavel' => true, 'ativo' => true,
        ]);
        EstoqueSaldo::query()->create(['produto_id' => $produto->id, 'qtde' => '5000', 'custo_medio' => '0.06']);
        $entrada = $this->mov('2026-12-08', '1400.00', 'PIX RECEBIDO - JANDERSON BRAGA ALVES');
        $devolucao = $this->mov('2026-12-08', '-280.00', 'PIX ENVIADO - JANDERSON BRAGA ALVES');

        $this->login();
        $vendaId = $this->postJson('/api/v1/vendas', [
            'parceiro_id' => $this->cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [['produto_id' => $produto->id, 'qtde' => 4000, 'preco_unitario' => '0.30']],
        ])->assertCreated()->assertJsonPath('total', '1200.00')->json('id');

        $this->putJson("/api/v1/vendas/{$vendaId}/recebimento", [
            'movimento_ids' => [$entrada->id, $devolucao->id],
        ])->assertOk();
        $this->postJson("/api/v1/vendas/{$vendaId}/confirmar")->assertStatus(422);
        $this->assertSame('RASCUNHO', Venda::query()->findOrFail($vendaId)->status);
        $this->assertSame('PENDENTE', $entrada->fresh()->status);
        $this->assertSame('PENDENTE', $devolucao->fresh()->status);
    }

    private function login(): void
    {
        $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/', 'Accept' => 'application/json']);
        $login = $this->postJson('/api/v1/auth/login', ['email' => $this->user->email, 'password' => 'SenhaForte1'])->assertOk();
        $nome = (string) config('session.cookie');
        $this->withCookie($nome, (string) $login->getCookie($nome)->getValue());
    }

    private function titulo(string $valor, string $venc): Titulo
    {
        return app(FinanceiroService::class)->criarAvulso([
            'tipo' => 'RECEBER',
            'natureza_id' => FinanceiroNatureza::query()->where('codigo', 'REC-VENDA')->value('id'),
            'valor' => $valor,
            'vencimento' => $venc,
            'parceiro_id' => $this->cliente->id,
        ]);
    }

    private function mov(string $data, string $valor, string $descricao): FinanceiroMovimento
    {
        return app(FinanceiroService::class)->movimentoManual([
            'conta_id' => $this->conta->id, 'data' => $data, 'valor' => $valor, 'descricao' => $descricao,
        ])->fresh();
    }

    private function assertFalha(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Deveria falhar.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }
}

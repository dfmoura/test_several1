<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Frete\FakeSuperFreteClient;
use App\Services\Frete\FreteCotacaoService;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BL-028/029 — tipo_entrega + frete no total (ADR-017).
 */
class VendaFreteTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_retirar_nao_altera_total(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $this->assertSame(Venda::ENTREGA_RETIRAR, $venda->tipo_entrega);
        $this->assertSame('100.00', (string) $venda->total);
        $this->assertSame('0.00', number_format((float) $venda->frete_valor, 2, '.', ''));
    }

    public function test_terceiros_soma_frete_ao_total(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $vol = EstoqueVolume::query()->create([
            'codigo' => 'VOL-F1',
            'produto_id' => $produto->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);
        $svc = app(VendaService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'frete' => [
                'servico_id' => 1,
                'servico_nome' => 'PAC',
                'transportadora' => 'Correios',
                'preco' => '18.61',
                'prazo_dias' => 5,
                'caixa' => [
                    'altura' => 15,
                    'largura' => 15,
                    'comprimento' => 30,
                    'peso_kg' => 2,
                ],
            ],
            'itens' => [[
                'produto_id' => $produto->id,
                'preco_unitario' => '0.10',
                'volume_ids' => [$vol->id],
            ]],
        ], $user);

        $this->assertSame(Venda::ENTREGA_TERCEIROS, $venda->tipo_entrega);
        $this->assertTrue($venda->temFreteTerceiros());
        $this->assertSame(Venda::FRETE_SUPERFRETE, $venda->freteOrigem());
        $this->assertSame('118.61', (string) $venda->total);
        $this->assertSame('18.61', number_format((float) $venda->frete_valor, 2, '.', ''));
        $this->assertSame(1, (int) $venda->frete_servico_id);
        $this->assertTrue($venda->elegivelEtiquetaSuperFrete());
    }

    public function test_terceiros_frete_manual_soma_total_sem_servico(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $transportador = Parceiro::query()->create([
            'codigo' => 'FOR-TR',
            'documento' => '34028316000103',
            'nome' => 'Transportadora Manual Ltda',
            'papel' => 'FORNECEDOR',
            'ativo' => true,
            'uf' => 'SP',
        ]);
        $svc = app(VendaService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'frete' => [
                'origem' => Venda::FRETE_MANUAL,
                'preco' => '42.50',
                'transportador_parceiro_id' => $transportador->id,
            ],
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $this->assertTrue($venda->temFreteTerceiros());
        $this->assertTrue($venda->freteManual());
        $this->assertFalse($venda->elegivelEtiquetaSuperFrete());
        $this->assertNull($venda->frete_servico_id);
        $this->assertSame('142.50', (string) $venda->total);
        $this->assertSame('42.50', number_format((float) $venda->frete_valor, 2, '.', ''));
        $this->assertSame('34028316000103', $venda->frete_transportador_cnpj);
        $this->assertSame('Transportadora Manual Ltda', $venda->frete_transportadora);
        $this->assertSame($transportador->id, (int) $venda->frete_transportador_parceiro_id);
    }

    public function test_cotacao_fake_retorna_opcoes(): void
    {
        [, $cliente] = $this->seedBase();
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '12345678000199',
            'razao_social' => 'Lab Ltda',
            'cep' => '30130000',
            'uf' => 'MG',
            'municipio' => 'Belo Horizonte',
            'ativa' => true,
        ]);
        $svc = new FreteCotacaoService(new FakeSuperFreteClient);
        $out = $svc->cotar([
            'parceiro_id' => $cliente->id,
            'n_rolos' => 2,
        ]);
        $this->assertGreaterThanOrEqual(1, count($out['opcoes']));
        $this->assertSame(2, $out['n_rolos']);
        $this->assertArrayHasKey('preco', $out['opcoes'][0]);
        $transportadoras = array_unique(array_map(
            static fn (array $o): string => (string) ($o['transportadora'] ?? ''),
            $out['opcoes'],
        ));
        $this->assertContains('Correios', $transportadoras);
        $this->assertContains('Jadlog', $transportadoras);
        $this->assertContains('Loggi', $transportadoras);

        // Flag OFF: preço = API (fake PAC 18.61).
        config(['literp.frete.preco_comercial.ativo' => false]);
        $outOff = $svc->cotar(['parceiro_id' => $cliente->id, 'n_rolos' => 2]);
        $pac = collect($outOff['opcoes'])->firstWhere('servico_id', 1);
        $this->assertNotNull($pac);
        $this->assertSame('18.61', $pac['preco']);

        config([
            'literp.frete.preco_comercial.ativo' => true,
            'literp.frete.preco_comercial.acrescimo' => 10,
        ]);
        $outAjuste = $svc->cotar(['parceiro_id' => $cliente->id, 'n_rolos' => 2]);
        $pacAjuste = collect($outAjuste['opcoes'])->firstWhere('servico_id', 1);
        $this->assertSame('29.00', $pacAjuste['preco']);

        config(['literp.frete.preco_comercial.ativo' => false]);
        $outRolo = $svc->cotar([
            'parceiro_id' => $cliente->id,
            'n_rolos' => 1,
            'rolo_altura_cm' => 20,
            'rolo_largura_cm' => 18,
            'rolo_comprimento_cm' => 25,
            'rolo_peso_kg' => 2.5,
        ]);
        $this->assertSame(20.0, $outRolo['rolo']['altura_cm']);
        $this->assertSame(18.0, $outRolo['rolo']['largura_cm']);
        $this->assertSame(25.0, $outRolo['rolo']['comprimento_cm']);
        $this->assertSame(2.5, $outRolo['rolo']['peso_kg']);

        $outDefault = $svc->cotar(['parceiro_id' => $cliente->id, 'n_rolos' => 1]);
        $this->assertSame(15.0, $outDefault['rolo']['altura_cm']);
        $this->assertSame(1.0, $outDefault['rolo']['peso_kg']);
    }

    /**
     * @return array{0: User, 1: Parceiro, 2: Produto}
     */
    private function seedBase(): array
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-F',
            'documento' => '12345678901',
            'nome' => 'Cliente Frete',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'RJ',
            'cep' => '20040002',
            'municipio_ibge' => '3304557',
            'ind_ie_dest' => 9,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-FRETE',
            'descricao' => 'BOPP',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        EstoqueSaldo::query()->create([
            'produto_id' => $produto->id,
            'qtde' => '5000',
            'custo_medio' => '0.05',
        ]);

        return [$user, $cliente, $produto];
    }
}

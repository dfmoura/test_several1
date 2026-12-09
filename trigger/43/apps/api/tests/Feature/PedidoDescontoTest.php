<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use App\Services\Financeiro\AdiantamentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * ADR_DESCONTO_DOCUMENTO_ORC_PED_FAT — ajuste de desconto no PED.
 */
class PedidoDescontoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $comercial;

    private User $producao;

    private Parceiro $parceiro;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['orcamento.ler', 'orcamento.escrever', 'producao.ler', 'producao.escrever', 'faturamento.ler', 'faturamento.escrever'] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-DESC1',
            'razao_social' => 'RLP Desconto',
            'nome_fantasia' => 'RLP DESC',
            'cnpj' => '00000000000191',
            'situacao' => 'ATIVA',
        ]);

        $this->parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-DESC01',
            'razao_social' => 'CLIENTE DESC',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
        ]);

        $this->comercial = User::query()->create([
            'codigo' => 'USR-DESC1',
            'name' => 'Comercial DESC',
            'email' => 'comercial.desc@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->comercial->givePermissionTo(['orcamento.ler', 'orcamento.escrever', 'faturamento.ler', 'faturamento.escrever']);
        $this->comercial->empresas()->attach($this->empresa->id, ['padrao' => true]);

        $this->producao = User::query()->create([
            'codigo' => 'USR-DESC2',
            'name' => 'Producao DESC',
            'email' => 'producao.desc@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->producao->givePermissionTo(['producao.ler', 'producao.escrever']);
        $this->producao->empresas()->attach($this->empresa->id, ['padrao' => true]);
    }

    private function criarPedido(string $status = Pedido::STATUS_PRODUZIDO, float $desconto = 0): Pedido
    {
        $orc = Orcamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => 1,
            'codigo' => 'ORC-2026-00001',
            'versao' => 1,
            'parceiro_id' => $this->parceiro->id,
            'cliente_nome' => 'CLIENTE DESC',
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => AdiantamentoService::FIN_LIBERADO,
            'input_snapshot' => [
                'condicao_pagamento' => '28 DDL',
                'forma_pagamento' => 'PIX',
                'valor_desconto' => $desconto > 0 ? $desconto : null,
            ],
            'result_snapshot' => ['faixas' => [[
                'quantidade' => 10000,
                'valor_etiqueta' => '3500.00',
                'valor_matriz' => '0',
                'valor_total' => '3500.00',
            ]]],
            'prazo_entrega_dias' => 10,
            'validade_dias' => 7,
            'tolerancia_qtd_pct' => 20,
        ]);

        $input = [
            'condicao_pagamento' => '28 DDL',
            'forma_pagamento' => 'PIX',
        ];
        if ($desconto > 0) {
            $input['valor_desconto'] = $desconto;
        }

        $pedido = Pedido::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PED-2026-00001',
            'orcamento_id' => $orc->id,
            'parceiro_id' => $this->parceiro->id,
            'status' => $status,
            'faixa_index' => 0,
            'tolerancia_qtd_pct' => '20',
            'prazo_entrega_dias' => 10,
            'snapshot' => [
                'input' => $input,
                'faixa' => [
                    'quantidade' => 10000,
                    'valor_etiqueta' => '3500.00',
                    'valor_matriz' => '0',
                    'valor_total' => '3500.00',
                ],
            ],
        ]);

        PedidoItem::query()->create([
            'empresa_id' => $this->empresa->id,
            'pedido_id' => $pedido->id,
            'ordem' => 1,
            'necessidade' => PedidoItem::NEC_PRODUCAO,
            'familia_fiscal' => 'PA-ETQ',
            'descricao' => 'Etiqueta teste',
            'qtde_pedida' => '10000.0000',
            'qtde_produzida' => '10000.0000',
            'qtde_faturavel' => '10000.0000',
            'unidade' => 'MIL',
            'preco_unitario' => '0.350000',
            'valor_total' => '3500.00',
            'status' => PedidoItem::STATUS_PRODUZIDO,
        ]);

        return $pedido->fresh(['itens']);
    }

    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_comercial_grava_desconto_com_motivo_e_historico(): void
    {
        Sanctum::actingAs($this->comercial);
        $ped = $this->criarPedido();

        $ok = $this->withHeaders($this->h())->patchJson("/api/v1/pedidos/{$ped->id}/desconto", [
            'valor_desconto' => 150,
            'motivo' => 'Acordo comercial do mês',
        ]);
        $ok->assertOk();
        $this->assertSame('150.00', $ok->json('data.valor_desconto'));
        $this->assertTrue($ok->json('data.pode_editar_desconto'));

        $ped->refresh();
        $this->assertSame(150.0, (float) ($ped->snapshot['input']['valor_desconto'] ?? 0));
        $this->assertCount(1, $ped->snapshot['desconto_historico'] ?? []);
        $this->assertSame('Acordo comercial do mês', $ped->snapshot['desconto_historico'][0]['motivo']);
    }

    public function test_producao_nao_grava_desconto(): void
    {
        Sanctum::actingAs($this->producao);
        $ped = $this->criarPedido();

        $this->withHeaders($this->h())
            ->patchJson("/api/v1/pedidos/{$ped->id}/desconto", [
                'valor_desconto' => 10,
                'motivo' => 'Tentativa produção',
            ])
            ->assertForbidden();
    }

    public function test_bloqueia_desconto_com_fat_vigente(): void
    {
        Sanctum::actingAs($this->comercial);
        $ped = $this->criarPedido(Pedido::STATUS_FATURADO);
        Faturamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'FAT-2026-00001',
            'pedido_id' => $ped->id,
            'orcamento_id' => $ped->orcamento_id,
            'parceiro_id' => $ped->parceiro_id,
            'status' => Faturamento::STATUS_CONFIRMADO,
            'nf_status' => Faturamento::NF_PENDENTE,
            'valor_bruto' => '3500.00',
            'valor_desconto' => '0.00',
            'valor_adiantamento' => '0.00',
            'valor_a_cobrar' => '3500.00',
            'faturado_em' => now(),
        ]);

        $this->withHeaders($this->h())
            ->patchJson("/api/v1/pedidos/{$ped->id}/desconto", [
                'valor_desconto' => 50,
                'motivo' => 'Tarde demais',
            ])
            ->assertJsonValidationErrors(['valor_desconto']);
    }

    public function test_exige_motivo(): void
    {
        Sanctum::actingAs($this->comercial);
        $ped = $this->criarPedido();

        $this->withHeaders($this->h())
            ->patchJson("/api/v1/pedidos/{$ped->id}/desconto", [
                'valor_desconto' => 20,
                'motivo' => 'ab',
            ])
            ->assertJsonValidationErrors(['motivo']);
    }
}

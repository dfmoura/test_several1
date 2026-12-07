<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Frete\FreteEtiquetaService;
use App\Services\Frete\SuperFreteClient;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * BL-031 — etiqueta: sync quando SuperFrete já liberou e LITERP ficou pending.
 */
class FreteEtiquetaServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_local_com_released_remoto_reimprime_sem_checkout(): void
    {
        $fat = $this->seedFatAutorizadoComEtiquetaPending('ord-ja-paga');

        $client = new class implements SuperFreteClient
        {
            public int $pagarCalls = 0;

            public function cotar(array $input): array
            {
                return [];
            }

            public function criarEtiqueta(array $payload): array
            {
                return ['id' => 'x', 'price' => 1, 'status' => 'pending'];
            }

            public function pagarEtiquetas(array $ids): array
            {
                $this->pagarCalls++;
                throw ValidationException::withMessages(['frete' => 'Pedido já comprado.']);
            }

            public function imprimirEtiquetas(array $ids): array
            {
                return ['url' => 'https://sandbox.superfrete.com/fake-label/'.$ids[0].'.pdf'];
            }

            public function consultarPedido(string $id): array
            {
                return [
                    'id' => $id,
                    'status' => 'released',
                    'tracking' => 'AK000000001BR',
                    'price' => 24.74,
                ];
            }
        };

        $out = (new FreteEtiquetaService($client))->emitirParaFaturamento($fat);

        $this->assertSame(0, $client->pagarCalls);
        $this->assertSame('ord-ja-paga', $out['etiqueta_id']);
        $this->assertSame('released', $out['status']);
        $this->assertSame('AK000000001BR', $out['tracking']);
        $this->assertNotEmpty($out['print_url']);

        $venda = Venda::query()->findOrFail($fat->venda_id);
        $this->assertSame('released', $venda->frete_etiqueta_status);
        $this->assertSame('AK000000001BR', $venda->frete_tracking);
    }

    public function test_frete_manual_recusa_etiqueta_superfrete(): void
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-MAN',
            'documento' => '12345678901',
            'nome' => 'Cliente Manual',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'SP',
            'cep' => '01310100',
            'municipio_ibge' => '3550308',
            'ind_ie_dest' => 9,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-MAN',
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
        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'frete' => [
                'origem' => Venda::FRETE_MANUAL,
                'preco' => '30.00',
                'transportadora' => 'Transportadora Manual',
                'transportador_cnpj' => '04252011000110',
            ],
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-MAN',
            'venda_id' => $venda->id,
            'parceiro_id' => $cliente->id,
            'status' => 'CONFIRMADO',
            'total' => $venda->total,
            'parcelas' => 1,
            'dias_primeira' => 0,
            'confirmado_em' => now(),
            'confirmado_by' => $user->id,
        ]);
        $fat->dfs()->create([
            'codigo' => 'DFS-MAN',
            'tipo' => 'NFE',
            'status' => 'AUTORIZADO',
            'ambiente' => 'local',
            'chave_acesso' => str_repeat('3', 44),
            'numero' => 1,
            'serie' => 1,
            'autorizado_em' => now(),
        ]);

        $client = new class implements SuperFreteClient
        {
            public function cotar(array $input): array
            {
                return [];
            }

            public function criarEtiqueta(array $payload): array
            {
                return ['id' => 'x', 'price' => 1, 'status' => 'pending'];
            }

            public function pagarEtiquetas(array $ids): array
            {
                return [];
            }

            public function imprimirEtiquetas(array $ids): array
            {
                return ['url' => ''];
            }

            public function consultarPedido(string $id): array
            {
                return ['id' => $id, 'status' => 'pending', 'tracking' => null, 'price' => null];
            }
        };

        $this->expectException(ValidationException::class);
        (new FreteEtiquetaService($client))->emitirParaFaturamento($fat->fresh(['venda', 'dfs']));
    }

    public function test_checkout_ok_nao_persiste_pending_se_info_atrasar(): void
    {
        $fat = $this->seedFatAutorizadoComEtiquetaPending('ord-info-atrasada');

        $client = new class implements SuperFreteClient
        {
            public function cotar(array $input): array
            {
                return [];
            }

            public function criarEtiqueta(array $payload): array
            {
                return ['id' => 'x', 'price' => 1, 'status' => 'pending'];
            }

            public function pagarEtiquetas(array $ids): array
            {
                return [
                    'ok' => true,
                    'status' => 'paid',
                    'tracking' => null,
                    'print_url' => 'https://sandbox.superfrete.com/fake-label/paid.pdf',
                    'price' => 18.61,
                ];
            }

            public function imprimirEtiquetas(array $ids): array
            {
                return ['url' => 'https://sandbox.superfrete.com/fake-label/paid.pdf'];
            }

            public function consultarPedido(string $id): array
            {
                // Race: SuperFrete ainda ecoa pending logo após o checkout.
                return [
                    'id' => $id,
                    'status' => 'pending',
                    'tracking' => null,
                    'price' => 18.61,
                ];
            }
        };

        $out = (new FreteEtiquetaService($client))->emitirParaFaturamento($fat);

        $this->assertSame('released', $out['status']);
        $venda = Venda::query()->findOrFail($fat->venda_id);
        $this->assertSame('released', $venda->frete_etiqueta_status);
    }

    private function seedFatAutorizadoComEtiquetaPending(string $etiquetaId): Faturamento
    {
        $user = User::factory()->create();
        Empresa::query()->create([
            'codigo' => 'EMP-ETQ',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Etiqueta Ltda',
            'nome_fantasia' => 'Lab Etiqueta',
            'cep' => '30130000',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Belo Horizonte',
            'uf' => 'MG',
            'ativa' => true,
        ]);
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-ETQ',
            'documento' => '24941974816',
            'nome' => 'Cristiane Pimenta',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'SP',
            'cep' => '06823550',
            'logradouro' => 'Rua Elizabeth',
            'numero' => '92',
            'bairro' => 'Jardim Santo Eduardo',
            'municipio' => 'Embu das Artes',
            'municipio_ibge' => '3515004',
            'ind_ie_dest' => 9,
            'telefone' => '11940153443',
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-ETQ',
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
        $vol = EstoqueVolume::query()->create([
            'codigo' => 'VOL-ETQ-1',
            'produto_id' => $produto->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);

        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'frete' => [
                'servico_id' => 1,
                'servico_nome' => 'PAC',
                'transportadora' => 'Correios',
                'preco' => '22.05',
                'prazo_dias' => 5,
                'caixa' => [
                    'altura' => 15,
                    'largura' => 16,
                    'comprimento' => 24,
                    'peso_kg' => 1,
                ],
            ],
            'itens' => [[
                'produto_id' => $produto->id,
                'preco_unitario' => '0.10',
                'volume_ids' => [$vol->id],
            ]],
        ], $user);

        $venda->frete_etiqueta_id = $etiquetaId;
        $venda->frete_etiqueta_status = 'pending';
        $venda->save();

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-ETQ',
            'venda_id' => $venda->id,
            'parceiro_id' => $cliente->id,
            'status' => 'CONFIRMADO',
            'total' => $venda->total,
            'parcelas' => 1,
            'dias_primeira' => 0,
            'confirmado_em' => now(),
            'confirmado_by' => $user->id,
        ]);
        $fat->dfs()->create([
            'codigo' => 'DFS-ETQ',
            'tipo' => 'NFE',
            'status' => 'AUTORIZADO',
            'ambiente' => 'local',
            'chave_acesso' => '31261267944764000106550010000000251810180800',
            'numero' => 25,
            'serie' => 1,
            'autorizado_em' => now(),
        ]);

        return $fat->fresh(['venda.cliente', 'dfs']);
    }
}

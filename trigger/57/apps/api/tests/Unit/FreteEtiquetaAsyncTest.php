<?php

namespace Tests\Unit;

use App\Jobs\EmitirEtiquetaFreteJob;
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
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * BL-041 — etiqueta assíncrona: enqueue, reimpressão rápida, job idempotente.
 */
class FreteEtiquetaAsyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_solicitar_sem_etiqueta_enfileira_job(): void
    {
        Queue::fake();
        $fat = $this->seedFatAutorizado(null);

        $out = (new FreteEtiquetaService($this->clientStub()))->solicitarParaFaturamento($fat);

        $this->assertTrue($out['enfileirado']);
        $this->assertSame(202, $out['http_status']);
        $this->assertSame(Venda::ETIQUETA_JOB_QUEUED, $out['frete_etiqueta_job']);
        Queue::assertPushed(EmitirEtiquetaFreteJob::class, 1);

        $venda = Venda::query()->findOrFail($fat->venda_id);
        $this->assertSame(Venda::ETIQUETA_JOB_QUEUED, $venda->frete_etiqueta_job);
    }

    public function test_solicitar_com_job_em_andamento_nao_reenvia(): void
    {
        Queue::fake();
        $fat = $this->seedFatAutorizado(null);
        $venda = Venda::query()->findOrFail($fat->venda_id);
        $venda->frete_etiqueta_job = Venda::ETIQUETA_JOB_RUNNING;
        $venda->frete_etiqueta_job_em = now();
        $venda->save();

        $out = (new FreteEtiquetaService($this->clientStub()))->solicitarParaFaturamento($fat->fresh(['venda', 'dfs']));

        $this->assertFalse($out['enfileirado']);
        $this->assertSame(202, $out['http_status']);
        Queue::assertNothingPushed();
    }

    public function test_solicitar_etiqueta_pronta_reimprime_sincrono(): void
    {
        Queue::fake();
        $fat = $this->seedFatAutorizado('ord-pronta');
        $venda = Venda::query()->findOrFail($fat->venda_id);
        $venda->frete_etiqueta_status = 'released';
        $venda->frete_etiqueta_print_url = 'https://sandbox.superfrete.com/fake-label/ord-pronta.pdf';
        $venda->save();

        $client = $this->clientStub();
        $out = (new FreteEtiquetaService($client))->solicitarParaFaturamento($fat->fresh(['venda', 'dfs']));

        $this->assertFalse($out['enfileirado'] ?? false);
        $this->assertSame(200, $out['http_status']);
        $this->assertSame('https://sandbox.superfrete.com/fake-label/ord-pronta.pdf', $out['print_url']);
        $this->assertSame(0, $client->pagarCalls);
        Queue::assertNothingPushed();
    }

    public function test_executar_job_gera_e_limpa_estado(): void
    {
        $fat = $this->seedFatAutorizado(null);
        $venda = Venda::query()->findOrFail($fat->venda_id);
        $venda->frete_etiqueta_job = Venda::ETIQUETA_JOB_QUEUED;
        $venda->frete_etiqueta_job_em = now();
        $venda->save();

        $client = $this->clientStub();
        $out = (new FreteEtiquetaService($client))->executarJob($fat->id);

        $this->assertSame('ord-nova', $out['etiqueta_id']);
        $this->assertSame('released', $out['status']);
        $this->assertNotEmpty($out['print_url']);
        $this->assertSame(1, $client->pagarCalls);

        $venda = $venda->fresh();
        $this->assertNull($venda->frete_etiqueta_job);
        $this->assertNull($venda->frete_etiqueta_erro);
        $this->assertSame('released', $venda->frete_etiqueta_status);
        $this->assertNotEmpty($venda->frete_etiqueta_print_url);
    }

    public function test_etiqueta_usa_endereco_de_entrega_da_venda(): void
    {
        $fat = $this->seedFatAutorizado(null);
        $venda = Venda::query()->findOrFail($fat->venda_id);
        $venda->endereco_entrega_json = [
            'id' => 1, 'apelido' => 'Obra', 'recebedor' => 'Joao Recebedor', 'telefone' => null,
            'cep' => '01310100', 'logradouro' => 'Av Paulista', 'numero' => '1000', 'complemento' => 'Sala 2',
            'bairro' => 'Bela Vista', 'municipio' => 'Sao Paulo', 'municipio_ibge' => '3550308', 'uf' => 'SP',
        ];
        $venda->save();

        $client = $this->clientStub();
        (new FreteEtiquetaService($client))->emitirParaFaturamento($fat);

        $to = $client->payload['to'];
        $this->assertSame('01310100', $to['postal_code']);
        $this->assertSame('Av Paulista', $to['address']);
        $this->assertSame('Joao Recebedor', $to['name']);
        $this->assertSame('11940153443', $to['phone']);
        $this->assertSame('24941974816', $to['document']);
        $this->assertSame('06823550', $venda->cliente()->first()->cep);
    }

    public function test_checkout_sem_pdf_nao_forca_released(): void
    {
        $fat = $this->seedFatAutorizado('ord-sem-pdf');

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
                    'ids' => $ids,
                    'status' => 'paid',
                    'tracking' => null,
                    'print_url' => '',
                    'price' => 18.61,
                ];
            }

            public function imprimirEtiquetas(array $ids): array
            {
                throw ValidationException::withMessages(['frete' => 'etiqueta ainda não liberada']);
            }

            public function consultarPedido(string $id): array
            {
                return [
                    'id' => $id,
                    'status' => 'pending',
                    'tracking' => null,
                    'price' => 18.61,
                ];
            }

            public function consultarConta(): array
            {
                return [
                    'id' => 'stub',
                    'balance' => 100.0,
                    'shipments' => 0,
                    'shipments_available' => 50,
                ];
            }

            public function listarPedidos(array $filtros = []): array
            {
                return [
                    'data' => [],
                    'meta' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'last_page' => 1],
                ];
            }

        };

        try {
            (new FreteEtiquetaService($client))->emitirParaFaturamento($fat);
            $this->fail('Esperava ValidationException');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('PDF', implode(' ', $e->errors()['frete'] ?? []));
        }

        $venda = Venda::query()->findOrFail($fat->venda_id);
        $this->assertSame('pending', $venda->frete_etiqueta_status);
        $this->assertNotSame('released', $venda->frete_etiqueta_status);
    }

    public function test_etiqueta_aplica_piso_seguro_minimo(): void
    {
        $fat = $this->seedFatAutorizado(null);
        // Itens bem abaixo de R$ 27 — SuperFrete rejeitaria sem o piso.
        $venda = Venda::query()->findOrFail($fat->venda_id);
        $venda->total = '15.00';
        $venda->frete_valor = '10.00';
        $venda->save();

        $client = new class implements SuperFreteClient
        {
            /** @var array<string, mixed>|null */
            public ?array $lastPayload = null;

            public function cotar(array $input): array
            {
                return [];
            }

            public function criarEtiqueta(array $payload): array
            {
                $this->lastPayload = $payload;

                return ['id' => 'ord-seguro', 'price' => 22.05, 'status' => 'pending'];
            }

            public function pagarEtiquetas(array $ids): array
            {
                return [
                    'ok' => true,
                    'ids' => $ids,
                    'status' => 'released',
                    'tracking' => 'AK000000088BR',
                    'print_url' => 'https://sandbox.superfrete.com/fake-label/'.$ids[0].'.pdf',
                    'price' => 22.05,
                ];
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
                    'tracking' => 'AK000000088BR',
                    'price' => 22.05,
                ];
            }

            public function consultarConta(): array
            {
                return [
                    'id' => 'stub',
                    'balance' => 100.0,
                    'shipments' => 0,
                    'shipments_available' => 50,
                ];
            }

            public function listarPedidos(array $filtros = []): array
            {
                return [
                    'data' => [],
                    'meta' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'last_page' => 1],
                ];
            }

        };

        (new FreteEtiquetaService($client))->emitirParaFaturamento($fat->fresh(['venda.cliente', 'dfs']));

        $this->assertNotNull($client->lastPayload);
        $seguro = (float) ($client->lastPayload['options']['insurance_value'] ?? 0);
        $this->assertGreaterThanOrEqual(27.0, $seguro);
    }

    public function test_aguardar_pdf_retenta_ate_liberar(): void
    {
        config([
            'literp.frete.pdf_wait_sec' => 2,
            'literp.frete.pdf_poll_sec' => 0,
        ]);

        $fat = $this->seedFatAutorizado('ord-pdf-lento');

        $client = new class implements SuperFreteClient
        {
            public int $printCalls = 0;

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
                    'ids' => $ids,
                    'status' => 'paid',
                    'tracking' => null,
                    'print_url' => '',
                    'price' => 18.61,
                ];
            }

            public function imprimirEtiquetas(array $ids): array
            {
                $this->printCalls++;
                if ($this->printCalls < 3) {
                    return ['url' => ''];
                }

                return ['url' => 'https://sandbox.superfrete.com/fake-label/'.$ids[0].'.pdf'];
            }

            public function consultarPedido(string $id): array
            {
                return [
                    'id' => $id,
                    'status' => $this->printCalls >= 3 ? 'released' : 'pending',
                    'tracking' => $this->printCalls >= 3 ? 'AK000000077BR' : null,
                    'price' => 18.61,
                ];
            }

            public function consultarConta(): array
            {
                return [
                    'id' => 'stub',
                    'balance' => 100.0,
                    'shipments' => 0,
                    'shipments_available' => 50,
                ];
            }

            public function listarPedidos(array $filtros = []): array
            {
                return [
                    'data' => [],
                    'meta' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'last_page' => 1],
                ];
            }

        };

        $out = (new FreteEtiquetaService($client))->emitirParaFaturamento($fat, true);

        $this->assertGreaterThanOrEqual(3, $client->printCalls);
        $this->assertSame('released', $out['status']);
        $this->assertNotEmpty($out['print_url']);
        $venda = Venda::query()->findOrFail($fat->venda_id);
        $this->assertSame('released', $venda->frete_etiqueta_status);
        $this->assertNotEmpty($venda->frete_etiqueta_print_url);
    }

    /**
     * @return SuperFreteClient&object{pagarCalls: int}
     */
    private function clientStub(): SuperFreteClient
    {
        return new class implements SuperFreteClient
        {
            public int $pagarCalls = 0;

            public array $payload = [];

            public function cotar(array $input): array
            {
                return [];
            }

            public function criarEtiqueta(array $payload): array
            {
                $this->payload = $payload;

                return ['id' => 'ord-nova', 'price' => 22.05, 'status' => 'pending'];
            }

            public function pagarEtiquetas(array $ids): array
            {
                $this->pagarCalls++;

                return [
                    'ok' => true,
                    'ids' => $ids,
                    'status' => 'released',
                    'tracking' => 'AK000000099BR',
                    'print_url' => 'https://sandbox.superfrete.com/fake-label/'.$ids[0].'.pdf',
                    'price' => 22.05,
                ];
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
                    'tracking' => 'AK000000099BR',
                    'price' => 22.05,
                ];
            }

            public function consultarConta(): array
            {
                return [
                    'id' => 'stub',
                    'balance' => 100.0,
                    'shipments' => 0,
                    'shipments_available' => 50,
                ];
            }

            public function listarPedidos(array $filtros = []): array
            {
                return [
                    'data' => [],
                    'meta' => ['page' => 1, 'per_page' => 20, 'total' => 0, 'last_page' => 1],
                ];
            }

        };
    }

    private function seedFatAutorizado(?string $etiquetaId): Faturamento
    {
        $user = User::factory()->create();
        Empresa::query()->create([
            'codigo' => 'EMP-ASYNC',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Async Ltda',
            'nome_fantasia' => 'Lab Async',
            'cep' => '30130000',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Belo Horizonte',
            'uf' => 'MG',
            'ativa' => true,
        ]);
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-ASYNC',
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
            'codigo' => 'PRD-ASYNC',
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
            'codigo' => 'VOL-ASYNC-1',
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

        if ($etiquetaId !== null) {
            $venda->frete_etiqueta_id = $etiquetaId;
            $venda->frete_etiqueta_status = 'pending';
            $venda->save();
        }

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-ASYNC',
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
            'codigo' => 'DFS-ASYNC',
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

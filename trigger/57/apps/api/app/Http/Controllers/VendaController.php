<?php

namespace App\Http\Controllers;

use App\Models\Venda;
use App\Services\Checkout\CheckoutLinkService;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Financeiro\ConciliacaoService;
use App\Services\Vendas\VendaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class VendaController extends Controller
{
    public function __construct(
        private readonly VendaService $vendas,
        private readonly EstoqueVolumeService $volumesSvc,
        private readonly CheckoutLinkService $checkout,
        private readonly ConciliacaoService $conciliacao,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $pg = \App\Support\Paginacao::fromRequest($request, 50);
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'in:RASCUNHO,CONFIRMADA,FATURADA_NF_PENDENTE,FATURADA_NF_OK,FATURADA_NF_REJEITADA,FATURADA_NF_CANCELADA,FATURADA_NF_ERRO,CANCELADA'],
            'cobranca' => ['nullable', 'in:PENDENTE,PAGA,DISPENSADA,NENHUMA'],
        ]);
        if (! empty($filtros['de']) && ! empty($filtros['ate']) && $filtros['ate'] < $filtros['de']) {
            throw ValidationException::withMessages([
                'ate' => ['A data final precisa ser igual ou posterior à data inicial.'],
            ]);
        }
        $out = $this->vendas->listar($pg['page'], $pg['per_page'], $filtros);

        return response()->json([
            'vendas' => array_map(fn (Venda $v) => $this->toOut($v), $out['items']),
            'meta' => $out['meta'],
            'resumo' => $out['resumo'],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->toOut($this->vendas->obter($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->vendaRules(criar: true) + [
            'recebimento_ids' => ['sometimes', 'array', 'max:20'],
            'recebimento_ids.*' => ['integer'],
        ]);
        if (! empty($data['recebimento_ids'])) {
            abort_unless($request->user()->canPermission('financeiro.escrever'), 403, 'Sem permissão para vincular o extrato.');
        }

        $venda = $this->vendas->criar($data, $request->user());

        return response()->json($this->toOut($venda), 201);
    }

    public function recebimentos(Request $request, int $id): JsonResponse
    {
        $venda = Venda::query()->with('cliente')->findOrFail($id);

        return response()->json(['movimentos' => $this->conciliacao->candidatosMovimentos(
            'RECEBER',
            (string) $venda->total,
            $venda->cliente,
            null,
            mb_substr(trim((string) $request->query('q', '')), 0, 80) ?: null,
            (int) $venda->id,
        )]);
    }

    public function definirRecebimento(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'movimento_ids' => ['present', 'array', 'max:20'],
            'movimento_ids.*' => ['integer'],
        ]);
        $this->conciliacao->reservarParaVenda(Venda::query()->findOrFail($id), $data['movimento_ids'], $request->user());

        return response()->json($this->toOut($this->vendas->obter($id)));
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate($this->vendaRules(criar: false));

        $venda = $this->vendas->atualizar($this->vendas->obter($id), $data);

        return response()->json($this->toOut($venda));
    }

    /**
     * @return array<string, mixed>
     */
    private function vendaRules(bool $criar): array
    {
        $origem = strtoupper(trim((string) request()->input('frete.origem', 'SUPERFRETE')));
        $manual = $origem === Venda::FRETE_MANUAL;

        return [
            'parceiro_id' => [$criar ? 'required' : 'sometimes', 'integer', 'exists:parceiros,id'],
            'observacao' => ['nullable', 'string', 'max:500'],
            'ajuste' => ['sometimes', 'nullable', 'numeric', 'between:-0.99,0.99'],
            'n_caixas' => ['nullable', 'integer', 'min:0'],
            'rolos_por_caixa' => ['nullable', 'integer', 'min:1'],
            'especie_volume' => ['nullable', 'string', 'max:30'],
            'tipo_entrega' => ['nullable', 'string', 'in:RETIRAR,PROPRIA,TERCEIROS'],
            'endereco_entrega_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'frete' => ['nullable', 'array'],
            'frete.origem' => ['nullable', 'string', 'in:SUPERFRETE,MANUAL'],
            'frete.servico_id' => [
                $manual ? 'nullable' : 'required_with:frete',
                'integer',
                'min:1',
            ],
            'frete.preco' => ['required_with:frete', 'numeric', 'min:0.01'],
            'frete.servico_nome' => ['nullable', 'string', 'max:80'],
            'frete.transportadora' => [
                $manual ? 'required_without:frete.transportador_parceiro_id' : 'nullable',
                'string',
                'max:100',
            ],
            'frete.transportador_parceiro_id' => ['nullable', 'integer', 'exists:parceiros,id'],
            'frete.transportador_cnpj' => [
                $manual ? 'required_without:frete.transportador_parceiro_id' : 'nullable',
                'string',
                'max:18',
            ],
            'frete.prazo_dias' => ['nullable', 'integer', 'min:0'],
            'frete.caixa' => ['nullable', 'array'],
            'itens' => [$criar ? 'required' : 'sometimes', 'array', 'min:1'],
            'itens.*.produto_id' => [$criar ? 'required' : 'required_with:itens', 'integer', 'exists:produtos,id'],
            'itens.*.qtde' => ['nullable', 'numeric'],
            'itens.*.preco_unitario' => [$criar ? 'required' : 'required_with:itens', 'numeric'],
            'itens.*.volume_ids' => ['sometimes', 'array'],
            'itens.*.volume_ids.*' => ['integer', 'min:1'],
        ];
    }

    public function confirmar(Request $request, int $id): JsonResponse
    {
        $venda = $this->vendas->confirmar($this->vendas->obter($id), $request->user());

        return response()->json($this->toOut($venda));
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        $venda = $this->vendas->cancelar($this->vendas->obter($id), $request->user());

        return response()->json($this->toOut($venda));
    }

    /**
     * @return array<string, mixed>
     */
    private function toOut(Venda $v): array
    {
        $nRolos = 0;
        $itens = $v->itens->map(function ($i) use (&$nRolos) {
            $vols = $i->volumesVinculo->map(fn ($link) => [
                'id' => $link->estoque_volume_id,
                'codigo' => $link->volume?->codigo,
                'qtde' => (string) ($link->volume?->qtde ?? $link->qtde),
                'status' => $link->volume?->status,
                'modelo_id' => $link->volume?->modelo_id
                    ? (int) $link->volume->modelo_id
                    : null,
                'modelo_nome' => $link->volume?->modelo?->nome,
            ])->values()->all();
            $nRolos += count($vols);
            $texto = $vols !== []
                ? $this->volumesSvc->textoComposicao(
                    $i->volumesVinculo->map(fn ($l) => $l->volume)->filter()
                )
                : null;

            // Preferência: modelo dos rolos (mesmo SKU · vários modelos); fallback default do SKU.
            $modeloId = null;
            $modeloCodigo = null;
            $modeloNome = null;
            $modelosVol = [];
            foreach ($i->volumesVinculo as $link) {
                $vol = $link->volume;
                if (! $vol) {
                    continue;
                }
                $mid = $vol->modelo_id ? (int) $vol->modelo_id : null;
                if ($mid === null) {
                    continue;
                }
                $modelosVol[$mid] = [
                    'id' => $mid,
                    'codigo' => $vol->modelo?->codigo,
                    'nome' => $vol->modelo?->nome,
                ];
            }
            if (count($modelosVol) === 1) {
                $unico = array_values($modelosVol)[0];
                $modeloId = $unico['id'];
                $modeloCodigo = $unico['codigo'];
                $modeloNome = $unico['nome'];
            } elseif (count($modelosVol) > 1) {
                $nomes = array_values(array_filter(array_map(
                    static fn (array $m) => trim((string) ($m['nome'] ?? '')),
                    $modelosVol,
                )));
                $modeloNome = $nomes !== [] ? implode(' · ', $nomes) : null;
            } else {
                $modeloId = $i->produto?->modelo_id ? (int) $i->produto->modelo_id : null;
                $modeloCodigo = $i->produto?->modelo?->codigo;
                $modeloNome = $i->produto?->modelo?->nome;
            }

            return [
                'n_item' => $i->n_item,
                'produto_id' => $i->produto_id,
                'produto_codigo' => $i->produto?->codigo,
                'descricao' => $i->produto?->descricao,
                'modelo_id' => $modeloId,
                'modelo_codigo' => $modeloCodigo,
                'modelo_nome' => $modeloNome,
                'unidade' => $i->produto?->unidade_interna,
                'qtde' => (string) $i->qtde,
                'preco_unitario' => (string) $i->preco_unitario,
                'total' => (string) $i->total,
                'volumes' => $vols,
                'volumes_qtde' => count($vols),
                'composicao_texto' => $texto,
            ];
        })->values()->all();

        $tipo = $v->tipo_entrega ?: Venda::ENTREGA_RETIRAR;
        $freteValor = number_format((float) ($v->frete_valor ?? 0), 2, '.', '');
        $totalItens = '0.00';
        foreach ($v->itens as $i) {
            $totalItens = bcadd($totalItens, (string) $i->total, 2);
        }

        $dfsStatus = $v->relationLoaded('faturamento')
            ? ($v->faturamento?->dfs?->status)
            : null;
        if ($dfsStatus === null && $v->status === 'FATURADA') {
            $v->loadMissing('faturamento.dfs:id,faturamento_id,codigo,status');
            $dfsStatus = $v->faturamento?->dfs?->status;
        }

        return [
            'id' => $v->id,
            'codigo' => $v->codigo,
            'status' => $v->status,
            'status_label' => $this->statusLabel($v->status, $dfsStatus),
            'dfs_status' => $dfsStatus,
            'total' => (string) $v->total,
            'total_itens' => $totalItens,
            'ajuste' => $v->ajusteValor(),
            'observacao' => $v->observacao,
            'n_caixas' => $v->n_caixas,
            'rolos_por_caixa' => $v->rolos_por_caixa,
            'especie_volume' => $v->especie_volume ?: ($nRolos > 0 ? 'CAIXA' : null),
            'tipo_entrega' => $tipo,
            'endereco_entrega' => $v->enderecoEntrega(),
            'frete' => $tipo === Venda::ENTREGA_TERCEIROS ? [
                'valor' => $freteValor,
                'origem' => $v->freteOrigem(),
                'servico_id' => $v->frete_servico_id,
                'servico_nome' => $v->frete_servico_nome,
                'transportadora' => $v->frete_transportadora,
                'transportador_parceiro_id' => $v->frete_transportador_parceiro_id,
                'transportador_cnpj' => $v->frete_transportador_cnpj,
                'prazo_dias' => $v->frete_prazo_dias,
                'caixa' => ($v->frete_altura || $v->frete_peso_kg) ? [
                    'altura' => $v->frete_altura !== null ? (float) $v->frete_altura : null,
                    'largura' => $v->frete_largura !== null ? (float) $v->frete_largura : null,
                    'comprimento' => $v->frete_comprimento !== null ? (float) $v->frete_comprimento : null,
                    'peso_kg' => $v->frete_peso_kg !== null ? (float) $v->frete_peso_kg : null,
                ] : null,
                'etiqueta_id' => $v->frete_etiqueta_id,
                'etiqueta_status' => $v->frete_etiqueta_status,
                'tracking' => $v->frete_tracking,
                'elegivel_etiqueta' => $v->elegivelEtiquetaSuperFrete(),
            ] : null,
            'cobranca' => [
                'status' => $v->cobranca_status ?: 'DISPENSADA',
                'valor' => $v->cobranca_valor !== null
                    ? number_format((float) $v->cobranca_valor, 2, '.', '')
                    : null,
                'pix_copia_cola' => $v->cobranca_pix_copia_cola,
                'linha_digitavel' => $v->cobranca_linha_digitavel,
                'emitida_em' => $v->cobranca_emitida_em?->toIso8601String(),
                'paga_em' => $v->cobranca_paga_em?->toIso8601String(),
            ],
            'recebimentos' => $v->relationLoaded('recebimentos')
                ? $v->recebimentos->map(fn ($m) => $this->conciliacao->movimentoResumo($m))->values()->all()
                : [],
            'checkout' => [
                'frete_url' => $v->checkout_frete_token
                    ? rtrim((string) config('literp.checkout.public_base_url'), '/').'/p/'.$v->checkout_frete_token
                    : null,
                'cobranca_url' => $v->checkout_cobranca_token
                    ? rtrim((string) config('literp.checkout.public_base_url'), '/').'/p/'.$v->checkout_cobranca_token
                    : null,
                'precisa_escolher_frete' => $tipo === Venda::ENTREGA_TERCEIROS && ! $v->temFreteTerceiros(),
                'pode_emitir_cobranca' => $this->checkout->podeEmitirCobranca($v),
                'pode_dispensar_cobranca' => $this->checkout->podeDispensarCobranca($v),
                'pode_confirmar' => $v->status === 'RASCUNHO'
                    && $this->checkout->aptaParaFaturarPorCobranca($v)
                    && (
                        ($v->tipo_entrega ?? 'RETIRAR') !== 'TERCEIROS'
                        || $v->temFreteTerceiros()
                    ),
                'pode_faturar' => $this->checkout->aptaParaFaturarPorCobranca($v),
            ],
            'n_rolos' => $nRolos,
            'parceiro_id' => $v->parceiro_id,
            'cliente' => $v->cliente ? [
                'id' => $v->cliente->id,
                'codigo' => $v->cliente->codigo,
                'nome' => $v->cliente->nome,
                'documento' => $v->cliente->documento,
            ] : null,
            'itens' => $itens,
            'confirmado_em' => $v->confirmado_em?->toIso8601String(),
            'cancelado_em' => $v->cancelado_em?->toIso8601String(),
            'created_at' => $v->created_at?->toIso8601String(),
            'avisos' => [
                'estoque' => 'Confirmar valida saldo e reserva rolos (se houver). Baixa de estoque/volumes só na NF-e oficial (ADR-008/009).',
            ],
        ];
    }

    /**
     * Rótulo da lista: separa faturamento comercial (FAT) de NF-e (DFS).
     */
    private function statusLabel(string $status, ?string $dfsStatus): string
    {
        return match ($status) {
            'RASCUNHO' => 'Rascunho',
            'CONFIRMADA' => 'Confirmada',
            'CANCELADA' => 'Cancelada',
            'FATURADA' => match ($dfsStatus) {
                'AUTORIZADO' => 'Faturada · NF ok',
                'CANCELADO' => 'Faturada · NF cancelada',
                'REJEITADO' => 'Faturada · NF rejeitada',
                'PLANEJADO', 'PROCESSANDO', null, '' => 'Faturada · NF pendente',
                default => 'Faturada · NF '.$dfsStatus,
            },
            default => $status,
        };
    }
}

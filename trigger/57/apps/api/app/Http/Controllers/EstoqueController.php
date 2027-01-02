<?php

namespace App\Http\Controllers;

use App\Models\EstoqueMovimento;
use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Produto;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Estoque\EstoqueMovimentoService;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Produtos\ModeloService;
use App\Services\Produtos\UnidadeEtiquetaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EstoqueController extends Controller
{
    public function __construct(
        private readonly EstoqueMovimentoService $movimentosSvc,
        private readonly EstoqueVolumeService $volumesSvc,
        private readonly ModeloService $modelosSvc,
        private readonly AuditoriaService $auditoria,
        private readonly UnidadeEtiquetaService $unidadeEtiqueta,
    ) {}

    public function saldos(): JsonResponse
    {
        $rows = EstoqueSaldo::query()
            ->with([
                'produto:id,codigo,descricao,unidade_interna,estoqueavel,modelo_id',
                'produto.modelo:id,codigo,nome',
            ])
            ->orderBy('produto_id')
            ->get();
        $produtoIds = $rows->pluck('produto_id')->map(fn ($id) => (int) $id)->all();
        $resumo = $this->volumesSvc->resumoDisponivelPorProduto($produtoIds);

        // Agregação por (SKU × modelo) a partir dos rolos — custo médio permanece no saldo do SKU.
        $custoPorProduto = [];
        foreach ($rows as $s) {
            $custoPorProduto[(int) $s->produto_id] = (string) $s->custo_medio;
        }
        $porModelo = [];
        if ($produtoIds !== []) {
            $vols = EstoqueVolume::query()
                ->with(['modelo:id,codigo,nome', 'produto:id,codigo,descricao,unidade_interna,modelo_id', 'produto.modelo:id,codigo,nome'])
                ->whereIn('produto_id', $produtoIds)
                ->where('status', 'DISPONIVEL')
                ->get();
            foreach ($vols as $v) {
                $pid = (int) $v->produto_id;
                $mid = $v->modelo_id
                    ? (int) $v->modelo_id
                    : ($v->produto?->modelo_id ? (int) $v->produto->modelo_id : null);
                // Uma linha por SKU×modelo (não fundir SKUs distintos no mesmo modelo).
                $chave = $mid ? 'p-'.$pid.'-m-'.$mid : 'p-'.$pid.'-sem';
                if (! isset($porModelo[$chave])) {
                    $porModelo[$chave] = [
                        'produto_id' => $pid,
                        'produto_codigo' => $v->produto?->codigo,
                        'descricao' => $v->produto?->descricao,
                        'modelo_id' => $mid,
                        'modelo_codigo' => $v->modelo?->codigo ?? $v->produto?->modelo?->codigo,
                        'modelo_nome' => $v->modelo?->nome ?? $v->produto?->modelo?->nome,
                        'unidade' => $v->produto?->unidade_interna,
                        'qtde' => '0',
                        'custo_medio' => $custoPorProduto[$pid] ?? '0',
                        'volumes_disponiveis' => 0,
                    ];
                }
                $porModelo[$chave]['qtde'] = bcadd($porModelo[$chave]['qtde'], (string) $v->qtde, 6);
                $porModelo[$chave]['volumes_disponiveis']++;
            }
        }

        $saldos = $rows->map(function (EstoqueSaldo $s) use ($resumo) {
            $vol = $resumo[(int) $s->produto_id] ?? null;

            return [
                'produto_id' => $s->produto_id,
                'produto_codigo' => $s->produto?->codigo,
                'descricao' => $s->produto?->descricao,
                'modelo_id' => $s->produto?->modelo_id ? (int) $s->produto->modelo_id : null,
                'modelo_codigo' => $s->produto?->modelo?->codigo,
                'modelo_nome' => $s->produto?->modelo?->nome,
                'unidade' => $s->produto?->unidade_interna,
                'qtde' => (string) $s->qtde,
                'custo_medio' => (string) $s->custo_medio,
                'volumes_disponiveis' => $vol['volumes_disponiveis'] ?? 0,
                'qtde_volumes' => $vol['qtde_volumes'] ?? null,
            ];
        });

        return response()->json([
            'saldos' => $saldos,
            'saldos_por_modelo' => array_values($porModelo),
        ]);
    }

    public function volumes(Request $request): JsonResponse
    {
        $produtoId = $request->query('produto_id');
        $livrePicking = filter_var($request->query('livre_picking'), FILTER_VALIDATE_BOOLEAN);
        $q = EstoqueVolume::query()
            ->with([
                'produto:id,codigo,descricao,unidade_interna,modelo_id',
                'produto.modelo:id,codigo,nome',
                'modelo:id,codigo,nome',
            ]);
        if ($produtoId !== null && $produtoId !== '') {
            $q->where('produto_id', (int) $produtoId);
        }
        if ($request->query('status')) {
            $q->where('status', (string) $request->query('status'));
        }
        // Picking de venda: oculta rolos já vinculados (unique venda_item_volumes).
        if ($livrePicking) {
            $q->whereNotExists(function ($sub) {
                $sub->selectRaw('1')
                    ->from('venda_item_volumes')
                    ->whereColumn('venda_item_volumes.estoque_volume_id', 'estoque_volumes.id');
            });
            // FIFO e sem teto curto: o select da venda precisa ver todos os rolos livres
            // (um limit(200) por id desc escondia modelos mais antigos com saldo real).
            $q->orderBy('id')->limit(5000);
        } else {
            $q->orderByDesc('id')->limit(200);
        }

        $volumes = $q->get()->map(function (EstoqueVolume $v) {
            // Preferência: modelo do rolo (linha da NF); fallback default do SKU.
            $modeloId = $v->modelo_id ? (int) $v->modelo_id : ($v->produto?->modelo_id ? (int) $v->produto->modelo_id : null);
            $modeloCodigo = $v->modelo?->codigo ?? $v->produto?->modelo?->codigo;
            $modeloNome = $v->modelo?->nome ?? $v->produto?->modelo?->nome;

            return [
                'id' => $v->id,
                'codigo' => $v->codigo,
                'produto_id' => $v->produto_id,
                'produto_codigo' => $v->produto?->codigo,
                'descricao' => $v->produto?->descricao,
                'modelo_id' => $modeloId,
                'modelo_codigo' => $modeloCodigo,
                'modelo_nome' => $modeloNome,
                'unidade' => $v->produto?->unidade_interna,
                'qtde' => (string) $v->qtde,
                'status' => $v->status,
                'documento_entrada_id' => $v->documento_entrada_id,
                'n_item' => $v->n_item,
                'observacao' => $v->observacao,
                'created_at' => $v->created_at?->toIso8601String(),
            ];
        });

        return response()->json(['volumes' => $volumes]);
    }

    public function movimentos(): JsonResponse
    {
        $movs = EstoqueMovimento::query()
            ->with([
                'produto:id,codigo,descricao,modelo_id',
                'produto.modelo:id,codigo,nome',
            ])
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (EstoqueMovimento $m) => [
                'codigo' => $m->codigo,
                'tipo' => $m->tipo,
                'produto_codigo' => $m->produto?->codigo,
                'descricao' => $m->produto?->descricao,
                'modelo_id' => $m->produto?->modelo_id ? (int) $m->produto->modelo_id : null,
                'modelo_codigo' => $m->produto?->modelo?->codigo,
                'modelo_nome' => $m->produto?->modelo?->nome,
                'qtde' => (string) $m->qtde,
                'custo_unitario' => (string) $m->custo_unitario,
                'observacao' => $m->observacao,
                'documento_entrada_id' => $m->documento_entrada_id,
                'n_item' => $m->n_item,
                'created_at' => $m->created_at?->toIso8601String(),
            ]);

        return response()->json(['movimentos' => $movs]);
    }

    public function ajuste(Request $request): JsonResponse
    {
        $data = $request->validate([
            'produto_id' => ['required', 'integer', 'exists:produtos,id'],
            'sentido' => ['required', 'string', Rule::in(['entrada', 'saida'])],
            'qtde' => ['required', 'numeric', 'gt:0'],
            'custo_unitario' => ['nullable', 'numeric', 'min:0'],
            'motivo' => ['required', 'string', 'max:80'],
            'observacao' => ['nullable', 'string', 'max:200'],
            // ADR_016 — mesmo contrato de modelo do Receber NF (por rolo na entrada).
            'modelo_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'modelo_novo' => ['sometimes', 'nullable', 'string', 'max:255'],
            // ADR_015 — mesma composição opcional do Receber NF (só entrada).
            'qcom_significa' => ['nullable', 'string', Rule::in(['ETIQUETAS', 'ROLOS'])],
            'composicao' => ['nullable', 'array'],
            'composicao.*.rolos' => ['required_with:composicao', 'integer', 'min:1'],
            'composicao.*.etiquetas_por_rolo' => ['required_with:composicao', 'numeric', 'gt:0'],
            'volumes' => ['nullable', 'array'],
            'volumes.*.qtde' => ['required_with:volumes', 'numeric', 'gt:0'],
        ]);

        $produto = Produto::query()->findOrFail((int) $data['produto_id']);
        $sentido = (string) $data['sentido'];
        $qtdeInformada = (string) $data['qtde'];
        $custoInformado = array_key_exists('custo_unitario', $data) && $data['custo_unitario'] !== null
            ? (string) $data['custo_unitario']
            : null;
        $composicao = isset($data['composicao']) && is_array($data['composicao']) ? $data['composicao'] : null;
        $volumesIn = isset($data['volumes']) && is_array($data['volumes']) ? $data['volumes'] : null;
        $temVolumes = $composicao !== null || $volumesIn !== null;

        if ($temVolumes && $sentido !== 'entrada') {
            throw ValidationException::withMessages([
                'composicao' => 'Declarar rolos só é permitido na entrada manual.',
            ]);
        }

        // Modelo: payload explícito (ADR_016) · omitido = fallback do SKU (compat clientes antigos).
        $pedidoModelo = array_key_exists('modelo_id', $data) || array_key_exists('modelo_novo', $data);
        $modeloIdVolume = $produto->modelo_id ? (int) $produto->modelo_id : null;
        $modeloCodigo = $produto->modelo?->codigo;
        $modeloNome = $produto->modelo?->nome;
        if ($pedidoModelo) {
            if ($sentido !== 'entrada') {
                throw ValidationException::withMessages([
                    'modelo_id' => 'Modelo só se aplica na entrada manual (rolos).',
                ]);
            }
            $mid = isset($data['modelo_id']) && $data['modelo_id'] !== null && $data['modelo_id'] !== ''
                ? (int) $data['modelo_id']
                : null;
            $novo = isset($data['modelo_novo']) && trim((string) $data['modelo_novo']) !== ''
                ? trim((string) $data['modelo_novo'])
                : null;
            $resolvedModelo = $this->modelosSvc->resolver($mid, $novo);
            if ($resolvedModelo === null) {
                $modeloIdVolume = null;
                $modeloCodigo = null;
                $modeloNome = null;
            } else {
                $modeloSkuNesteDoc = [];
                $applied = $this->modelosSvc->aplicarAoProdutoNaEntrada(
                    $produto,
                    $resolvedModelo,
                    $modeloSkuNesteDoc,
                );
                $produto = $applied['produto'];
                $modeloIdVolume = (int) $resolvedModelo['modelo']->id;
                $modeloCodigo = $resolvedModelo['modelo']->codigo;
                $modeloNome = $resolvedModelo['modelo']->nome;
            }
        } else {
            $produto->loadMissing('modelo:id,codigo,nome');
            $modeloCodigo = $produto->modelo?->codigo;
            $modeloNome = $produto->modelo?->nome;
        }

        $qtdeMov = $qtdeInformada;
        $qtdesIntVol = null;
        $resolvedVol = null;

        if ($temVolumes) {
            $modo = isset($data['qcom_significa'])
                ? strtoupper(trim((string) $data['qcom_significa']))
                : 'ETIQUETAS';
            // n_item=1: chave de erro estável (espelho da linha única do ajuste).
            $resolvedVol = $this->volumesSvc->resolverParaEntrada(
                $produto,
                $modo,
                $qtdeInformada,
                $composicao,
                $volumesIn,
                1,
            );
            $qtdeMov = $resolvedVol['qtde_mov'];
            $qtdesIntVol = $resolvedVol['qtdes_internas'];

            // ROLOS: custo informado = R$/rolo (leitura comercial NF 6881) → MOV em R$/etiqueta.
            if (
                $resolvedVol['modo'] === 'ROLOS'
                && $custoInformado !== null
                && $custoInformado !== ''
                && bccomp($qtdeMov, '0', 6) === 1
            ) {
                $total = bcmul($custoInformado, $qtdeInformada, 6);
                $custoInformado = bcdiv($total, $qtdeMov, 6);
            }
        }

        $observacao = $data['observacao'] ?? null;
        if ($resolvedVol !== null) {
            $tag = $resolvedVol['modo'].' · '.$resolvedVol['n_rolos'].' rolo(s)';
            $observacao = $observacao !== null && trim((string) $observacao) !== ''
                ? trim((string) $observacao).' · '.$tag
                : $tag;
        }

        $user = $request->user();
        $payload = DB::transaction(function () use (
            $produto,
            $sentido,
            $qtdeMov,
            $user,
            $custoInformado,
            $data,
            $observacao,
            $qtdesIntVol,
            $resolvedVol,
            $modeloIdVolume,
        ) {
            $res = $this->movimentosSvc->ajusteManual(
                $produto,
                $sentido,
                $qtdeMov,
                $user,
                $custoInformado,
                (string) $data['motivo'],
                $observacao,
            );

            $volumesOut = null;
            $volumesQtde = null;
            if ($qtdesIntVol !== null) {
                $this->unidadeEtiqueta->normalizar($produto, $user, 'ajuste '.$res['movimento']->codigo);
                $criados = $this->volumesSvc->criarNaEntrada(
                    $produto,
                    $res['movimento'],
                    $qtdesIntVol,
                    null,
                    null,
                    $user,
                    $modeloIdVolume,
                );
                $volumesOut = array_map(static fn (EstoqueVolume $v) => [
                    'codigo' => $v->codigo,
                    'qtde' => (string) $v->qtde,
                    'status' => $v->status,
                    'modelo_id' => $v->modelo_id ? (int) $v->modelo_id : null,
                ], $criados);
                $volumesQtde = count($criados);
            }

            return [
                'res' => $res,
                'volumes' => $volumesOut,
                'volumes_qtde' => $volumesQtde,
                'qcom_significa' => $resolvedVol['modo'] ?? null,
            ];
        });

        $res = $payload['res'];

        $this->auditoria->registrar(
            'estoque.ajuste',
            $user,
            'estoque_movimento',
            $res['movimento']->id,
            after: [
                'codigo' => $res['movimento']->codigo,
                'tipo' => $res['movimento']->tipo,
                'sentido' => $sentido,
                'produto' => $produto->codigo,
                'modelo_id' => $modeloIdVolume,
                'modelo' => $modeloCodigo,
                'qtde' => (string) $res['movimento']->qtde,
                'saldo' => (string) $res['saldo']->qtde,
                'volumes_qtde' => $payload['volumes_qtde'],
            ],
            meta: [
                'motivo' => $data['motivo'],
                'qcom_significa' => $payload['qcom_significa'],
                'modelo_nome' => $modeloNome,
            ],
            request: $request,
        );

        $body = [
            'movimento' => [
                'codigo' => $res['movimento']->codigo,
                'tipo' => $res['movimento']->tipo,
                'qtde' => (string) $res['movimento']->qtde,
                'custo_unitario' => (string) $res['movimento']->custo_unitario,
                'observacao' => $res['movimento']->observacao,
            ],
            'saldo' => [
                'produto_id' => $res['saldo']->produto_id,
                'produto_codigo' => $produto->codigo,
                'qtde' => (string) $res['saldo']->qtde,
                'custo_medio' => (string) $res['saldo']->custo_medio,
            ],
        ];
        if ($payload['volumes'] !== null) {
            $body['volumes'] = $payload['volumes'];
            $body['volumes_qtde'] = $payload['volumes_qtde'];
            $body['qcom_significa'] = $payload['qcom_significa'];
        }

        return response()->json($body, 201);
    }
}

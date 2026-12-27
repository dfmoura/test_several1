<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Services\Comercial\PedidoService;
use App\Services\Estoque\PedidoCaixaEnvioService;
use App\Services\Estoque\PedidoCaixasPedido;
use App\Services\Producao\OrdemProducaoService;
use App\Services\Producao\OrdemServicoService;
use App\Services\Producao\RastreioInsumosService;
use App\Support\ListPeriodo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PedidoController extends Controller
{
    public function __construct(
        private readonly PedidoService $pedidos,
        private readonly OrdemProducaoService $ops,
        private readonly OrdemServicoService $oss,
        private readonly RastreioInsumosService $rastreio,
        private readonly PedidoCaixasPedido $caixasPedido,
        private readonly PedidoCaixaEnvioService $caixasEnvio,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:'.implode(',', Pedido::STATUSES)],
            ...ListPeriodo::rules(),
        ]);

        return response()->json([
            'data' => $this->pedidos->list(
                $this->empresa(),
                $validated['q'] ?? null,
                $validated['status'] ?? null,
                $validated['de'] ?? null,
                $validated['ate'] ?? null,
            ),
            'meta' => ['statuses' => Pedido::STATUSES],
        ]);
    }

    public function show(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresa($pedido);

        $data = $this->pedidos->show($pedido);
        $data['rastreio'] = $this->rastreio->paraPedido($this->empresa(), $pedido);

        return response()->json(['data' => $data]);
    }

    public function abrirOp(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'pedido_item_id' => ['required', 'integer'],
        ]);

        $item = PedidoItem::query()
            ->where('pedido_id', $pedido->id)
            ->where('id', (int) $data['pedido_item_id'])
            ->firstOrFail();

        return response()->json([
            'data' => $this->ops->abrir($this->empresa(), $pedido, $item),
        ], 201);
    }

    public function abrirOs(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'pedido_item_id' => ['required', 'integer'],
        ]);

        $item = PedidoItem::query()
            ->where('pedido_id', $pedido->id)
            ->where('id', (int) $data['pedido_item_id'])
            ->firstOrFail();

        return response()->json([
            'data' => $this->oss->abrir($this->empresa(), $pedido, $item),
        ], 201);
    }

    public function separarRevenda(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'pedido_item_id' => ['required', 'integer'],
            'caixa_produto_id' => ['nullable', 'integer', 'min:1'],
            'qtde_caixas' => ['nullable', 'integer', 'min:1', 'max:9999'],
            'conteudo_caixas' => ['nullable', 'array'],
            'conteudo_caixas.*' => \App\Support\PadraoDecimal::rules(\App\Support\PadraoDecimal::SCALE_QTY, true),
        ]);

        $item = PedidoItem::query()
            ->where('pedido_id', $pedido->id)
            ->where('id', (int) $data['pedido_item_id'])
            ->firstOrFail();

        return response()->json([
            'data' => $this->pedidos->separarRevenda(
                $this->empresa(),
                $pedido,
                $item,
                [],
                isset($data['caixa_produto_id']) ? (int) $data['caixa_produto_id'] : null,
                isset($data['qtde_caixas']) ? (int) $data['qtde_caixas'] : null,
                is_array($data['conteudo_caixas'] ?? null) ? array_values($data['conteudo_caixas']) : null,
            ),
        ]);
    }

    public function sugerirCaixasPedido(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeCaixasPedidoRead($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'qtde_caixas' => ['required', 'integer', 'min:1', 'max:9999'],
        ]);

        if (! $this->caixasPedido->ehMisto($pedido)) {
            throw ValidationException::withMessages([
                'pedido' => ['A sugestão de caixa desta revenda fica em A separar.'],
            ]);
        }

        return response()->json([
            'data' => $this->caixasEnvio->sugerirPacking(
                $this->empresa(),
                $pedido,
                (int) $data['qtde_caixas'],
            ),
        ]);
    }

    public function confirmarCaixasPedido(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeCaixasPedidoWrite($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'caixa_produto_id' => ['required', 'integer', 'min:1'],
            'qtde_caixas' => ['required', 'integer', 'min:1', 'max:9999'],
            'caixas' => ['nullable', 'array', 'min:1'],
            'caixas.*.sequencia' => ['required', 'integer', 'min:1'],
            'caixas.*.qtde' => \App\Support\PadraoDecimal::rules(\App\Support\PadraoDecimal::SCALE_QTY, true),
            'caixas.*.bobina_chaves' => ['nullable', 'array'],
            'caixas.*.bobina_chaves.*' => ['string', 'max:40'],
            'caixas.*.revenda' => ['nullable', 'array'],
            'caixas.*.revenda.*.pedido_item_id' => ['required', 'integer', 'min:1'],
            'caixas.*.revenda.*.qtde' => \App\Support\PadraoDecimal::rules(\App\Support\PadraoDecimal::SCALE_QTY, true),
        ]);

        $this->caixasPedido->confirmar(
            $this->empresa(),
            $pedido,
            (int) $data['caixa_produto_id'],
            (int) $data['qtde_caixas'],
        );
        $pedidoFresh = $pedido->fresh(['itens']) ?? $pedido;
        $this->caixasEnvio->sincronizar($this->empresa(), $pedidoFresh);
        if (is_array($data['caixas'] ?? null) && $data['caixas'] !== []) {
            $this->caixasEnvio->confirmarConteudo(
                $this->empresa(),
                $pedidoFresh->fresh(['itens']) ?? $pedidoFresh,
                $data['caixas'],
            );
        }

        $dataOut = $this->pedidos->show($pedido->fresh());
        $dataOut['rastreio'] = $this->rastreio->paraPedido($this->empresa(), $pedido);

        return response()->json(['data' => $dataOut]);
    }

    public function confirmarConteudoCaixas(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeCaixasPedidoWrite($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'caixas' => ['required', 'array', 'min:1'],
            'caixas.*.sequencia' => ['required', 'integer', 'min:1'],
            'caixas.*.qtde' => \App\Support\PadraoDecimal::rules(\App\Support\PadraoDecimal::SCALE_QTY, true),
            'caixas.*.bobina_chaves' => ['nullable', 'array'],
            'caixas.*.bobina_chaves.*' => ['string', 'max:40'],
            'caixas.*.revenda' => ['nullable', 'array'],
            'caixas.*.revenda.*.pedido_item_id' => ['required', 'integer', 'min:1'],
            'caixas.*.revenda.*.qtde' => \App\Support\PadraoDecimal::rules(\App\Support\PadraoDecimal::SCALE_QTY, true),
        ]);

        $this->caixasEnvio->confirmarConteudo(
            $this->empresa(),
            $pedido,
            is_array($data['caixas'] ?? null) ? $data['caixas'] : [],
        );

        $dataOut = $this->pedidos->show($pedido->fresh());
        $dataOut['rastreio'] = $this->rastreio->paraPedido($this->empresa(), $pedido);

        return response()->json(['data' => $dataOut]);
    }

    public function atualizarPedidoCliente(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizePedidoClienteWrite($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'pedido_cliente' => ['nullable', 'string', 'max:60'],
        ]);

        return response()->json([
            'data' => $this->pedidos->atualizarPedidoCliente(
                $this->empresa(),
                $pedido,
                $data['pedido_cliente'] ?? null,
            ),
        ]);
    }

    public function atualizarDesconto(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizePedidoClienteWrite($request);
        $this->assertEmpresa($pedido);

        $data = $request->validate([
            'valor_desconto' => ['nullable', 'numeric', 'min:0'],
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        return response()->json([
            'data' => $this->pedidos->atualizarDesconto(
                $this->empresa(),
                $pedido,
                $data['valor_desconto'] ?? 0,
                $data['motivo'],
            ),
        ]);
    }

    private function authorizeRead(Request $request): void
    {
        if (! $request->user()->can('producao.ler') && ! $request->user()->can('orcamento.ler')) {
            abort(403);
        }
    }

    private function authorizeWrite(Request $request): void
    {
        if (! $request->user()->can('producao.escrever')) {
            abort(403);
        }
    }

    private function authorizeCaixasPedidoWrite(Request $request): void
    {
        $user = $request->user();
        if (! $user?->can('producao.escrever') && ! $user?->can('estoque.escrever')) {
            abort(403);
        }
    }

    private function authorizeCaixasPedidoRead(Request $request): void
    {
        $user = $request->user();
        if (! $user?->can('producao.ler') && ! $user?->can('orcamento.ler') && ! $user?->can('estoque.ler')) {
            abort(403);
        }
    }

    private function authorizePedidoClienteWrite(Request $request): void
    {
        if (! $request->user()->can('orcamento.escrever') && ! $request->user()->can('faturamento.escrever')) {
            abort(403);
        }
    }

    private function empresa(): Empresa
    {
        $empresa = app('empresa');
        if (! $empresa instanceof Empresa) {
            abort(400, 'Empresa não selecionada.');
        }

        return $empresa;
    }

    private function assertEmpresa(Pedido $pedido): void
    {
        if ($pedido->empresa_id !== $this->empresa()->id) {
            abort(404);
        }
    }
}

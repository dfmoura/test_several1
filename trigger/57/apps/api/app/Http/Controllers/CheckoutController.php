<?php

namespace App\Http\Controllers;

use App\Models\Venda;
use App\Services\Checkout\CheckoutLinkService;
use App\Services\Vendas\VendaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checkout público + links autenticados (ADR-018).
 */
class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutLinkService $checkout,
        private readonly VendaService $vendas,
    ) {}

    public function publicoShow(string $token): JsonResponse
    {
        return response()->json($this->checkout->resolverPublico($token));
    }

    public function publicoEscolherFrete(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'servico_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(
            $this->checkout->escolherFretePublico($token, ['servico_id' => (int) $data['servico_id']])
        );
    }

    public function publicoSimularPagamento(string $token): JsonResponse
    {
        return response()->json($this->checkout->simularPagamentoPublico($token));
    }

    public function publicoSincronizarPagamento(string $token): JsonResponse
    {
        return response()->json($this->checkout->sincronizarPagamentoPublico($token));
    }

    public function publicoEmitirCobranca(string $token): JsonResponse
    {
        return response()->json($this->checkout->emitirCobrancaPublico($token));
    }

    public function statusIntegracao(): JsonResponse
    {
        return response()->json($this->checkout->statusIntegracao());
    }

    public function linkFrete(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'opcoes' => ['required', 'array', 'min:1'],
            'opcoes.*.servico_id' => ['required', 'integer', 'min:1'],
            'opcoes.*.preco' => ['required', 'numeric', 'min:0.01'],
            'opcoes.*.servico_nome' => ['nullable', 'string', 'max:80'],
            'opcoes.*.transportadora' => ['nullable', 'string', 'max:100'],
            'opcoes.*.prazo_dias' => ['nullable', 'integer', 'min:0'],
            'opcoes.*.caixa' => ['nullable', 'array'],
        ]);

        $venda = $this->vendas->obter($id);
        $link = $this->checkout->gerarLinkFrete($venda, $data['opcoes']);

        return response()->json($link);
    }

    public function emitirCobranca(int $id): JsonResponse
    {
        $venda = $this->vendas->obter($id);
        $link = $this->checkout->emitirCobrancaELink($venda);

        return response()->json($link);
    }

    public function dispensarCobranca(int $id): JsonResponse
    {
        $venda = $this->checkout->dispensarCobranca($this->vendas->obter($id));

        return response()->json([
            'cobranca_status' => $venda->cobranca_status,
            'pode_confirmar' => $venda->status === 'RASCUNHO'
                && $this->checkout->aptaParaFaturarPorCobranca($venda)
                && (
                    ($venda->tipo_entrega ?? 'RETIRAR') !== 'TERCEIROS'
                    || $venda->temFreteTerceiros()
                ),
            'pode_faturar' => $this->checkout->aptaParaFaturarPorCobranca($venda),
        ]);
    }

    public function sincronizarPagamento(int $id): JsonResponse
    {
        $venda = $this->checkout->sincronizarPagamento($this->vendas->obter($id));

        return response()->json([
            'cobranca_status' => $venda->cobranca_status,
            'cobranca_paga_em' => $venda->cobranca_paga_em?->toIso8601String(),
            'pode_confirmar' => $venda->status === 'RASCUNHO'
                && $this->checkout->aptaParaFaturarPorCobranca($venda)
                && (
                    ($venda->tipo_entrega ?? 'RETIRAR') !== 'TERCEIROS'
                    || $venda->temFreteTerceiros()
                ),
            'pode_faturar' => $this->checkout->aptaParaFaturarPorCobranca($venda),
        ]);
    }
}

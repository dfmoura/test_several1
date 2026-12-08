<?php

namespace App\Http\Controllers;

use App\Models\LicencaFatura;
use App\Services\Licenca\LicencaAcessoService;
use App\Services\Licenca\LicencaCobrancaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Status / quitação da licença — qualquer usuário autenticado (ADR-021).
 */
class LicencaController extends Controller
{
    public function __construct(
        private readonly LicencaAcessoService $acesso,
        private readonly LicencaCobrancaService $cobranca,
    ) {}

    public function status(Request $request): JsonResponse
    {
        return response()->json([
            'licenca' => $this->acesso->snapshot($request->user()),
            'catalogo' => $this->acesso->catalogoDto(),
        ]);
    }

    public function faturaAberta(Request $request): JsonResponse
    {
        $fatura = LicencaFatura::query()
            ->with('itens')
            ->where('status', LicencaFatura::STATUS_ABERTA)
            ->orderBy('vencimento')
            ->first();

        if (! $fatura) {
            return response()->json(['fatura' => null]);
        }

        $this->cobranca->sincronizar($fatura);

        return response()->json([
            'fatura' => $this->acesso->faturaDto($fatura->fresh(['itens']) ?? $fatura),
            'licenca' => $this->acesso->snapshot($request->user()),
        ]);
    }

    public function sincronizar(Request $request): JsonResponse
    {
        $fatura = $this->faturaAbertaOuFalhar();
        $this->cobranca->sincronizar($fatura);

        return response()->json([
            'fatura' => $this->acesso->faturaDto($fatura->fresh(['itens']) ?? $fatura),
            'licenca' => $this->acesso->snapshot($request->user()),
        ]);
    }

    public function simularPagamento(Request $request): JsonResponse
    {
        $fatura = $this->faturaAbertaOuFalhar();
        $this->cobranca->simularPagamento($fatura);

        return response()->json([
            'fatura' => $this->acesso->faturaDto($fatura->fresh(['itens']) ?? $fatura),
            'licenca' => $this->acesso->snapshot($request->user()),
            'ok' => true,
        ]);
    }

    public function boletoPdf(Request $request): \Symfony\Component\HttpFoundation\Response
    {
        $fatura = $this->faturaAbertaOuFalhar();
        $pdf = $this->cobranca->baixarPdfBoleto($fatura);
        $nome = preg_replace('/[^A-Za-z0-9_-]/', '', $fatura->codigo) ?: 'licenca';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$nome.'-boleto.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function faturaAbertaOuFalhar(): LicencaFatura
    {
        $fatura = LicencaFatura::query()
            ->with('itens')
            ->where('status', LicencaFatura::STATUS_ABERTA)
            ->orderBy('vencimento')
            ->first();

        if (! $fatura) {
            throw ValidationException::withMessages([
                'fatura' => 'Não há cobrança de licença em aberto.',
            ]);
        }

        return $fatura;
    }
}

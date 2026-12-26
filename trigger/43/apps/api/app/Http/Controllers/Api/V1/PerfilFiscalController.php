<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\OperacaoFiscal;
use App\Services\Fiscal\AptidaoFiscalGoLiveService;
use App\Services\Fiscal\FichaFiscalService;
use App\Services\Fiscal\PerfilFiscalService;
use App\Support\PadraoDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Perfil fiscal de operação (EMP) — ADR_PERFIL_FISCAL_OPERACAO Fase 1.
 */
class PerfilFiscalController extends Controller
{
    public function __construct(
        private readonly PerfilFiscalService $service,
        private readonly AptidaoFiscalGoLiveService $aptidaoGoLive,
        private readonly FichaFiscalService $ficha,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        return response()->json(['data' => $this->service->painel($this->empresa())]);
    }

    public function ficha(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        return response()->json(['data' => $this->ficha->paraEmpresa($this->empresa())]);
    }

    public function diagnostico(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        return response()->json(['data' => $this->service->diagnostico($this->empresa())]);
    }

    public function aptidaoGoLive(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        return response()->json([
            'data' => $this->aptidaoGoLive->paraEmpresa($this->empresa()),
        ]);
    }

    public function seedCanonicos(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        return response()->json(['data' => $this->service->seedCanonicos($this->empresa())]);
    }

    public function upsertRegimeNormal(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $data = $request->validate([
            'finalidade' => ['required', 'string', 'in:'.implode(',', OperacaoFiscal::FINALIDADES)],
            'cst_icms' => ['required', 'string', 'max:3'],
            'p_icms' => ['nullable', 'numeric'],
            'mod_bc' => ['nullable', 'integer', 'min:0', 'max:3'],
            'cst_pis' => ['nullable', 'string', 'max:2'],
            'p_pis' => ['nullable', 'numeric'],
            'cst_cofins' => ['nullable', 'string', 'max:2'],
            'p_cofins' => ['nullable', 'numeric'],
            'cst_ipi' => ['nullable', 'string', 'max:2'],
            'c_enq' => ['nullable', 'string', 'max:3'],
            'p_ipi' => ['nullable', 'numeric'],
            'base_legal_icms' => ['nullable', 'string', 'max:500'],
            'cfop_interno' => ['nullable', 'string', 'max:4'],
            'cfop_interestadual' => ['nullable', 'string', 'max:4'],
            'nat_op' => ['nullable', 'string', 'max:60'],
            'ncm' => ['nullable', 'string', 'max:8'],
            'vigencia_inicio' => ['nullable', 'date'],
            'ativo' => ['sometimes', 'boolean'],
        ]);

        foreach (['p_icms', 'p_pis', 'p_cofins', 'p_ipi'] as $campo) {
            if (array_key_exists($campo, $data) && $data[$campo] !== null) {
                $data[$campo] = PadraoDecimal::roundHalfUp((string) $data[$campo], PadraoDecimal::SCALE_PERCENT);
            }
        }

        return response()->json(['data' => $this->service->upsertRegimeNormal($this->empresa(), $data)]);
    }

    public function upsertRemessaSimples(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);
        $data = $request->validate([
            'csosn' => ['required', 'string', 'max:4'],
        ]);

        return response()->json(['data' => $this->service->upsertRemessaSimples($this->empresa(), $data)]);
    }

    private function authorizeRead(Request $request): void
    {
        if (! $request->user()->can('empresas.gerir') && ! $request->user()->can('faturamento.ler')) {
            abort(403);
        }
    }

    private function authorizeWrite(Request $request): void
    {
        if (! $request->user()->can('empresas.gerir')) {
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
}

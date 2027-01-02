<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Fiscal\FichaFiscalService;
use App\Services\Fiscal\SetupFiscalHistoricoService;
use App\Services\Fiscal\SetupFiscalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SetupFiscalController extends Controller
{
    public function __construct(
        private readonly SetupFiscalService $setups,
        private readonly FichaFiscalService $ficha,
        private readonly SetupFiscalHistoricoService $historico,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function show(): JsonResponse
    {
        $empresa = Empresa::query()->first();

        return response()->json($this->setups->payloadTela($empresa));
    }

    public function ficha(): JsonResponse
    {
        $empresa = Empresa::query()->first();

        return response()->json($this->ficha->snapshot($empresa));
    }

    public function historico(): JsonResponse
    {
        return response()->json($this->historico->listar());
    }

    public function upsert(Request $request): JsonResponse
    {
        $empresa = $this->empresaOuFalha();
        $data = $request->validate([
            'nat_op' => ['nullable', 'string', 'max:60'],
            'cfop_interna' => ['nullable', 'string', 'max:4'],
            'cfop_interestadual' => ['nullable', 'string', 'max:4'],
            'csosn' => ['nullable', 'string', 'max:3'],
            'cst_icms' => ['nullable', 'string', 'max:2'],
            'icms_modo' => ['nullable', 'string', 'in:csosn,tributado,beneficio'],
            'aliquota_icms_interna' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'aliquota_icms_interestadual' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'base_legal_icms' => ['nullable', 'string', 'max:255'],
            'cst_pis' => ['nullable', 'string', 'max:2'],
            'cst_cofins' => ['nullable', 'string', 'max:2'],
            'pis_cofins_modo' => ['nullable', 'string', 'in:simples,cumulativo,nao_cumulativo'],
            'aliquota_pis' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'aliquota_cofins' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'ipi_modo' => ['nullable', 'string', 'in:nao_tributado,tributado'],
            'cst_ipi' => ['nullable', 'string', 'max:2'],
            'c_enq' => ['nullable', 'string', 'max:3'],
            'aliquota_ipi' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'cst_cbs' => ['nullable', 'string', 'max:3'],
            'cclass_trib' => ['nullable', 'string', 'max:6'],
            'aliquota_cbs' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'c_ativ_sn' => ['nullable', 'string', 'max:2'],
            'aliquota_ibs_sn' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'aliquota_cbs_sn' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);

        $antes = $this->setups->rascunho()?->toArray();
        $rascunho = $this->setups->salvarRascunho($data, $empresa);
        $this->auditoria->registrar(
            'setup_fiscal.rascunho',
            $request->user(),
            'setup_fiscal',
            $rascunho->id,
            $antes,
            SetupFiscalHistoricoService::recorteAuditoria($rascunho),
            request: $request,
        );

        return response()->json($this->setups->payloadTela($empresa->fresh()));
    }

    public function ativar(Request $request): JsonResponse
    {
        $empresa = $this->empresaOuFalha();
        $antes = $this->setups->vigente()?->toArray();
        $ativo = $this->setups->ativar($empresa);
        $this->auditoria->registrar(
            'setup_fiscal.ativar',
            $request->user(),
            'setup_fiscal',
            $ativo->id,
            $antes,
            SetupFiscalHistoricoService::recorteAuditoria($ativo),
            request: $request,
        );

        return response()->json($this->setups->payloadTela($empresa->fresh()));
    }

    private function empresaOuFalha(): Empresa
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Cadastre a empresa antes do setup fiscal.']);
        }

        return $empresa;
    }
}

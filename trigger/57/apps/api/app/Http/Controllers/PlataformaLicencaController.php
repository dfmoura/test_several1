<?php

namespace App\Http\Controllers;

use App\Models\LicencaFatura;
use App\Models\LicencaVerba;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Licenca\LicencaAcessoService;
use App\Services\Licenca\LicencaCatalogoService;
use App\Services\Licenca\LicencaCobrancaService;
use App\Services\Licenca\LicencaInterIntegracaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Console do dono — catálogo, verbas, faturas, Inter TRIGGER (ADR-021).
 */
class PlataformaLicencaController extends Controller
{
    public function __construct(
        private readonly LicencaCatalogoService $catalogo,
        private readonly LicencaAcessoService $acesso,
        private readonly LicencaCobrancaService $cobranca,
        private readonly LicencaInterIntegracaoService $inter,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function resumo(Request $request): JsonResponse
    {
        return response()->json([
            'catalogo' => $this->acesso->catalogoDto(),
            'licenca' => $this->acesso->snapshot($request->user()),
            'estado' => [
                'primeiro_login_em' => $this->acesso->estado()->primeiro_login_em?->toIso8601String(),
                'ciclo_inicio' => $this->acesso->estado()->ciclo_inicio?->toDateString(),
                'ciclo_fim' => $this->acesso->estado()->ciclo_fim?->toDateString(),
            ],
            'inter' => $this->inter->status(),
            'verbas_pendentes' => LicencaVerba::query()
                ->where('pendente', true)
                ->orderBy('id')
                ->get(['id', 'descricao', 'valor', 'created_at']),
            'faturas' => LicencaFatura::query()
                ->with('itens')
                ->orderByDesc('id')
                ->limit(24)
                ->get()
                ->map(fn (LicencaFatura $f) => $this->acesso->faturaDto($f))
                ->values(),
        ]);
    }

    public function atualizarCatalogo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'valor_mensalidade' => ['sometimes', 'numeric', 'min:0'],
            'valor_implantacao' => ['sometimes', 'numeric', 'min:0'],
            'descricao_mensalidade' => ['sometimes', 'string', 'max:255'],
            'descricao_implantacao' => ['sometimes', 'string', 'max:255'],
        ]);

        $antes = $this->acesso->catalogoDto();
        $row = $this->catalogo->atualizar($data, $request->user());
        $depois = $this->acesso->catalogoDto();

        $this->auditoria->registrar(
            'plataforma.billing_catalogo',
            $request->user(),
            alvoTipo: 'licenca_catalogo',
            alvoId: $row->id,
            before: $antes,
            after: $depois,
            request: $request,
        );

        return response()->json(['catalogo' => $depois]);
    }

    public function adicionarVerba(Request $request): JsonResponse
    {
        $data = $request->validate([
            'descricao' => ['required', 'string', 'max:255'],
            'valor' => ['required', 'numeric', 'min:0.01'],
        ]);

        $verba = $this->cobranca->adicionarVerba($data, $request->user());

        $this->auditoria->registrar(
            'plataforma.billing_verba',
            $request->user(),
            alvoTipo: 'licenca_verba',
            alvoId: $verba->id,
            after: ['descricao' => $verba->descricao, 'valor' => (string) $verba->valor],
            request: $request,
        );

        return response()->json(['verba' => $verba], 201);
    }

    public function emitirFatura(Request $request): JsonResponse
    {
        $data = $request->validate([
            'incluir_verbas' => ['sometimes', 'boolean'],
        ]);

        $fatura = $this->cobranca->emitirFatura(
            incluirVerbasPendentes: (bool) ($data['incluir_verbas'] ?? true),
            actor: $request->user(),
        );

        return response()->json([
            'fatura' => $this->acesso->faturaDto($fatura),
            'licenca' => $this->acesso->snapshot($request->user()),
        ], 201);
    }

    public function interStatus(): JsonResponse
    {
        return response()->json(['inter' => $this->inter->status()]);
    }

    public function salvarInter(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conta_corrente' => ['nullable', 'string', 'max:32'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:255'],
            'cert_pem' => ['nullable', 'string'],
            'key_pem' => ['nullable', 'string'],
            'ambiente' => ['nullable', 'string', 'max:16'],
            'webhook_secret' => ['nullable', 'string', 'max:255'],
            'ativo' => ['sometimes', 'boolean'],
        ]);

        $this->inter->salvar($data);

        $this->auditoria->registrar(
            'plataforma.integracao_inter',
            $request->user(),
            alvoTipo: 'licenca_integracao_inter',
            meta: ['ambiente' => $data['ambiente'] ?? null, 'ativo' => $data['ativo'] ?? null],
            request: $request,
        );

        return response()->json(['inter' => $this->inter->status()]);
    }
}

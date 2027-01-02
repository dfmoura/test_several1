<?php

namespace App\Http\Controllers;

use App\Models\LicencaFatura;
use App\Models\LicencaVerba;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Cobranca\HttpLicencaInterCobrancaClient;
use App\Services\Licenca\LicencaAcessoService;
use App\Services\Licenca\LicencaCatalogoService;
use App\Services\Licenca\LicencaCobrancaService;
use App\Services\Licenca\LicencaInterIntegracaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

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
        $previa = $this->cobranca->previaProximaFatura(incluirVerbasPendentes: true);

        return response()->json([
            'catalogo' => $this->acesso->catalogoDto(),
            'licenca' => $this->acesso->snapshot($request->user()),
            'estado' => [
                'primeiro_login_em' => $this->acesso->estado()->primeiro_login_em?->toIso8601String(),
                'ciclo_inicio' => $this->acesso->estado()->ciclo_inicio?->toDateString(),
                'ciclo_fim' => $this->acesso->estado()->ciclo_fim?->toDateString(),
            ],
            'inter' => $this->inter->status(),
            'cobranca_driver' => $this->cobranca->driverEfetivo(),
            'beneficiario' => $previa['beneficiario'],
            'previa' => $previa,
            'cutoff' => $previa['cutoff'],
            'categorias_verba' => collect(LicencaCobrancaService::categoriasVerba())
                ->map(fn (string $c) => [
                    'id' => $c,
                    'label' => LicencaCobrancaService::metaCategoriaVerba($c)['label'],
                ])
                ->values(),
            'verbas_pendentes' => LicencaVerba::query()
                ->where('pendente', true)
                ->orderBy('id')
                ->get(['id', 'descricao', 'valor', 'created_at'])
                ->map(function (LicencaVerba $v) {
                    $parsed = $this->parseCategoriaDescricao((string) $v->descricao);

                    return [
                        'id' => $v->id,
                        'descricao' => $v->descricao,
                        'valor' => (string) $v->valor,
                        'created_at' => $v->created_at?->toIso8601String(),
                        'categoria' => $parsed['categoria'],
                        'descricao_livre' => $parsed['livre'],
                    ];
                })
                ->values(),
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
            'categoria' => ['sometimes', 'nullable', 'string', 'in:NUVEM,CUSTOMIZACAO,SUSTENTACAO,IMPLEMENTACAO,OUTROS'],
        ]);

        $verba = $this->cobranca->adicionarVerba($data, $request->user());
        $parsed = $this->parseCategoriaDescricao((string) $verba->descricao);

        $this->auditoria->registrar(
            'plataforma.billing_verba',
            $request->user(),
            alvoTipo: 'licenca_verba',
            alvoId: $verba->id,
            after: [
                'descricao' => $verba->descricao,
                'valor' => (string) $verba->valor,
                'categoria' => $parsed['categoria'],
            ],
            request: $request,
        );

        return response()->json([
            'verba' => [
                'id' => $verba->id,
                'descricao' => $verba->descricao,
                'valor' => (string) $verba->valor,
                'categoria' => $parsed['categoria'],
                'descricao_livre' => $parsed['livre'],
                'created_at' => $verba->created_at?->toIso8601String(),
            ],
            'previa' => $this->cobranca->previaProximaFatura(incluirVerbasPendentes: true),
            'cutoff' => $this->cobranca->cutoffVerbasDto(),
        ], 201);
    }

    public function removerVerba(Request $request, int $id): JsonResponse
    {
        $this->cobranca->removerVerbaPendente($id, $request->user());

        return response()->json([
            'ok' => true,
            'previa' => $this->cobranca->previaProximaFatura(incluirVerbasPendentes: true),
            'cutoff' => $this->cobranca->cutoffVerbasDto(),
        ]);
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
            'cobranca_driver' => $this->cobranca->driverEfetivo(),
        ], 201);
    }

    public function reemitirPix(Request $request, int $id): JsonResponse
    {
        $fatura = LicencaFatura::query()->with('itens')->findOrFail($id);
        $fatura = $this->cobranca->reemitirBolepix($fatura, $request->user());

        return response()->json([
            'fatura' => $this->acesso->faturaDto($fatura),
            'licenca' => $this->acesso->snapshot($request->user()),
            'cobranca_driver' => $this->cobranca->driverEfetivo(),
        ]);
    }

    public function recomporFatura(Request $request, int $id): JsonResponse
    {
        $fatura = LicencaFatura::query()->with('itens')->findOrFail($id);
        $fatura = $this->cobranca->recomporFaturaAberta($fatura, $request->user());

        return response()->json([
            'fatura' => $this->acesso->faturaDto($fatura),
            'licenca' => $this->acesso->snapshot($request->user()),
            'previa' => $this->cobranca->previaProximaFatura(incluirVerbasPendentes: true),
            'cobranca_driver' => $this->cobranca->driverEfetivo(),
        ]);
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

    /**
     * OAuth+mTLS com o cofre dono — não emite fatura (pré-voo produção).
     */
    public function testarInter(Request $request): JsonResponse
    {
        $status = $this->inter->status();
        if (! $status['configurado'] || ! $status['tem_cert']) {
            throw ValidationException::withMessages([
                'inter' => 'Salve clientId, secret, certificado (.crt) e chave (.key) antes de testar.',
            ]);
        }

        $resultado = app(HttpLicencaInterCobrancaClient::class)->testarConexao();

        $this->auditoria->registrar(
            'plataforma.integracao_inter_teste',
            $request->user(),
            alvoTipo: 'licenca_integracao_inter',
            meta: ['ambiente' => $resultado['ambiente'] ?? null, 'ok' => true],
            request: $request,
        );

        return response()->json([
            'ok' => true,
            'inter' => $status,
            'teste' => $resultado,
        ]);
    }

    /**
     * @return array{categoria: string, livre: string}
     */
    private function parseCategoriaDescricao(string $descricao): array
    {
        foreach (LicencaCobrancaService::categoriasVerba() as $cat) {
            $prefix = LicencaCobrancaService::metaCategoriaVerba($cat)['prefix'];
            if ($prefix !== '' && str_starts_with($descricao, $prefix.' · ')) {
                return [
                    'categoria' => $cat,
                    'livre' => trim(substr($descricao, strlen($prefix) + 3)),
                ];
            }
        }

        return ['categoria' => 'OUTROS', 'livre' => $descricao];
    }
}

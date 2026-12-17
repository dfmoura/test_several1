<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DfeDocumento;
use App\Models\Empresa;
use App\Models\OrdemCompra;
use App\Services\Compras\DfeAmarrarService;
use App\Services\Compras\DfeCaixaService;
use App\Services\Compras\DfeFornecedorCadastroService;
use App\Services\Compras\DfeImportXmlLocalService;
use App\Services\Compras\DfeMontarOcService;
use App\Services\Compras\DfeSyncService;
use App\Services\Compras\DfeTransportadorCadastroService;
use App\Services\Compras\DfeXmlCompletoService;
use App\Support\ListPeriodo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Caixa DF-e — leitura (BL-090) · sync (BL-091) · amarrar (BL-092) · XML completo (BL-093)
 * · depósito manual de XML · montar OC rascunho a partir da NF (sem auto-receber).
 */
class DfeCaixaController extends Controller
{
    public function __construct(
        private readonly DfeCaixaService $service,
        private readonly DfeSyncService $sync,
        private readonly DfeAmarrarService $amarrar,
        private readonly DfeXmlCompletoService $xmlCompleto,
        private readonly DfeFornecedorCadastroService $fornecedorCadastro,
        private readonly DfeTransportadorCadastroService $transportadorCadastro,
        private readonly DfeImportXmlLocalService $xmlDeposito,
        private readonly DfeMontarOcService $montarOc,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'situacao' => ['nullable', 'string', Rule::in(DfeDocumento::SITUACOES)],
            'ano' => ['nullable', 'integer', 'min:2006', 'max:2100'],
            ...ListPeriodo::rules(),
        ]);

        $de = $validated['de'] ?? null;
        $ate = $validated['ate'] ?? null;
        $ano = ListPeriodo::filled($de, $ate)
            ? null
            : (isset($validated['ano']) ? (int) $validated['ano'] : (int) now()->year);
        $empresa = $this->empresa();

        return response()->json([
            'data' => $this->service->list(
                $empresa,
                $validated['q'] ?? null,
                $validated['situacao'] ?? null,
                $ano,
                $de,
                $ate,
            ),
            'meta' => [
                'situacoes' => DfeDocumento::SITUACOES,
                'ano' => $ano,
                'de' => ListPeriodo::value($de),
                'ate' => ListPeriodo::value($ate),
                'sync' => $this->sync->syncEstadoEnriquecido($empresa),
            ],
        ]);
    }

    public function show(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresaDoc($dfeDocumento);

        return response()->json(['data' => $this->service->show($dfeDocumento)]);
    }

    /**
     * Download do XML oficial já no cofre (GET binário — sem nova ida ao AN).
     */
    public function downloadXml(Request $request, DfeDocumento $dfeDocumento): StreamedResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresaDoc($dfeDocumento);

        return $this->service->downloadXml($this->empresa(), $dfeDocumento);
    }

    public function syncEstado(Request $request): JsonResponse
    {
        $this->authorizeRead($request);

        return response()->json(['data' => $this->sync->syncEstadoEnriquecido($this->empresa())]);
    }

    public function enfileirarSync(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        return response()->json([
            'data' => $this->sync->enfileirar($this->empresa()),
        ]);
    }

    /**
     * Deposita XML(s) na caixa (inbox). Não amarra OC e não chama receber().
     */
    public function depositarXml(Request $request): JsonResponse
    {
        $this->authorizeWrite($request);

        $request->validate([
            'file' => ['nullable', 'file', 'max:'.DfeImportXmlLocalService::MAX_FILE_KB],
            'files' => ['nullable', 'array', 'min:1', 'max:'.DfeImportXmlLocalService::MAX_FILES],
            'files.*' => ['file', 'max:'.DfeImportXmlLocalService::MAX_FILE_KB],
        ]);

        $files = $this->collectUploadedXmlFiles($request);
        if ($files === []) {
            throw ValidationException::withMessages([
                'files' => ['Envie ao menos um arquivo XML da NF-e.'],
            ]);
        }

        try {
            $out = $this->xmlDeposito->depositarUploads($this->empresa(), $files);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'files' => [$e->getMessage()],
            ]);
        }

        if ($out['criados'] + $out['atualizados'] === 0) {
            $motivos = array_map(
                static fn (array $e): string => $e['arquivo'].': '.$e['motivo'],
                $out['erros'],
            );
            throw ValidationException::withMessages([
                'files' => $motivos !== []
                    ? $motivos
                    : ['Nenhum XML pôde ser depositado na caixa.'],
            ]);
        }

        $documentos = array_map(
            fn ($doc) => $this->service->toOut($doc),
            $out['documentos'],
        );

        return response()->json([
            'data' => [
                'criados' => $out['criados'],
                'atualizados' => $out['atualizados'],
                'erros' => $out['erros'],
                'documentos' => $documentos,
                'sync' => $this->sync->syncEstadoEnriquecido($this->empresa()),
            ],
        ], 201);
    }

    public function amarrar(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        $data = $request->validate([
            'ordem_compra_id' => ['required', 'integer', 'min:1'],
        ]);

        $oc = OrdemCompra::query()->findOrFail((int) $data['ordem_compra_id']);

        return response()->json([
            'data' => $this->amarrar->amarrar($this->empresa(), $dfeDocumento, $oc),
        ]);
    }

    /**
     * Preview: OC rascunho sugerida a partir do XML (sem gravar).
     */
    public function montarOcPreview(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        return response()->json([
            'data' => $this->montarOc->preview($this->empresa(), $dfeDocumento),
        ]);
    }

    /**
     * Commit: cria OC (origem XML) → formaliza ABERTA → amarra esta NF. Não recebe estoque.
     */
    public function montarOcCommit(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        $overrides = $request->validate([
            'mod_frete' => ['nullable', 'string', Rule::in(OrdemCompra::MOD_FRETES)],
            'transportador_id' => ['nullable', 'integer', 'min:1'],
            'previsao_entrega' => ['nullable', 'date'],
            'observacao' => ['nullable', 'string', 'max:2000'],
        ]);

        return response()->json([
            'data' => $this->montarOc->commit($this->empresa(), $dfeDocumento, $overrides),
        ], 201);
    }

    public function previewNaOc(Request $request, OrdemCompra $ordemCompra): JsonResponse
    {
        $this->authorizeEstoqueWrite($request);
        $this->assertEmpresaOc($ordemCompra);

        $data = $request->validate([
            'dfe_documento_id' => ['required', 'integer', 'min:1'],
        ]);

        $doc = DfeDocumento::query()->findOrFail((int) $data['dfe_documento_id']);
        $out = $this->amarrar->previewNaOc($this->empresa(), $ordemCompra, $doc);

        return response()->json(['data' => $out]);
    }

    public function buscarXml(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        return response()->json([
            'data' => $this->xmlCompleto->enfileirarBusca($this->empresa(), $dfeDocumento),
        ]);
    }

    public function desamarrar(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        return response()->json([
            'data' => $this->amarrar->desamarrar($this->empresa(), $dfeDocumento),
        ]);
    }

    public function semInteresse(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        return response()->json([
            'data' => $this->amarrar->marcarSemInteresse($this->empresa(), $dfeDocumento),
        ]);
    }

    /**
     * Simula cadastro do emitente (fornecedor) a partir do XML do cofre.
     */
    public function fornecedorPreview(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeParceiroWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        $row = $this->fornecedorCadastro->preview($this->empresa(), $dfeDocumento);

        return response()->json([
            'data' => [
                'row' => $row,
                'documento' => $this->service->show($dfeDocumento),
            ],
        ]);
    }

    /**
     * Confirma criação / adição de papel fornecedor a partir do XML do cofre.
     */
    public function fornecedorCommit(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeParceiroWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        $commit = $this->fornecedorCadastro->commit($this->empresa(), $dfeDocumento);

        return response()->json([
            'data' => [
                'commit' => $commit,
                'documento' => $this->service->show($dfeDocumento->fresh()),
            ],
        ]);
    }

    /**
     * Simula cadastro do transportador a partir do XML do cofre.
     */
    public function transportadorPreview(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeParceiroWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        $row = $this->transportadorCadastro->preview($this->empresa(), $dfeDocumento);

        return response()->json([
            'data' => [
                'row' => $row,
                'documento' => $this->service->show($dfeDocumento),
            ],
        ]);
    }

    /**
     * Confirma criação / adição de papel transportadora a partir do XML do cofre.
     */
    public function transportadorCommit(Request $request, DfeDocumento $dfeDocumento): JsonResponse
    {
        $this->authorizeParceiroWrite($request);
        $this->assertEmpresaDoc($dfeDocumento);

        $commit = $this->transportadorCadastro->commit($this->empresa(), $dfeDocumento);

        return response()->json([
            'data' => [
                'commit' => $commit,
                'documento' => $this->service->show($dfeDocumento->fresh()),
            ],
        ]);
    }

    private function authorizeRead(Request $request): void
    {
        if (! $request->user()->can('compras.ler')) {
            abort(403, 'Sem permissão para consultar a caixa de NF-e.');
        }
    }

    private function authorizeWrite(Request $request): void
    {
        if (! $request->user()->can('compras.escrever')) {
            abort(403, 'Sem permissão para alterar a caixa de NF-e.');
        }
    }

    private function authorizeParceiroWrite(Request $request): void
    {
        if (! $request->user()->can('parceiro.escrever')) {
            abort(403, 'Sem permissão para cadastrar parceiro a partir da NF-e.');
        }
    }

    private function authorizeEstoqueWrite(Request $request): void
    {
        if (! $request->user()->can('estoque.escrever')) {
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

    private function assertEmpresaDoc(DfeDocumento $doc): void
    {
        if ($doc->empresa_id !== $this->empresa()->id) {
            abort(404);
        }
    }

    private function assertEmpresaOc(OrdemCompra $oc): void
    {
        if ($oc->empresa_id !== $this->empresa()->id) {
            abort(404);
        }
    }

    /**
     * @return list<UploadedFile>
     */
    private function collectUploadedXmlFiles(Request $request): array
    {
        $files = [];
        if ($request->hasFile('file')) {
            $one = $request->file('file');
            if ($one instanceof UploadedFile) {
                $files[] = $one;
            }
        }
        if ($request->hasFile('files')) {
            $batch = $request->file('files');
            if ($batch instanceof UploadedFile) {
                $files[] = $batch;
            } elseif (is_array($batch)) {
                foreach ($batch as $f) {
                    if ($f instanceof UploadedFile) {
                        $files[] = $f;
                    }
                }
            }
        }

        return $files;
    }
}

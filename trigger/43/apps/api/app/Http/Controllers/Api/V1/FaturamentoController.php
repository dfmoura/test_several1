<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\Pedido;
use App\Services\Financeiro\FaturamentoService;
use App\Support\ListPeriodo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FaturamentoController extends Controller
{
    public function __construct(private readonly FaturamentoService $faturamentos) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            ...ListPeriodo::rules(),
        ]);

        return response()->json([
            'data' => $this->faturamentos->list(
                $this->empresa(),
                $validated['q'] ?? null,
                $validated['de'] ?? null,
                $validated['ate'] ?? null,
            ),
        ]);
    }

    public function show(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeShow($request);
        $this->assertEmpresaFat($faturamento);

        return response()->json(['data' => $this->faturamentos->show($faturamento)]);
    }

    public function preview(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresaPed($pedido);

        return response()->json([
            'data' => $this->faturamentos->preview($this->empresa(), $pedido),
        ]);
    }

    public function faturar(Request $request, Pedido $pedido): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaPed($pedido);

        $pedido->loadMissing(['itens', 'orcamento.adiantamentoTitulo', 'parceiro']);

        $data = $request->validate([
            'mod_frete' => ['nullable', 'string', 'size:1'],
            'transportador_id' => ['nullable', 'integer'],
            'nfe_qtde_modo' => ['nullable', 'string', 'in:ROLO,ETIQUETA'],
        ]);

        return response()->json([
            'data' => $this->faturamentos->faturar($this->empresa(), $pedido, $data),
        ], 201);
    }

    public function atualizarTransporte(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaFat($faturamento);

        $data = $request->validate([
            'mod_frete' => ['nullable', 'string', 'size:1'],
            'transportador_id' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'data' => $this->faturamentos->atualizarTransporte($this->empresa(), $faturamento, $data),
        ]);
    }

    public function atualizarNfeQtdeModo(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaFat($faturamento);

        $data = $request->validate([
            'nfe_qtde_modo' => ['required', 'string', 'in:ROLO,ETIQUETA'],
        ]);

        return response()->json([
            'data' => $this->faturamentos->atualizarNfeQtdeModo($this->empresa(), $faturamento, $data),
        ]);
    }

    public function estornar(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaFat($faturamento);

        $data = $request->validate([
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        return response()->json([
            'data' => $this->faturamentos->estornar($this->empresa(), $faturamento, (string) $data['motivo']),
        ]);
    }

    public function emitirNf(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaFat($faturamento);

        return response()->json([
            'data' => $this->faturamentos->emitirDocumentos($this->empresa(), $faturamento),
        ]);
    }

    public function consultarNf(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresaFat($faturamento);

        return response()->json([
            'data' => $this->faturamentos->consultarDocumentos($this->empresa(), $faturamento),
        ]);
    }

    public function cancelarNf(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaFat($faturamento);
        $data = $request->validate([
            'justificativa' => ['required', 'string', 'min:15', 'max:255'],
        ]);

        return response()->json([
            'data' => $this->faturamentos->cancelarNfe(
                $this->empresa(),
                $faturamento,
                (string) $data['justificativa']
            ),
        ]);
    }

    public function cancelarNfse(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaFat($faturamento);
        $data = $request->validate([
            'motivo' => ['required', 'string', 'min:15', 'max:255'],
            'codigo_motivo' => ['required', 'string', 'in:1,2,9'],
        ]);

        return response()->json([
            'data' => $this->faturamentos->cancelarNfse(
                $this->empresa(),
                $faturamento,
                (string) $data['motivo'],
                (string) $data['codigo_motivo']
            ),
        ]);
    }

    public function cartaCorrecao(Request $request, Faturamento $faturamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresaFat($faturamento);
        $data = $request->validate([
            'texto' => ['required', 'string', 'min:15', 'max:1000'],
            'n_seq_evento' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        return response()->json([
            'data' => $this->faturamentos->cartaCorrecaoNfe(
                $this->empresa(),
                $faturamento,
                (string) $data['texto'],
                isset($data['n_seq_evento']) ? (int) $data['n_seq_evento'] : null
            ),
        ]);
    }

    /** XML oficial (nfeProc) — mesma permissão de quem abre a ficha DANFE. */
    public function downloadXml(
        Request $request,
        Faturamento $faturamento,
        DocumentoFiscalSaida $documento
    ): StreamedResponse {
        $this->authorizeShow($request);
        $this->assertEmpresaFat($faturamento);

        return $this->faturamentos->downloadXmlDocumento(
            $this->empresa(),
            $faturamento,
            $documento
        );
    }

    private function authorizeRead(Request $request): void
    {
        if (! $request->user()->can('faturamento.ler') && ! $request->user()->can('financeiro.ler')) {
            abort(403);
        }
    }

    /** Leitura de um FAT para imprimir DANFE/cobrança no kit de saída. */
    private function authorizeShow(Request $request): void
    {
        if (
            $request->user()->can('faturamento.ler')
            || $request->user()->can('financeiro.ler')
            || $request->user()->can('expedicao.ler')
        ) {
            return;
        }

        abort(403);
    }

    private function authorizeWrite(Request $request): void
    {
        if (! $request->user()->can('faturamento.escrever')) {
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

    private function assertEmpresaPed(Pedido $pedido): void
    {
        if ($pedido->empresa_id !== $this->empresa()->id) {
            abort(404);
        }
    }

    private function assertEmpresaFat(Faturamento $faturamento): void
    {
        if ($faturamento->empresa_id !== $this->empresa()->id) {
            abort(404);
        }
    }
}

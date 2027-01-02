<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Orcamento;
use App\Models\PreOrcamento;
use App\Services\WhatsApp\PreOrcamentoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PreOrcamentoController extends Controller
{
    public function __construct(private readonly PreOrcamentoService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);
        $empresa = app('empresa');
        $status = trim((string) $request->query('status', ''));

        $query = PreOrcamento::query()
            ->where('empresa_id', $empresa->id)
            ->with(['parceiro', 'orcamento'])
            ->orderByDesc('id');
        if ($status !== '' && in_array($status, PreOrcamento::STATUSES, true)) {
            $query->where('status', $status);
        }

        $itens = $query->limit(200)->get()->map(fn (PreOrcamento $pre) => $this->service->apresentar($pre));

        return response()->json(['data' => $itens]);
    }

    public function show(Request $request, PreOrcamento $preOrcamento): JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresa($preOrcamento);

        return response()->json(['data' => $this->service->apresentar($preOrcamento)]);
    }

    public function vincular(Request $request, PreOrcamento $preOrcamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($preOrcamento);
        $data = $request->validate([
            'orcamento_id' => ['required', 'integer'],
        ]);
        $orc = Orcamento::query()
            ->where('empresa_id', $preOrcamento->empresa_id)
            ->whereKey($data['orcamento_id'])
            ->firstOrFail();

        return response()->json([
            'data' => $this->service->apresentar($this->service->vincular($preOrcamento, $orc)),
        ]);
    }

    public function assumir(Request $request, PreOrcamento $preOrcamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($preOrcamento);

        return response()->json([
            'data' => $this->service->apresentar($this->service->assumir($preOrcamento, $request->user())),
        ]);
    }

    public function encerrar(Request $request, PreOrcamento $preOrcamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($preOrcamento);

        return response()->json([
            'data' => $this->service->apresentar($this->service->encerrarAtendimento($preOrcamento)),
        ]);
    }

    public function cancelar(Request $request, PreOrcamento $preOrcamento): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($preOrcamento);

        return response()->json([
            'data' => $this->service->apresentar($this->service->cancelar($preOrcamento)),
        ]);
    }

    public function arte(Request $request, PreOrcamento $preOrcamento): StreamedResponse|JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresa($preOrcamento);
        $item = max(0, (int) $request->query('item', 0));
        $modelo = max(0, (int) $request->query('modelo', 0));
        $arte = $this->service->arteDoItem($preOrcamento, $item, $modelo);
        if ($arte === null || ! Storage::disk('local')->exists($arte['path'])) {
            return response()->json(['message' => 'Arte não encontrada.'], 404);
        }

        return Storage::disk('local')->response(
            $arte['path'],
            $arte['nome'] ?: 'arte',
            ['Content-Type' => $arte['mime'] ?: 'application/octet-stream'],
        );
    }

    private function assertEmpresa(PreOrcamento $pre): void
    {
        $empresa = app('empresa');
        if ((int) $pre->empresa_id !== (int) $empresa->id) {
            abort(404);
        }
    }

    private function authorizeRead(Request $request): void
    {
        if (! $request->user()?->can('orcamento.ler')) {
            abort(403);
        }
    }

    private function authorizeWrite(Request $request): void
    {
        if (! $request->user()?->can('orcamento.escrever')) {
            abort(403);
        }
    }
}

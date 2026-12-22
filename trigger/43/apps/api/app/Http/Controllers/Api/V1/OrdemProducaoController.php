<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Empresa;
use App\Models\OrdemProducao;
use App\Services\Producao\OrdemProducaoService;
use App\Support\ListPeriodo;
use App\Support\PadraoDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrdemProducaoController extends Controller
{
    public function __construct(private readonly OrdemProducaoService $service) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeRead($request);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'in:'.implode(',', OrdemProducao::STATUSES)],
            ...ListPeriodo::rules(),
        ]);

        return response()->json([
            'data' => $this->service->list(
                $this->empresa(),
                $validated['q'] ?? null,
                $validated['status'] ?? null,
                $validated['de'] ?? null,
                $validated['ate'] ?? null,
            ),
            'meta' => ['statuses' => OrdemProducao::STATUSES],
        ]);
    }

    public function show(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresa($ordemProducao);

        return response()->json(['data' => $this->service->show($ordemProducao)]);
    }

    public function volumesEscolha(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeLerMaterial($request);
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'material_id' => ['required', 'integer'],
            'produto_id' => ['nullable', 'integer'],
        ]);

        return response()->json([
            'data' => $this->service->volumesParaEscolha(
                $this->empresa(),
                $ordemProducao,
                (int) $data['material_id'],
                isset($data['produto_id']) ? (int) $data['produto_id'] : null,
            ),
        ]);
    }

    public function escolher(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        if (! $request->user()->can('estoque.escrever')) {
            abort(403);
        }
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'material_id' => ['required', 'integer'],
            'produto_id' => ['nullable', 'integer'],
            'grupo_motivo' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json([
            'data' => $this->service->escolherProduto(
                $this->empresa(),
                $ordemProducao,
                (int) $data['material_id'],
                isset($data['produto_id']) ? (int) $data['produto_id'] : null,
                isset($data['grupo_motivo']) ? (string) $data['grupo_motivo'] : null,
            ),
        ]);
    }

    public function requisitar(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'produto_id' => ['nullable', 'integer'],
            'material_id' => ['nullable', 'integer'],
            'qtde' => array_merge(['nullable'], PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)),
            'complementar' => ['sometimes', 'boolean'],
            'volumes' => ['nullable', 'array'],
            'volumes.*.lote_id' => ['required_with:volumes', 'integer'],
            'volumes.*.qtde' => array_merge(['required_with:volumes'], PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)),
            'volumes_motivo' => ['nullable', 'string', 'max:255'],
            'grupo_motivo' => ['nullable', 'string', 'max:255'],
        ]);

        if (empty($data['material_id']) && empty($data['produto_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'material_id' => ['Informe material_id (linha planejada) ou produto_id.'],
            ]);
        }

        return response()->json([
            'data' => $this->service->requisitarMaterial($this->empresa(), $ordemProducao, $data),
        ]);
    }

    public function avaria(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'material_id' => ['required', 'integer'],
            'qtde' => array_merge(['nullable'], PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)),
            'motivo' => ['nullable', 'string', 'max:255'],
            'volumes' => ['nullable', 'array'],
            'volumes.*.lote_id' => ['required_with:volumes', 'integer'],
            'volumes.*.qtde' => array_merge(
                ['required_with:volumes'],
                PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)
            ),
        ]);

        return response()->json([
            'data' => $this->service->registrarAvaria($this->empresa(), $ordemProducao, $data),
        ]);
    }

    public function requisitarPendentes(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($ordemProducao);

        return response()->json([
            'data' => $this->service->requisitarPendentes($this->empresa(), $ordemProducao),
        ]);
    }

    public function entregarInsumos(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'recebido_por' => ['required', 'string', 'min:2', 'max:120'],
        ]);

        return response()->json([
            'data' => $this->service->entregarInsumos($this->empresa(), $ordemProducao, $data),
        ]);
    }

    public function consumoBobina(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $user = $request->user();
        if (! $user->can('producao.escrever') && ! $user->can('estoque.escrever')) {
            abort(403);
        }
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'material_id' => ['required', 'integer'],
            'origem' => ['required', 'string', 'in:previsto,real'],
            'metros' => array_merge(['nullable', 'required_if:origem,real'], PadraoDecimal::rules(PadraoDecimal::SCALE_DIM, true)),
            'motivo' => ['nullable', 'string', 'max:255'],
        ]);

        return response()->json([
            'data' => $this->service->confirmarConsumoBobina($this->empresa(), $ordemProducao, $data),
        ]);
    }

    public function previewRetirada(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeRead($request);
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'material_id' => ['nullable', 'integer'],
            'produto_id' => ['nullable', 'integer'],
            'qtde' => array_merge(['nullable'], PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)),
        ]);

        return response()->json([
            'data' => $this->service->previewRetirada($this->empresa(), $ordemProducao, $data),
        ]);
    }

    public function concluir(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'qtde_boa' => array_merge(
                ['required_without:modelos'],
                PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, false)
            ),
            'qtde_refugo' => array_merge(['nullable'], PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)),
            'aceitar_fora_tolerancia' => ['sometimes', 'boolean'],
            'motivo_fora_tolerancia' => ['nullable', 'string', 'max:255'],
            'observacao' => ['nullable', 'string', 'max:2000'],
            'materiais' => ['nullable', 'array'],
            'materiais.*.material_id' => ['nullable', 'integer'],
            'materiais.*.produto_id' => ['nullable', 'integer'],
            'materiais.*.qtde_retorno' => array_merge(['nullable'], PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)),
            'materiais.*.qtde_perda' => array_merge(['nullable'], PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)),
            'modelos' => ['nullable', 'array', 'min:1'],
            'modelos.*.ordem' => ['nullable', 'integer', 'min:1'],
            'modelos.*.nome' => ['required_with:modelos', 'string', 'max:120'],
            'modelos.*.qtde_planejada' => array_merge(
                ['nullable'],
                PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)
            ),
            'modelos.*.qtde_boa' => array_merge(
                ['required_with:modelos'],
                PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)
            ),
            'modelos.*.qtde_refugo' => array_merge(
                ['nullable'],
                PadraoDecimal::rules(PadraoDecimal::SCALE_QTY, true)
            ),
        ]);

        return response()->json([
            'data' => $this->service->concluir($this->empresa(), $ordemProducao, $data),
        ]);
    }

    public function devolverAoPedido(Request $request, OrdemProducao $ordemProducao): JsonResponse
    {
        $this->authorizeWrite($request);
        $this->assertEmpresa($ordemProducao);

        $data = $request->validate([
            'motivo' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        return response()->json([
            'data' => $this->service->devolverAoPedido(
                $this->empresa(),
                $ordemProducao,
                (string) $data['motivo'],
            ),
        ]);
    }

    private function authorizeRead(Request $request): void
    {
        if (! $request->user()->can('producao.ler')) {
            abort(403);
        }
    }

    private function authorizeLerMaterial(Request $request): void
    {
        $user = $request->user();
        if (! $user->can('producao.ler') && ! $user->can('estoque.ler')) {
            abort(403);
        }
    }

    private function authorizeWrite(Request $request): void
    {
        if (! $request->user()->can('producao.escrever')) {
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

    private function assertEmpresa(OrdemProducao $op): void
    {
        if ($op->empresa_id !== $this->empresa()->id) {
            abort(404);
        }
    }
}

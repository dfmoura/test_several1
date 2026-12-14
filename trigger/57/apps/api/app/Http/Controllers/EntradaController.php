<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Entrada\EntradaConfirmacaoService;
use App\Services\Entrada\EntradaDanfeService;
use App\Services\Entrada\EntradaPreparacaoService;
use App\Services\Entrada\EntradaXmlCompletoService;
use App\Services\Entrada\EntradaXmlService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EntradaController extends Controller
{
    public function __construct(
        private readonly EntradaXmlService $entradas,
        private readonly EntradaDanfeService $danfeEntrada,
        private readonly EntradaConfirmacaoService $confirmacao,
        private readonly EntradaPreparacaoService $preparacao,
        private readonly EntradaXmlCompletoService $xmlCompleto,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $pg = \App\Support\Paginacao::fromRequest($request, 50);
        $out = $this->entradas->listar($pg['page'], $pg['per_page']);

        return response()->json([
            'documentos' => $out['items']->map(fn ($d) => $this->resumo($d))->values(),
            'meta' => $out['meta'],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $doc = $this->entradas->detalhe($id);

        return response()->json([
            'documento' => $this->detalhe($doc),
            'conferencia' => $this->preparacao->conferencia($doc),
        ]);
    }

    public function upload(Request $request): JsonResponse
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages([
                'empresa' => 'Cadastre a empresa antes de carregar XML.',
            ]);
        }

        $request->validate([
            'arquivo' => ['required', 'file', 'max:5120'],
        ]);

        $result = $this->entradas->uploadNfe(
            $request->file('arquivo'),
            $request->user(),
            $empresa,
        );

        return response()->json([
            'documento' => $this->detalhe($result['documento']),
            'preview' => $result['preview'],
            'warnings' => $result['warnings'],
            'estoque' => [
                'lancado' => false,
                'mensagem' => 'Preview apenas — confirme para gerar fornecedor/produto/estoque.',
            ],
        ], 201);
    }

    public function xml(int $id): StreamedResponse
    {
        $doc = $this->entradas->detalhe($id);
        if (! $doc->xml_path || ! Storage::disk('local')->exists($doc->xml_path)) {
            throw ValidationException::withMessages(['xml' => 'XML não encontrado no disco.']);
        }

        return response()->streamDownload(function () use ($doc) {
            echo Storage::disk('local')->get($doc->xml_path);
        }, ($doc->codigo ?: 'nfe').'.xml', [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    public function danfe(int $id): JsonResponse
    {
        $doc = $this->entradas->detalhe($id);

        return response()->json([
            'documento' => [
                'id' => $doc->id,
                'codigo' => $doc->codigo,
                'tem_xml' => (bool) $doc->xml_path,
            ],
            'danfe' => $this->danfeEntrada->paraDocumento($doc),
        ]);
    }

    /**
     * Completa resumo AN (resNFe) com XML completo: consChNFe + ciência 210210 se necessário.
     */
    public function buscarXml(Request $request, int $id): JsonResponse
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Empresa não cadastrada.']);
        }
        $doc = $this->entradas->detalhe($id);
        $ingest = $this->xmlCompleto->completar($doc, $empresa, $request->user());

        return response()->json([
            'documento' => $this->detalhe($ingest['documento']),
            'mensagem' => $ingest['mensagem'],
        ]);
    }

    public function confirmar(Request $request, int $id): JsonResponse
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Empresa não cadastrada.']);
        }

        $data = $request->validate([
            'sobrescrever_emitente' => ['sometimes', 'boolean'],
            'itens' => ['sometimes', 'array'],
            'itens.*.n_item' => ['required_with:itens', 'integer'],
            'itens.*.estoqueavel' => ['sometimes', 'boolean'],
            'itens.*.produto_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'itens.*.modelo_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'itens.*.modelo_novo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'itens.*.qcom_significa' => ['sometimes', 'nullable', 'string', 'in:ETIQUETAS,ROLOS'],
            'itens.*.composicao' => ['sometimes', 'nullable', 'array'],
            'itens.*.composicao.*.rolos' => ['required_with:itens.*.composicao', 'integer', 'min:1'],
            'itens.*.composicao.*.etiquetas_por_rolo' => ['required_with:itens.*.composicao', 'numeric', 'gt:0'],
            'itens.*.volumes' => ['sometimes', 'nullable', 'array'],
            'itens.*.volumes.*.qtde' => ['required_with:itens.*.volumes', 'numeric', 'gt:0'],
        ]);

        $doc = $this->entradas->detalhe($id);
        $beforeStatus = $doc->status;
        $result = $this->confirmacao->confirmar($doc, $request->user(), $empresa, $data);

        $this->auditoria->registrar(
            'entrada.confirmar',
            $request->user(),
            'documento_entrada',
            $result['documento']->id,
            before: ['status' => $beforeStatus],
            after: ['status' => $result['documento']->status, 'chave' => $result['documento']->chave],
            meta: ['movimentos' => count($result['movimentos'])],
            request: $request,
        );

        return response()->json([
            'documento' => $this->detalhe($result['documento']),
            'fornecedor' => [
                'id' => $result['fornecedor']->id,
                'codigo' => $result['fornecedor']->codigo,
                'documento' => $result['fornecedor']->documento,
                'nome' => $result['fornecedor']->nome,
                'papel' => $result['fornecedor']->papel,
            ],
            'itens' => $result['itens'],
            'movimentos' => $result['movimentos'],
        ]);
    }

    /** Soft discard — padrão 43 "sem interesse". */
    public function ignorar(Request $request, int $id): JsonResponse
    {
        $doc = $this->entradas->detalhe($id);
        $before = $doc->status;
        $doc = $this->preparacao->ignorar($doc, $request->user());

        $this->auditoria->registrar(
            'entrada.ignorar',
            $request->user(),
            'documento_entrada',
            $doc->id,
            before: ['status' => $before],
            after: ['status' => $doc->status, 'chave' => $doc->chave],
            request: $request,
        );

        return response()->json([
            'documento' => $this->detalhe($doc),
            'mensagem' => 'NF marcada sem interesse — não entra no estoque.',
        ]);
    }

    public function reabrir(Request $request, int $id): JsonResponse
    {
        $doc = $this->entradas->detalhe($id);
        $before = $doc->status;
        $doc = $this->preparacao->reabrir($doc, $request->user());

        $this->auditoria->registrar(
            'entrada.reabrir',
            $request->user(),
            'documento_entrada',
            $doc->id,
            before: ['status' => $before],
            after: ['status' => $doc->status, 'chave' => $doc->chave],
            request: $request,
        );

        return response()->json([
            'documento' => $this->detalhe($doc),
            'conferencia' => $this->preparacao->conferencia($doc),
            'mensagem' => 'NF de volta na caixa para conferência.',
        ]);
    }

    /** Cadastra fornecedor do emitente sem estoque. */
    public function garantirFornecedor(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'sobrescrever_emitente' => ['sometimes', 'boolean'],
        ]);
        $doc = $this->entradas->detalhe($id);
        $result = $this->preparacao->garantirFornecedor(
            $doc,
            (bool) ($data['sobrescrever_emitente'] ?? false),
        );

        $this->auditoria->registrar(
            'entrada.garantir_fornecedor',
            $request->user(),
            'documento_entrada',
            $result['documento']->id,
            after: [
                'parceiro_id' => $result['fornecedor']->id,
                'codigo' => $result['fornecedor']->codigo,
            ],
            request: $request,
        );

        return response()->json([
            'documento' => $this->detalhe($result['documento']),
            'fornecedor' => [
                'id' => $result['fornecedor']->id,
                'codigo' => $result['fornecedor']->codigo,
                'documento' => $result['fornecedor']->documento,
                'nome' => $result['fornecedor']->nome,
            ],
            'conferencia' => $this->preparacao->conferencia($result['documento']),
            'mensagem' => 'Fornecedor garantido — ainda sem estoque.',
        ]);
    }

    /** Cria/vincula produtos + de-para sem lançar estoque. */
    public function prepararItens(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'sobrescrever_emitente' => ['sometimes', 'boolean'],
            'itens' => ['sometimes', 'array'],
            'itens.*.n_item' => ['required_with:itens', 'integer'],
            'itens.*.estoqueavel' => ['sometimes', 'boolean'],
            'itens.*.produto_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'itens.*.modelo_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'itens.*.modelo_novo' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $doc = $this->entradas->detalhe($id);
        $result = $this->preparacao->prepararItens(
            $doc,
            $data['itens'] ?? [],
            (bool) ($data['sobrescrever_emitente'] ?? false),
        );

        $this->auditoria->registrar(
            'entrada.preparar_itens',
            $request->user(),
            'documento_entrada',
            $result['documento']->id,
            after: ['itens' => count($result['itens']), 'estoque' => false],
            request: $request,
        );

        return response()->json([
            'documento' => $this->detalhe($result['documento']),
            'fornecedor' => [
                'id' => $result['fornecedor']->id,
                'codigo' => $result['fornecedor']->codigo,
                'documento' => $result['fornecedor']->documento,
                'nome' => $result['fornecedor']->nome,
            ],
            'itens' => $result['itens'],
            'conferencia' => $this->preparacao->conferencia($result['documento']),
            'mensagem' => 'Produtos/de-para prontos — confirme para gerar estoque.',
        ]);
    }

    /**
     * @param  \App\Models\DocumentoEntrada  $d
     * @return array<string, mixed>
     */
    private function resumo($d): array
    {
        $preview = is_array($d->preview) ? $d->preview : [];
        $itens = is_array($preview['itens'] ?? null) ? $preview['itens'] : [];
        $resumo = ! empty($preview['resumo']) || $itens === [];

        return [
            'id' => $d->id,
            'codigo' => $d->codigo,
            'tipo' => $d->tipo,
            'chave' => $d->chave,
            'status' => $d->status,
            'origem' => $d->origem,
            'nsu' => $d->nsu,
            'numero' => $d->numero,
            'serie' => $d->serie,
            'emitido_em' => $d->emitido_em ? \Illuminate\Support\Carbon::parse($d->emitido_em)->toIso8601String() : null,
            'emitente_cnpj' => $d->emitente_cnpj,
            'emitente_nome' => $d->emitente_nome,
            'valor_total' => $d->valor_total,
            'warnings' => $d->warnings,
            'parceiro_id' => $d->parceiro_id,
            'confirmado_em' => $d->confirmado_em ? \Illuminate\Support\Carbon::parse($d->confirmado_em)->toIso8601String() : null,
            'created_at' => $d->created_at ? \Illuminate\Support\Carbon::parse($d->created_at)->toIso8601String() : null,
            'tem_xml' => (bool) $d->xml_path,
            'resumo_an' => $resumo && $d->status === 'NA_CAIXA',
            'itens_qtde' => count($itens),
        ];
    }

    /**
     * @param  \App\Models\DocumentoEntrada  $d
     * @return array<string, mixed>
     */
    private function detalhe($d): array
    {
        return [
            ...$this->resumo($d),
            'destinatario_cnpj' => $d->destinatario_cnpj,
            'preview' => $d->preview,
        ];
    }
}

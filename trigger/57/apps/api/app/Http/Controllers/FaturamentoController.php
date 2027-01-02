<?php

namespace App\Http\Controllers;

use App\Models\Faturamento;
use App\Models\Titulo;
use App\Models\Venda;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Faturamento\FaturamentoSerieService;
use App\Services\Faturamento\FaturamentoService;
use App\Services\Financeiro\TituloBaixaService;
use App\Services\Fiscal\NfeSaidaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FaturamentoController extends Controller
{
    public function __construct(
        private readonly FaturamentoService $faturamentos,
        private readonly FaturamentoSerieService $serie,
        private readonly NfeSaidaService $nfeSaida,
        private readonly TituloBaixaService $baixas,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $pg = \App\Support\Paginacao::fromRequest($request, 50);
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:80'],
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d'],
            'nf' => ['nullable', 'in:PLANEJADO,AUTORIZADO,PROCESSANDO,REJEITADO,ERRO,CANCELADO,STUB'],
            'pagamento' => ['nullable', 'in:ABERTO,BAIXADO,VENCIDO,SEM_EXTRATO'],
            'fat' => ['nullable', 'in:CONFIRMADO,ESTORNADO'],
        ]);
        if (! empty($filtros['de']) && ! empty($filtros['ate']) && $filtros['ate'] < $filtros['de']) {
            throw ValidationException::withMessages([
                'ate' => ['A data final precisa ser igual ou posterior à data inicial.'],
            ]);
        }
        $out = $this->faturamentos->listar($pg['page'], $pg['per_page'], $filtros);

        return response()->json([
            'faturamentos' => $out['items']->map(fn (Faturamento $f) => $this->toOut($f))->values(),
            'meta' => $out['meta'],
            'resumo' => $out['resumo'],
        ]);
    }

    public function serie(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d'],
            'agrupar' => ['nullable', 'in:diario,mensal,quadrimestral,ano'],
            'fat' => ['nullable', 'in:CONFIRMADO,ESTORNADO'],
            'nf' => ['nullable', 'in:PLANEJADO,AUTORIZADO,PROCESSANDO,REJEITADO,ERRO,CANCELADO,STUB'],
            'produto_id' => ['nullable', 'integer', 'min:1'],
            'unidade' => ['nullable', 'string', 'max:10'],
        ]);

        return response()->json($this->serie->serie($filtros));
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->toOut($this->faturamentos->obter($id)));
    }

    public function preview(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'parcelas' => ['nullable', 'integer', 'min:1', 'max:12'],
            'dias_primeira' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $venda = Venda::query()->with(['cliente', 'itens'])->findOrFail($id);

        return response()->json(
            $this->faturamentos->preview(
                $venda,
                (int) ($data['parcelas'] ?? 1),
                (int) ($data['dias_primeira'] ?? 0),
            )
        );
    }

    public function faturar(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'parcelas' => ['nullable', 'integer', 'min:1', 'max:12'],
            'dias_primeira' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $venda = Venda::query()->with(['cliente', 'itens'])->findOrFail($id);
        $fat = $this->faturamentos->faturar(
            $venda,
            $request->user(),
            (int) ($data['parcelas'] ?? 1),
            (int) ($data['dias_primeira'] ?? 0),
        );

        $this->auditoria->registrar(
            'faturamento.faturar',
            $request->user(),
            'faturamento',
            $fat->id,
            after: ['codigo' => $fat->codigo, 'total' => (string) $fat->total],
            request: $request,
        );

        return response()->json($this->toOut($fat), 201);
    }

    public function estornar(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'motivo' => ['nullable', 'string', 'max:255'],
        ]);
        $fat = $this->faturamentos->estornar(
            $this->faturamentos->obter($id),
            $request->user(),
            $data['motivo'] ?? null,
        );

        $this->auditoria->registrar(
            'faturamento.estornar',
            $request->user(),
            'faturamento',
            $fat->id,
            after: ['codigo' => $fat->codigo, 'status' => $fat->status],
            meta: ['motivo' => $data['motivo'] ?? null],
            request: $request,
        );

        return response()->json($this->toOut($fat));
    }

    public function cancelarNf(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'justificativa' => ['required', 'string', 'min:15', 'max:255'],
        ]);
        $fat = $this->faturamentos->obter($id);
        $res = $this->nfeSaida->cancelar($fat, $request->user(), (string) $data['justificativa']);

        $this->auditoria->registrar(
            'fiscal.cancelar_nf',
            $request->user(),
            'documento_fiscal_saida',
            $res['dfs']->id,
            after: [
                'codigo' => $res['dfs']->codigo,
                'status' => $res['dfs']->status,
                'evento' => $res['evento']['status'] ?? null,
                'protocolo' => $res['evento']['protocolo'] ?? null,
            ],
            meta: ['movimentos' => count($res['movimentos'])],
            request: $request,
        );

        return response()->json([
            'faturamento' => $this->toOut($this->faturamentos->obter($id)),
            'dfs' => [
                'id' => $res['dfs']->id,
                'codigo' => $res['dfs']->codigo,
                'status' => $res['dfs']->status,
                'chave_acesso' => $res['dfs']->chave_acesso,
            ],
            'evento' => $res['evento'],
            'movimentos' => $res['movimentos'],
            'avisos' => $res['avisos'],
        ]);
    }

    public function cartaCorrecao(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'texto' => ['required', 'string', 'min:15', 'max:1000'],
            'n_seq_evento' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);
        $fat = $this->faturamentos->obter($id);
        $res = $this->nfeSaida->cartaCorrecao(
            $fat,
            (string) $data['texto'],
            isset($data['n_seq_evento']) ? (int) $data['n_seq_evento'] : null,
        );

        $this->auditoria->registrar(
            'fiscal.carta_correcao',
            $request->user(),
            'documento_fiscal_saida',
            $res['dfs']->id,
            after: [
                'codigo' => $res['dfs']->codigo,
                'evento' => $res['evento']['status'] ?? null,
                'protocolo' => $res['evento']['protocolo'] ?? null,
                'n_seq' => $res['evento']['n_seq_evento'] ?? null,
            ],
            request: $request,
        );

        return response()->json([
            'faturamento' => $this->toOut($this->faturamentos->obter($id)),
            'dfs' => [
                'id' => $res['dfs']->id,
                'codigo' => $res['dfs']->codigo,
                'status' => $res['dfs']->status,
            ],
            'evento' => $res['evento'],
            'avisos' => $res['avisos'],
        ]);
    }

    public function emitirNf(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'modo' => ['nullable', 'string', 'in:auto,stub,lab_oficial,sefaz'],
        ]);
        $modo = $data['modo'] ?? 'auto';
        $fat = $this->faturamentos->obter($id);
        $res = $this->nfeSaida->emitir($fat, $request->user(), $modo);

        $this->auditoria->registrar(
            'fiscal.emitir_nf',
            $request->user(),
            'documento_fiscal_saida',
            $res['dfs']->id,
            after: [
                'codigo' => $res['dfs']->codigo,
                'status' => $res['dfs']->status,
                'modo' => $res['modo'],
                'chave_acesso' => $res['dfs']->chave_acesso,
            ],
            meta: ['movimentos' => count($res['movimentos'])],
            request: $request,
        );

        return response()->json([
            'faturamento' => $this->toOut($this->faturamentos->obter($id)),
            'dfs' => [
                'id' => $res['dfs']->id,
                'codigo' => $res['dfs']->codigo,
                'status' => $res['dfs']->status,
                'ambiente' => $res['dfs']->ambiente,
                'chave_acesso' => $res['dfs']->chave_acesso,
                'numero' => $res['dfs']->numero,
                'serie' => $res['dfs']->serie,
                'autorizado_em' => $res['dfs']->autorizado_em?->toIso8601String(),
            ],
            'movimentos' => $res['movimentos'],
            'idempotente' => $res['idempotente'] ?? false,
            'modo' => $res['modo'],
            'avisos' => $res['avisos'] ?? [],
            'capacidades' => $this->nfeSaida->capacidades(),
        ]);
    }

    public function fiscalStatus(): JsonResponse
    {
        return response()->json($this->nfeSaida->capacidades());
    }

    public function consultarSefaz(Request $request, int $id): JsonResponse
    {
        $fat = $this->faturamentos->obter($id);
        $res = $this->nfeSaida->consultarSituacaoSefaz($fat);

        $this->auditoria->registrar(
            'fiscal.consultar_sefaz',
            $request->user(),
            'documento_fiscal_saida',
            $fat->dfs?->id,
            after: [
                'chave' => $res['chave'],
                'c_stat' => $res['c_stat'],
                'status' => $res['status'],
            ],
            request: $request,
        );

        return response()->json($res);
    }

    public function xml(int $id): StreamedResponse
    {
        $fat = $this->faturamentos->obter($id);
        $dfs = $fat->dfs;
        if (! $dfs) {
            throw ValidationException::withMessages(['dfs' => 'Sem documento fiscal.']);
        }
        $path = $this->nfeSaida->xmlPath($dfs);
        if (! $path || ! Storage::disk('local')->exists($path)) {
            throw ValidationException::withMessages(['xml' => 'XML da NF-e ainda não disponível. Emita a nota primeiro.']);
        }

        $nome = ($dfs->chave_acesso ?: $dfs->codigo).'-nfeProc.xml';

        return response()->streamDownload(function () use ($path) {
            echo Storage::disk('local')->get($path);
        }, $nome, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    public function danfe(int $id): JsonResponse
    {
        $fat = $this->faturamentos->obter($id);
        $dfs = $fat->dfs;
        if (! $dfs) {
            throw ValidationException::withMessages(['dfs' => 'Sem documento fiscal.']);
        }
        $danfe = $this->nfeSaida->danfeParaExibicao($fat);

        return response()->json([
            'faturamento' => [
                'id' => $fat->id,
                'codigo' => $fat->codigo,
            ],
            'dfs' => [
                'id' => $dfs->id,
                'codigo' => $dfs->codigo,
                'status' => $dfs->status,
                'chave_acesso' => $dfs->chave_acesso,
                'numero' => $dfs->numero,
                'serie' => $dfs->serie,
                'tem_xml' => (bool) ($dfs->payload_preview['tem_xml'] ?? false
                    || ! empty($dfs->payload_preview['xml_path'])),
            ],
            'danfe' => $danfe,
        ]);
    }

    public function titulos(Request $request): JsonResponse
    {
        $pg = \App\Support\Paginacao::fromRequest($request, 100, 200);
        $out = $this->faturamentos->listarTitulos($pg['page'], $pg['per_page']);

        return response()->json([
            'titulos' => $out['items']->map(fn (Titulo $t) => $this->tituloOut($t))->values(),
            'meta' => $out['meta'],
        ]);
    }

    public function baixarTitulo(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'observacao' => ['nullable', 'string', 'max:255'],
        ]);
        $titulo = $this->baixas->baixar(
            $this->baixas->obter($id),
            $request->user(),
            $data['observacao'] ?? null,
        );

        $this->auditoria->registrar(
            'titulo.baixar',
            $request->user(),
            'titulo',
            $titulo->id,
            after: ['codigo' => $titulo->codigo, 'status' => $titulo->status, 'valor' => (string) $titulo->valor],
            request: $request,
        );

        return response()->json($this->tituloOut($titulo));
    }

    /**
     * @return array<string, mixed>
     */
    private function tituloOut(Titulo $t): array
    {
        return [
            'id' => $t->id,
            'codigo' => $t->codigo,
            'status' => $t->status,
            'origem' => $t->origem,
            'parcela' => $t->parcela,
            'parcelas_total' => $t->parcelas_total,
            'valor' => (string) $t->valor,
            'vencimento' => $t->vencimento?->toDateString(),
            'baixado_em' => $t->baixado_em?->toIso8601String(),
            'baixa_origem' => $t->baixa_origem,
            'parceiro_id' => $t->parceiro_id,
            'cliente' => $t->cliente ? [
                'id' => $t->cliente->id,
                'nome' => $t->cliente->nome,
                'documento' => $t->cliente->documento,
            ] : null,
            'faturamento' => $t->faturamento ? [
                'id' => $t->faturamento->id,
                'codigo' => $t->faturamento->codigo,
                'status' => $t->faturamento->status,
            ] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function toOut(Faturamento $f): array
    {
        return [
            'id' => $f->id,
            'codigo' => $f->codigo,
            'status' => $f->status,
            'total' => (string) $f->total,
            'parcelas' => $f->parcelas,
            'dias_primeira' => $f->dias_primeira,
            'natureza_gerencial' => $f->natureza_gerencial,
            'venda' => $f->venda ? [
                'id' => $f->venda->id,
                'codigo' => $f->venda->codigo,
                'status' => $f->venda->status,
                'tipo_entrega' => $f->venda->tipo_entrega ?: 'RETIRAR',
                'frete_valor' => number_format((float) ($f->venda->frete_valor ?? 0), 2, '.', ''),
                'frete_origem' => $f->venda->freteOrigem(),
                'frete_servico_nome' => $f->venda->frete_servico_nome,
                'frete_etiqueta_id' => $f->venda->frete_etiqueta_id,
                'frete_etiqueta_status' => $f->venda->frete_etiqueta_status,
                'frete_tracking' => $f->venda->frete_tracking,
                'frete_etiqueta_job' => $f->venda->frete_etiqueta_job,
                'frete_etiqueta_erro' => $f->venda->frete_etiqueta_erro,
                'frete_etiqueta_pronta' => $f->venda->etiquetaFretePronta(),
                'elegivel_etiqueta' => $f->venda->elegivelEtiquetaSuperFrete(),
            ] : null,
            'cliente' => $f->cliente ? [
                'id' => $f->cliente->id,
                'nome' => $f->cliente->nome,
                'documento' => $f->cliente->documento,
            ] : null,
            'titulos' => $f->titulos->map(fn (Titulo $t) => [
                'id' => $t->id,
                'codigo' => $t->codigo,
                'parcela' => $t->parcela,
                'parcelas_total' => $t->parcelas_total,
                'valor' => (string) $t->valor,
                'vencimento' => $t->vencimento?->toDateString(),
                'status' => $t->status,
                'baixado_em' => $t->baixado_em?->toIso8601String(),
                'baixa_origem' => $t->baixa_origem,
                // Só a data do banco: a lista também é vista por quem não acessa o financeiro.
                'extrato_em' => $t->conciliacoes
                    ->map(fn ($c) => $c->movimento?->data?->toDateString())
                    ->filter()
                    ->max(),
            ])->values()->all(),
            'dfs' => $f->dfs ? [
                'id' => $f->dfs->id,
                'codigo' => $f->dfs->codigo,
                'tipo' => $f->dfs->tipo,
                'status' => $f->dfs->status,
                'ambiente' => $f->dfs->ambiente,
                'chave_acesso' => $f->dfs->chave_acesso,
                'numero' => $f->dfs->numero,
                'serie' => $f->dfs->serie,
                'tem_xml' => (bool) (($f->dfs->payload_preview['tem_xml'] ?? false)
                    || ! empty($f->dfs->payload_preview['xml_path'])),
                // AUTORIZADO/CANCELADO: DANFE (marca CANCELADA quando aplicável).
                'tem_danfe' => in_array($f->dfs->status, ['AUTORIZADO', 'CANCELADO'], true),
                'origem' => $f->dfs->payload_preview['origem'] ?? null,
                'protocolo' => $f->dfs->payload_preview['protocolo']
                    ?? ($f->dfs->payload_preview['danfe']['protocolo'] ?? null),
                'autorizado_em' => $f->dfs->autorizado_em?->toIso8601String(),
                'pode_cancelar' => $f->dfs->status === 'AUTORIZADO'
                    && is_string($f->dfs->chave_acesso)
                    && strlen(preg_replace('/\D/', '', $f->dfs->chave_acesso) ?: '') === 44,
                'pode_cce' => $f->dfs->status === 'AUTORIZADO'
                    && ($f->dfs->payload_preview['origem'] ?? null) !== 'LAB'
                    && is_string($f->dfs->chave_acesso)
                    && strlen(preg_replace('/\D/', '', $f->dfs->chave_acesso) ?: '') === 44,
            ] : null,
            'confirmado_em' => $f->confirmado_em?->toIso8601String(),
            'estornado_em' => $f->estornado_em?->toIso8601String(),
            'avisos' => [
                'FAT não espera SEFAZ; estoque só na NF oficial (ADR-009).',
            ],
        ];
    }
}

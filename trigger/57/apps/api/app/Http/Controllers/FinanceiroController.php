<?php

namespace App\Http\Controllers;

use App\Models\DocumentoEntrada;
use App\Models\FinanceiroConta;
use App\Models\FinanceiroMovimento;
use App\Models\FinanceiroNatureza;
use App\Models\NfseTomada;
use App\Models\Titulo;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Financeiro\ConciliacaoService;
use App\Services\Financeiro\FinanceiroService;
use App\Services\Financeiro\NfseAdnService;
use App\Services\Financeiro\NfseDanfseService;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Services\Financeiro\TituloBaixaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FinanceiroController extends Controller
{
    public function __construct(
        private readonly FinanceiroService $fin,
        private readonly TituloBaixaService $baixas,
        private readonly ConciliacaoService $conciliacao,
        private readonly AuditoriaService $auditoria,
        private readonly NfseAdnService $nfseAdn,
        private readonly NfseDanfseService $nfseDanfse,
    ) {}

    public function naturezas(): JsonResponse
    {
        return response()->json(['naturezas' => $this->fin->naturezas()]);
    }

    public function criarNatureza(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nome' => ['required', 'string', 'max:80'],
            'grupo' => ['required', 'string', 'in:RECEITA,DESPESA,TRANSFERENCIA'],
        ]);
        $n = $this->fin->criarNatureza($data['nome'], $data['grupo']);
        $this->auditoria->registrar('financeiro.natureza_criar', $request->user(), 'financeiro_natureza', $n->id, after: $this->fin->naturezaOut($n), request: $request);

        return response()->json(['natureza' => $this->fin->naturezaOut($n)], 201);
    }

    public function atualizarNatureza(Request $request, int $id): JsonResponse
    {
        $natureza = FinanceiroNatureza::query()->where('id', $id)->first();
        if (! $natureza) {
            return response()->json(['message' => 'Natureza não encontrada.'], 404);
        }
        $data = $request->validate([
            'nome' => ['sometimes', 'string', 'max:80'],
            'ativo' => ['sometimes', 'boolean'],
        ]);
        $before = $this->fin->naturezaOut($natureza);
        $n = $this->fin->atualizarNatureza($natureza, $data);
        $this->auditoria->registrar('financeiro.natureza_atualizar', $request->user(), 'financeiro_natureza', $n->id, before: $before, after: $this->fin->naturezaOut($n), request: $request);

        return response()->json(['natureza' => $this->fin->naturezaOut($n)]);
    }

    public function titulos(Request $request): JsonResponse
    {
        return response()->json($this->fin->titulos(
            $request->query('tipo'),
            $request->query('status'),
        ));
    }

    public function criarTitulo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tipo' => ['required', 'in:RECEBER,PAGAR'],
            'natureza_id' => ['required', 'integer'],
            'valor' => ['required', 'numeric', 'gt:0'],
            'vencimento' => ['required', 'date'],
            'parceiro_id' => ['nullable', 'integer'],
            'descricao' => ['nullable', 'string', 'max:180'],
        ]);
        $t = $this->fin->criarAvulso($data);
        $this->auditoria->registrar('financeiro.titulo_avulso', $request->user(), 'titulo', $t->id, after: ['codigo' => $t->codigo], request: $request);

        return response()->json(['titulo' => $this->fin->tituloOut($t->fresh(['cliente', 'natureza', 'faturamento']))], 201);
    }

    public function cancelarTitulo(Request $request, int $id): JsonResponse
    {
        $t = $this->fin->cancelarAvulso(Titulo::query()->findOrFail($id));

        return response()->json(['titulo' => $this->fin->tituloOut($t)]);
    }

    public function baixar(Request $request, int $id): JsonResponse
    {
        $antes = $this->baixas->obter($id);
        $titulo = $this->baixas->baixar($antes, $request->user());
        if ($antes->status === 'ABERTO') {
            $this->auditoria->registrar('titulo.baixar', $request->user(), 'titulo', $titulo->id,
                after: ['codigo' => $titulo->codigo, 'status' => $titulo->status, 'valor' => (string) $titulo->valor], request: $request);
        }

        return response()->json(['titulo' => $this->fin->tituloOut($titulo->load(['cliente', 'natureza', 'faturamento']))]);
    }

    public function extratoDoTitulo(Request $request, int $id): JsonResponse
    {
        $titulo = Titulo::query()->with('cliente')->findOrFail($id);

        return response()->json(['movimentos' => $this->conciliacao->candidatosMovimentos(
            $this->conciliacao->tipoDoTitulo($titulo),
            (string) $titulo->valor,
            $titulo->cliente,
            ($titulo->baixado_em ?? $titulo->vencimento)?->toDateString(),
            $this->busca($request),
        )]);
    }

    public function vincularTitulo(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'movimento_ids' => ['required', 'array', 'min:1', 'max:20'],
            'movimento_ids.*' => ['integer'],
            'natureza_id' => ['nullable', 'integer'],
        ]);
        $this->conciliacao->vincular(
            $data['movimento_ids'],
            [$id],
            $request->user(),
            isset($data['natureza_id']) ? (int) $data['natureza_id'] : null,
        );

        return response()->json(['titulo' => $this->fin->tituloOut(Titulo::query()->with(['cliente', 'natureza', 'faturamento'])->findOrFail($id))]);
    }

    public function candidatosTitulos(Request $request, int $id): JsonResponse
    {
        return response()->json(['titulos' => $this->conciliacao->candidatosTitulos(
            FinanceiroMovimento::query()->findOrFail($id),
            $this->busca($request),
        )]);
    }

    public function recebimento(int $id): JsonResponse
    {
        $mov = FinanceiroMovimento::query()->with('conta:id,nome')->findOrFail($id);
        $cliente = $this->conciliacao->clienteProvavel($mov);

        return response()->json([
            'movimento' => $this->conciliacao->movimentoResumo($mov),
            'disponivel' => $mov->status === 'PENDENTE' && ! $mov->venda_id && (float) $mov->valor > 0,
            'cliente_id' => $cliente?->id,
        ]);
    }

    private function busca(Request $request): ?string
    {
        return mb_substr(trim((string) $request->query('q', '')), 0, 80) ?: null;
    }

    public function nfePendentes(): JsonResponse
    {
        return response()->json(['documentos' => $this->fin->nfeSemPagar()]);
    }

    public function pagarNfe(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'natureza_id' => ['nullable', 'integer'],
            'vencimento' => ['nullable', 'date'],
            'parcelas' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);
        $titulos = $this->fin->pagarNfe(DocumentoEntrada::query()->findOrFail($id), $data);

        return response()->json(['titulos' => array_map(fn (Titulo $t) => $this->fin->tituloOut($t), $titulos)], 201);
    }

    public function nfseIndex(Request $request): JsonResponse
    {
        return response()->json(['notas' => $this->fin->nfseLista($request->query('status'))]);
    }

    public function nfseSincronizar(Request $request): JsonResponse
    {
        $out = $this->nfseAdn->sincronizar($request->user());
        $this->auditoria->registrar('nfse.sincronizar', $request->user(), 'nfse_tomada', null, after: [
            'importadas' => $out['importadas'],
        ], request: $request);

        return response()->json($out + ['notas' => $this->fin->nfseLista(null)]);
    }

    public function nfseUpload(Request $request): JsonResponse
    {
        $request->validate(['arquivo' => ['required', 'file', 'max:5120']]);
        $nota = $this->fin->nfseUpload($request->file('arquivo'), $request->user());
        $this->auditoria->registrar('nfse.upload', $request->user(), 'nfse_tomada', $nota->id, after: ['codigo' => $nota->codigo], request: $request);

        return response()->json(['nota' => $this->fin->nfseOut($nota)], 201);
    }

    public function nfseXml(int $id): StreamedResponse
    {
        $nota = NfseTomada::query()->findOrFail($id);
        $xml = $this->nfseDanfse->xml($nota);
        $nome = ($nota->numero ?: $nota->codigo).'.xml';

        return response()->streamDownload(function () use ($xml) {
            echo $xml;
        }, $nome, [
            'Content-Type' => 'application/xml; charset=UTF-8',
        ]);
    }

    public function nfseDanfe(int $id): StreamedResponse
    {
        $nota = NfseTomada::query()->findOrFail($id);
        $html = $this->nfseDanfse->html($nota);
        $nome = 'DANFSe-'.($nota->numero ?: $nota->codigo).'.html';

        return response()->streamDownload(function () use ($html) {
            echo $html;
        }, $nome, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    public function nfseLancar(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'natureza_id' => ['required', 'integer'],
            'vencimento' => ['nullable', 'date'],
            'parcelas' => ['nullable', 'integer', 'min:1', 'max:12'],
            'parceiro_id' => ['nullable', 'integer'],
        ]);
        $nota = $this->fin->nfseLancar(NfseTomada::query()->findOrFail($id), $data);

        return response()->json(['nota' => $this->fin->nfseOut($nota)]);
    }

    public function nfseIgnorar(int $id): JsonResponse
    {
        return response()->json(['nota' => $this->fin->nfseOut($this->fin->nfseIgnorar(NfseTomada::query()->findOrFail($id)))]);
    }

    public function nfseDesfazer(int $id): JsonResponse
    {
        return response()->json(['nota' => $this->fin->nfseOut($this->fin->nfseDesfazer(NfseTomada::query()->findOrFail($id)))]);
    }

    public function contas(): JsonResponse
    {
        return response()->json([
            'contas' => $this->fin->contas(),
            'inter' => $this->fin->interDaEmpresa(),
        ]);
    }

    public function criarConta(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nome' => ['required', 'string', 'max:80'],
            'banco' => ['nullable', 'string', 'max:40'],
            'origem' => ['nullable', 'in:INTER,OFX,MANUAL'],
            'agencia' => ['nullable', 'string', 'max:12'],
            'numero' => ['nullable', 'string', 'max:24'],
        ]);

        return response()->json(['conta' => $this->fin->criarConta($data)], 201);
    }

    public function movimentos(Request $request): JsonResponse
    {
        $contaId = $request->query('conta_id');

        return response()->json([
            'movimentos' => $this->fin->movimentos($contaId ? (int) $contaId : null, $request->query('status')),
        ]);
    }

    public function movimentoManual(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conta_id' => ['required', 'integer'],
            'data' => ['required', 'date'],
            'valor' => ['required', 'numeric'],
            'descricao' => ['nullable', 'string', 'max:180'],
            'natureza_id' => ['nullable', 'integer'],
        ]);

        return response()->json(['movimento' => $this->fin->movOut($this->fin->movimentoManual($data))], 201);
    }

    public function importarOfx(Request $request, int $id): JsonResponse
    {
        $request->validate(['arquivo' => ['required', 'file', 'max:4096']]);
        $conta = FinanceiroConta::query()->findOrFail($id);
        $raw = (string) file_get_contents($request->file('arquivo')->getRealPath());
        $out = $this->fin->importarOfx($conta, $raw);

        return response()->json($out);
    }

    public function extratoInter(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'de' => ['required', 'date'],
            'ate' => ['required', 'date', 'after_or_equal:de'],
        ]);
        $out = $this->fin->puxarExtratoInter(FinanceiroConta::query()->findOrFail($id), $data['de'], $data['ate']);

        return response()->json($out);
    }

    public function sugestoes(int $id): JsonResponse
    {
        return response()->json(['sugestoes' => $this->fin->sugestoes(FinanceiroMovimento::query()->findOrFail($id))]);
    }

    public function conciliar(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'titulo_ids' => ['nullable', 'array'],
            'titulo_ids.*' => ['integer'],
            'natureza_id' => ['nullable', 'integer'],
        ]);
        $mov = $this->fin->conciliar(
            FinanceiroMovimento::query()->findOrFail($id),
            $data['titulo_ids'] ?? [],
            $request->user(),
            isset($data['natureza_id']) ? (int) $data['natureza_id'] : null,
        );

        return response()->json(['movimento' => $this->fin->movOut($mov)]);
    }

    public function desfazerMovimento(Request $request, int $id): JsonResponse
    {
        $mov = $this->fin->desfazerMovimento(FinanceiroMovimento::query()->findOrFail($id), $request->user());

        return response()->json(['movimento' => $this->fin->movOut($mov)]);
    }

    public function ignorarMovimento(Request $request, int $id): JsonResponse
    {
        return response()->json(['movimento' => $this->fin->movOut($this->fin->ignorarMovimento(FinanceiroMovimento::query()->findOrFail($id), $request->user()))]);
    }

    public function resultado(Request $request): JsonResponse
    {
        $de = (string) $request->query('de', now()->startOfMonth()->toDateString());
        $ate = (string) $request->query('ate', now()->toDateString());

        return response()->json($this->fin->resultado($de, $ate));
    }
}

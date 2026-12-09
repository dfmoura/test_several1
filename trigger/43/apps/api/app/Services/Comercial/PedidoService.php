<?php

namespace App\Services\Comercial;

use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\Entrega;
use App\Models\EstoqueMovimento;
use App\Models\Faturamento;
use App\Models\Orcamento;
use App\Models\OrdemProducao;
use App\Models\OrdemServico;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\Titulo;
use App\Services\Codigo\CodigoGenerator;
use App\Services\Calendario\DiasUteisService;
use App\Services\Estoque\CaixaExpedicao;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Fiscal\EmissaoFiscalService;
use App\Support\CatalogoServicoSaida;
use App\Support\FacasComposicao;
use App\Support\ListPeriodo;
use App\Support\OrcamentoAceiteFaixas;
use App\Support\PadraoDecimal;
use App\Support\TipoOperacaoSaida;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Conversão ORC LIBERADO → PED (estudo 32 GERACAO_PEDIDO / ADR_PRODUCAO_PED_OP_ESTOQUE).
 */
class PedidoService
{
    public function __construct(
        private readonly CodigoGenerator $codigos,
        private readonly DiasUteisService $diasUteis,
        private readonly OrcamentoContatoFicha $contatoFicha,
        private readonly CaixaExpedicao $caixas,
        private readonly EmissaoFiscalService $emissao,
    ) {}

    /**
     * Idempotente: se ORC já tem PED, devolve; se LIBERADO, cria.
     */
    public function garantirDeOrcamentoLiberado(Orcamento $orcamento): ?Pedido
    {
        $orcamento->loadMissing(['empresa', 'parceiro', 'pedido']);

        if ($orcamento->pedido) {
            return $orcamento->pedido;
        }

        if ($orcamento->status !== Orcamento::STATUS_APROVADO) {
            return null;
        }

        if ($orcamento->financeiro_status !== AdiantamentoService::FIN_LIBERADO) {
            return null;
        }

        return $this->criarDeOrcamento($orcamento);
    }

    public function criarDeOrcamento(Orcamento $orcamento): Pedido
    {
        $orcamento->loadMissing(['empresa', 'parceiro']);

        if ($orcamento->status !== Orcamento::STATUS_APROVADO) {
            throw ValidationException::withMessages([
                'orcamento' => ['Pedido só nasce de orçamento APROVADO.'],
            ]);
        }

        if ($orcamento->financeiro_status !== AdiantamentoService::FIN_LIBERADO) {
            throw ValidationException::withMessages([
                'orcamento' => ['Pedido exige liberação financeira (crédito/sinal ok).'],
            ]);
        }

        if (! $orcamento->parceiro_id) {
            throw ValidationException::withMessages([
                'parceiro_id' => ['Orçamento sem parceiro cadastrado.'],
            ]);
        }

        $existente = Pedido::query()
            ->where('empresa_id', $orcamento->empresa_id)
            ->where('orcamento_id', $orcamento->id)
            ->first();
        if ($existente) {
            return $existente;
        }

        $faixaIndex = (int) ($orcamento->aceite_faixa_index ?? 0);
        $jobs = $this->jobsDoOrcamento($orcamento);
        $primeiro = $jobs[0];
        $ordemPrimeiro = (int) ($primeiro['ordem'] ?? 1);
        $faixaIndexPrimeiro = OrcamentoAceiteFaixas::indiceDoItem($orcamento, $ordemPrimeiro, $faixaIndex);
        $faixa = $this->faixaDoJob($primeiro['result'], $faixaIndexPrimeiro);
        $input = $primeiro['input'];

        return DB::transaction(function () use ($orcamento, $faixaIndex, $faixaIndexPrimeiro, $faixa, $input, $jobs) {
            $ano = (int) now()->year;
            $codigo = $this->codigos->nextCode((int) $orcamento->empresa_id, 'PED-'.$ano, 5);

            $pedido = Pedido::query()->create([
                'empresa_id' => $orcamento->empresa_id,
                'codigo' => $codigo,
                'orcamento_id' => $orcamento->id,
                'parceiro_id' => $orcamento->parceiro_id,
                'vendedor_parceiro_id' => $orcamento->vendedor_parceiro_id,
                'status' => Pedido::STATUS_LIBERADO,
                'faixa_index' => $faixaIndexPrimeiro,
                'tolerancia_qtd_pct' => $this->toleranciaDoPedido($orcamento, $jobs),
                'prazo_entrega_dias' => $orcamento->prazo_entrega_dias,
                'snapshot' => [
                    'orcamento_codigo' => $orcamento->codigo,
                    'orcamento_versao' => $orcamento->versao,
                    'orcamento_linhagem' => $orcamento->linhagem ?: Orcamento::LINHAGEM_NOVO,
                    'orcamento_origem_id' => $orcamento->origem_orcamento_id,
                    'orcamento_origem_codigo' => $orcamento->origem_orcamento_id
                        ? (Orcamento::query()->whereKey($orcamento->origem_orcamento_id)->value('codigo'))
                        : null,
                    'input' => $input,
                    'faixa' => $faixa,
                ],
                'observacao' => $orcamento->observacao,
            ]);

            foreach ($jobs as $i => $job) {
                $ordem = (int) ($job['ordem'] ?? ($i + 1));
                if ($ordem < 1) {
                    $ordem = $i + 1;
                }
                $idx = OrcamentoAceiteFaixas::indiceDoItem($orcamento, $ordem, $faixaIndex);
                $this->criarItemDeJob($orcamento, $pedido, $job, $idx, $ordem);
            }

            return $pedido->fresh(['itens.produtoPa', 'parceiro', 'orcamento']);
        });
    }

    /**
     * Confirma separação de item REV — sem OP e sem MOV.
     * Volumes marcados ficam no snapshot (o que o estoque levou). A baixa é a NF-e.
     *
     * @param  list<array<string, mixed>>  $volumesMarcados
     * @return array<string, mixed>
     */
    public function separarRevenda(
        Empresa $empresa,
        Pedido $pedido,
        PedidoItem $item,
        array $volumesMarcados,
        int $caixaProdutoId,
        int $qtdeCaixas,
    ): array
    {
        if ($pedido->empresa_id !== $empresa->id || $item->pedido_id !== $pedido->id) {
            abort(404);
        }

        if (! in_array($pedido->status, Pedido::STATUSES_ABRE_ORDEM, true)) {
            throw ValidationException::withMessages([
                'pedido' => ['Separação só com pedido LIBERADO ou EM_PRODUCAO.'],
            ]);
        }

        if ($item->necessidade !== PedidoItem::NEC_REVENDA) {
            throw ValidationException::withMessages([
                'pedido_item_id' => ['Só item de revenda se confirma por separação (sem OP).'],
            ]);
        }

        if ($item->status !== PedidoItem::STATUS_PENDENTE) {
            throw ValidationException::withMessages([
                'pedido_item_id' => ['Item de revenda já separado ou cancelado.'],
            ]);
        }

        $caixa = $this->caixaDaRevenda($empresa, $caixaProdutoId, $qtdeCaixas);

        return DB::transaction(function () use ($pedido, $item, $volumesMarcados, $caixa, $qtdeCaixas) {
            $qtde = PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY);
            if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                throw ValidationException::withMessages([
                    'quantidade' => ['Item de revenda sem quantidade válida.'],
                ]);
            }

            $item->qtde_produzida = $qtde;
            $item->qtde_faturavel = $qtde;
            $item->status = PedidoItem::STATUS_PRODUZIDO;
            $item->save();

            $pendentes = $pedido->itens()
                ->whereNotIn('status', [PedidoItem::STATUS_PRODUZIDO, PedidoItem::STATUS_CANCELADO])
                ->exists();
            if (! $pendentes) {
                $pedido->status = Pedido::STATUS_PRODUZIDO;
                $pedido->save();
            }

            $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
            $registro = [
                'pedido_item_id' => $item->id,
                'qtde' => $qtde,
                'em' => now()->toIso8601String(),
                'volumes' => array_values($volumesMarcados),
                'caixa_produto_id' => $caixa->id,
                'qtde_caixas' => $qtdeCaixas,
            ];
            $snap['separacao_revenda'] = $registro;
            $porItem = is_array($snap['separacoes_revenda'] ?? null) ? $snap['separacoes_revenda'] : [];
            $porItem[(string) $item->id] = $registro;
            $snap['separacoes_revenda'] = $porItem;
            $pedido->snapshot = $snap;
            $pedido->save();

            return $this->show($pedido->fresh([
                'itens.produtoPa',
                'parceiro',
                'orcamento',
                'ordensProducao',
                'ordensServico',
                'faturamento',
                'entrega',
            ]));
        });
    }

    /**
     * Completa ou troca a caixa de uma revenda já separada, enquanto a NF não é oficial.
     * Não mexe em volume, status nem saldo.
     *
     * @return array<string, mixed>
     */
    public function informarCaixaRevenda(
        Empresa $empresa,
        Pedido $pedido,
        PedidoItem $item,
        int $caixaProdutoId,
        int $qtdeCaixas,
    ): array {
        if ($pedido->empresa_id !== $empresa->id || $item->pedido_id !== $pedido->id) {
            abort(404);
        }
        if ($pedido->status === Pedido::STATUS_CANCELADO) {
            throw ValidationException::withMessages([
                'pedido' => ['Pedido cancelado não recebe caixa.'],
            ]);
        }
        if ($item->necessidade !== PedidoItem::NEC_REVENDA) {
            throw ValidationException::withMessages([
                'pedido_item_id' => ['Só item de revenda leva caixa nesta separação.'],
            ]);
        }
        if ($item->status !== PedidoItem::STATUS_PRODUZIDO) {
            throw ValidationException::withMessages([
                'pedido_item_id' => ['Confirme a separação com a caixa antes de alterar.'],
            ]);
        }
        if ($this->caixas->notaOficial($empresa, (int) $pedido->id)) {
            throw ValidationException::withMessages([
                'caixa_produto_id' => ['NF já autorizada — a caixa não pode ser alterada.'],
            ]);
        }

        $caixa = $this->caixaDaRevenda($empresa, $caixaProdutoId, $qtdeCaixas);

        return DB::transaction(function () use ($pedido, $item, $caixa, $qtdeCaixas) {
            $pedido->refresh();
            $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
            $registro = $this->caixas->registro($pedido, $item) ?? [
                'pedido_item_id' => $item->id,
                'qtde' => PadraoDecimal::roundHalfUp((string) $item->qtde_pedida, PadraoDecimal::SCALE_QTY),
                'em' => now()->toIso8601String(),
                'volumes' => [],
            ];
            $registro['caixa_produto_id'] = $caixa->id;
            $registro['qtde_caixas'] = $qtdeCaixas;
            $porItem = is_array($snap['separacoes_revenda'] ?? null) ? $snap['separacoes_revenda'] : [];
            $porItem[(string) $item->id] = $registro;
            $snap['separacoes_revenda'] = $porItem;
            if (is_array($snap['separacao_revenda'] ?? null)
                && (int) ($snap['separacao_revenda']['pedido_item_id'] ?? 0) === (int) $item->id) {
                $snap['separacao_revenda'] = $registro;
            }
            $pedido->snapshot = $snap;
            $pedido->save();

            return $this->show($pedido->fresh([
                'itens.produtoPa',
                'parceiro',
                'orcamento',
                'ordensProducao',
                'ordensServico',
                'faturamento',
                'entrega',
            ]));
        });
    }

    private function caixaDaRevenda(Empresa $empresa, int $caixaProdutoId, int $qtdeCaixas): Produto
    {
        if ($qtdeCaixas < 1 || $qtdeCaixas > 9999) {
            throw ValidationException::withMessages([
                'qtde_caixas' => ['Informe quantas caixas saíram.'],
            ]);
        }

        return $this->caixas->exigir($empresa, $caixaProdutoId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(
        Empresa $empresa,
        ?string $q = null,
        ?string $status = null,
        ?string $de = null,
        ?string $ate = null,
    ): array {
        $query = Pedido::query()
            ->where('empresa_id', $empresa->id)
            ->with([
                'parceiro:id,codigo,razao_social',
                'vendedor:id,codigo,razao_social',
                'orcamento:id,codigo,parceiro_id,linhagem,origem_orcamento_id,status,financeiro_status',
                'orcamento.origem:id,codigo',
                'orcamento.linkAprovacao',
                'orcamento.parceiro:id,whatsapp,email,telefone,contato_nome,contato_funcao',
                'orcamento.parceiro.contatos',
                'itens',
                'faturamento',
            ])
            ->orderByDesc('id');

        if ($status) {
            $query->where('status', $status);
        }

        if ($q) {
            $like = '%'.$q.'%';
            $query->where(function ($w) use ($like) {
                $w->where('codigo', 'like', $like)
                    ->orWhere('pedido_cliente', 'like', $like)
                    ->orWhereHas('parceiro', function ($p) use ($like) {
                        $p->where('razao_social', 'like', $like)
                            ->orWhere('contato_nome', 'like', $like);
                    })
                    ->orWhereHas('parceiro.contatos', fn ($c) => $c->where('nome', 'like', $like))
                    ->orWhereHas('orcamento', fn ($o) => $o->where('codigo', 'like', $like))
                    ->orWhereHas('orcamento.linkAprovacao', fn ($l) => $l->where('destino_nome', 'like', $like));
            });
        }

        ListPeriodo::apply($query, 'created_at', $de, $ate);

        return $query->limit(200)->get()->map(fn (Pedido $p) => $this->toOut($p))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function show(Pedido $pedido): array
    {
        $pedido->load([
            'empresa:id,codigo,razao_social,nome_fantasia,cnpj,email,telefone,logradouro,numero,complemento,bairro,municipio,uf,cep',
            'parceiro:id,codigo,razao_social,nome_fantasia,cnpj_cpf,email,telefone,whatsapp,logradouro,numero,complemento,bairro,municipio,uf,cep',
            'vendedor:id,codigo,razao_social,nome_fantasia',
            'orcamento:id,codigo,parceiro_id,status,financeiro_status,tolerancia_qtd_pct,vendedor_parceiro_id,linhagem,origem_orcamento_id',
            'orcamento.origem:id,codigo',
            'itens.produtoPa:id,codigo,descricao_fiscal',
            'ordensProducao.materiais',
            'ordensServico',
            'faturamento.documentosFiscais',
            'entrega:id,pedido_id,codigo,status',
            'canceladoPor:id,name',
            ...Pedido::userStampWith(),
        ]);

        return $this->toOut($pedido, true);
    }

    /**
     * PED LIBERADO → CANCELADO (ADR_PED_CANCELAMENTO).
     * Só após OP devolvida ao pedido (sem MOV). Não mexe em estoque, ORC nem sinal.
     *
     * @return array<string, mixed>
     */
    public function cancelar(Empresa $empresa, Pedido $pedido, string $motivo): array
    {
        if ((int) $pedido->empresa_id !== (int) $empresa->id) {
            abort(404);
        }

        $motivo = trim($motivo);
        if (mb_strlen($motivo) < 3) {
            throw ValidationException::withMessages([
                'motivo' => ['Informe o motivo do cancelamento (mínimo 3 caracteres).'],
            ]);
        }

        $pedido = DB::transaction(function () use ($empresa, $pedido, $motivo) {
            $pedido = Pedido::query()
                ->with(['itens', 'orcamento.adiantamentoTitulo'])
                ->lockForUpdate()
                ->findOrFail($pedido->id);

            if ((int) $pedido->empresa_id !== (int) $empresa->id) {
                abort(404);
            }

            if ($pedido->status === Pedido::STATUS_CANCELADO) {
                return $pedido;
            }

            $bloqueios = $this->bloqueiosCancelar($pedido);
            if ($bloqueios !== []) {
                throw ValidationException::withMessages([
                    'pedido' => $bloqueios,
                ]);
            }

            $pedido->status = Pedido::STATUS_CANCELADO;
            $pedido->motivo_cancelamento = mb_substr($motivo, 0, 255);
            $pedido->cancelado_em = now();
            $pedido->cancelado_por = Auth::id();
            $pedido->save();

            foreach ($pedido->itens as $item) {
                if ($item->status === PedidoItem::STATUS_CANCELADO) {
                    continue;
                }
                $item->status = PedidoItem::STATUS_CANCELADO;
                $item->save();
            }

            $snap = is_array($pedido->snapshot) ? $pedido->snapshot : [];
            $hist = is_array($snap['historico'] ?? null) ? $snap['historico'] : [];
            $entrada = [
                'acao' => 'CANCELADO',
                'motivo' => $motivo,
                'em' => now()->toIso8601String(),
                'por' => Auth::id(),
            ];
            $sinalNota = $this->notaSinalCancelamento($pedido);
            if ($sinalNota !== null) {
                $entrada['sinal'] = $sinalNota;
            }
            $hist[] = $entrada;
            $snap['historico'] = $hist;
            $pedido->snapshot = $snap;
            $pedido->save();

            return $pedido;
        });

        return $this->show($pedido->fresh());
    }

    /**
     * @return list<string>
     */
    public function bloqueiosCancelar(Pedido $pedido): array
    {
        if ($pedido->status === Pedido::STATUS_CANCELADO) {
            return [];
        }

        $bloqueios = [];

        if ($pedido->status !== Pedido::STATUS_LIBERADO) {
            if ($pedido->status === Pedido::STATUS_EM_PRODUCAO) {
                $bloqueios[] = 'Devolva a ordem ao pedido antes de cancelar o pedido.';
            } else {
                $bloqueios[] = 'Só é possível cancelar pedido liberado (após devolver a ordem, se houver).';
            }
        }

        $opAtiva = OrdemProducao::query()
            ->where('pedido_id', $pedido->id)
            ->whereIn('status', [
                OrdemProducao::STATUS_ABERTA,
                OrdemProducao::STATUS_EM_ANDAMENTO,
                OrdemProducao::STATUS_CONCLUIDA,
            ])
            ->exists();
        if ($opAtiva) {
            $bloqueios[] = 'Há ordem de produção aberta ou concluída neste pedido. Devolva a OP ao pedido antes.';
        }

        $osAtiva = OrdemServico::query()
            ->where('pedido_id', $pedido->id)
            ->whereIn('status', [
                OrdemServico::STATUS_ABERTA,
                OrdemServico::STATUS_EM_ANDAMENTO,
                OrdemServico::STATUS_CONCLUIDA,
            ])
            ->exists();
        if ($osAtiva) {
            $bloqueios[] = 'Há ordem de serviço neste pedido. Cancelamento de OS permanece fora de escopo.';
        }

        if (Faturamento::query()
            ->where('pedido_id', $pedido->id)
            ->where('status', Faturamento::STATUS_CONFIRMADO)
            ->exists()) {
            $bloqueios[] = 'Há faturamento confirmado. Estorne o faturamento antes de cancelar o pedido.';
        }

        if (Entrega::query()
            ->where('empresa_id', $pedido->empresa_id)
            ->where('pedido_id', $pedido->id)
            ->whereIn('status', [
                Entrega::STATUS_AGUARDA_RETIRADA,
                Entrega::STATUS_EM_TRANSITO,
                Entrega::STATUS_ENTREGUE,
            ])
            ->exists()) {
            $bloqueios[] = 'Há romaneio de entrega neste pedido. Cancele a expedição antes.';
        }

        $opIds = OrdemProducao::query()
            ->where('pedido_id', $pedido->id)
            ->pluck('id');
        if ($opIds->isNotEmpty()
            && EstoqueMovimento::query()->whereIn('ordem_producao_id', $opIds)->exists()) {
            $bloqueios[] = 'Há movimento de estoque de produção neste pedido. Cancelamento com estorno permanece fora de escopo.';
        }

        return $bloqueios;
    }

    public function podeCancelar(Pedido $pedido): bool
    {
        if ($pedido->status === Pedido::STATUS_CANCELADO) {
            return false;
        }

        return $this->bloqueiosCancelar($pedido) === [];
    }

    /**
     * @return array{codigo: string, valor: string, nota: string}|null
     */
    private function notaSinalCancelamento(Pedido $pedido): ?array
    {
        $pedido->loadMissing(['orcamento.adiantamentoTitulo']);
        $titulo = $pedido->orcamento?->adiantamentoTitulo;
        if (! $titulo instanceof Titulo) {
            return null;
        }

        return [
            'codigo' => (string) $titulo->codigo,
            'valor' => (string) $titulo->valor,
            'nota' => 'Sinal quitado permanece como crédito do cliente; devolução ou compensação é tratada fora do PED.',
        ];
    }

    /**
     * Grava a referência externa do comprador (PO / OC do cliente).
     * Ecoa em Dados adicionais da NF-e enquanto a nota não for oficial.
     *
     * @return array<string, mixed>
     */
    public function atualizarPedidoCliente(Empresa $empresa, Pedido $pedido, ?string $valor): array
    {
        if ((int) $pedido->empresa_id !== (int) $empresa->id) {
            abort(404);
        }

        $pedido->loadMissing(['faturamento.documentosFiscais']);

        if (! $this->podeEditarPedidoCliente($pedido)) {
            throw ValidationException::withMessages([
                'pedido_cliente' => [
                    'Pedido / OC do cliente só pode ser alterado enquanto a NF-e não estiver autorizada ou em processamento.',
                ],
            ]);
        }

        $limpo = preg_replace('/\s+/u', ' ', trim((string) $valor)) ?? '';
        $pedido->pedido_cliente = $limpo !== '' ? mb_substr($limpo, 0, 60) : null;
        $pedido->save();

        $fat = $pedido->faturamento;
        if ($fat instanceof Faturamento && $fat->status === Faturamento::STATUS_CONFIRMADO) {
            $this->emissao->rebuildPrevistas(
                $empresa,
                $fat->fresh(['transportador', 'pedido', 'parceiro', 'itens.pedidoItem.produtoPa', 'titulos']),
            );
        }

        return $this->show($pedido->fresh());
    }

    public function podeEditarPedidoCliente(Pedido $pedido): bool
    {
        if ($pedido->status === Pedido::STATUS_CANCELADO) {
            return false;
        }

        $pedido->loadMissing(['faturamento.documentosFiscais']);
        $fat = $pedido->faturamento;
        if (! $fat instanceof Faturamento) {
            return true;
        }

        if (in_array($fat->nf_status, [Faturamento::NF_AUTORIZADA, Faturamento::NF_CANCELADA], true)) {
            return false;
        }

        foreach ($fat->documentosFiscais as $doc) {
            if ($doc->status === DocumentoFiscalSaida::STATUS_AUTORIZADO
                || $doc->status === DocumentoFiscalSaida::STATUS_PROCESSANDO) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toOut(Pedido $p, bool $detalhe = false): array
    {
        $out = [
            'id' => $p->id,
            'codigo' => $p->codigo,
            'status' => $p->status,
            'faixa_index' => $p->faixa_index,
            'tolerancia_qtd_pct' => (string) $p->tolerancia_qtd_pct,
            'prazo_entrega_dias' => $p->prazo_entrega_dias,
            ...$this->diasUteis->previsaoParaPedido($p),
            'observacao' => $p->observacao,
            'pedido_cliente' => $p->pedido_cliente,
            'parceiro' => $p->parceiro ? [
                'id' => $p->parceiro->id,
                'codigo' => $p->parceiro->codigo,
                'razao_social' => $p->parceiro->razao_social,
            ] : null,
            'vendedor' => $p->vendedor ? [
                'id' => $p->vendedor->id,
                'codigo' => $p->vendedor->codigo,
                'razao_social' => $p->vendedor->razao_social,
            ] : null,
            'orcamento' => $p->orcamento ? [
                'id' => $p->orcamento->id,
                'codigo' => $p->orcamento->codigo,
                'status' => $p->orcamento->status ?? null,
                'financeiro_status' => $p->orcamento->financeiro_status ?? null,
                'linhagem' => $p->orcamento->linhagem ?: Orcamento::LINHAGEM_NOVO,
                'origem_orcamento' => $p->orcamento->origem_orcamento_id
                    ? [
                        'id' => (int) $p->orcamento->origem_orcamento_id,
                        'codigo' => $p->orcamento->relationLoaded('origem') && $p->orcamento->origem
                            ? $p->orcamento->origem->codigo
                            : (string) (Orcamento::query()->whereKey($p->orcamento->origem_orcamento_id)->value('codigo') ?? ''),
                    ]
                    : null,
            ] : null,
            'contato_cliente' => $p->relationLoaded('orcamento') && $p->orcamento
                ? $this->contatoFicha->resolver($p->orcamento)
                : null,
            'itens' => $p->itens->map(fn (PedidoItem $i) => [
                'id' => $i->id,
                'ordem' => $i->ordem,
                'necessidade' => $i->necessidade,
                'familia_fiscal' => $i->familia_fiscal,
                'descricao' => $i->descricao,
                'especificacao' => $i->especificacao,
                'faixa_index' => self::faixaIndexDoItem($i),
                'qtde_pedida' => (string) $i->qtde_pedida,
                'qtde_produzida' => (string) $i->qtde_produzida,
                'qtde_faturavel' => (string) $i->qtde_faturavel,
                'unidade' => $i->unidade,
                'preco_unitario' => $i->preco_unitario !== null ? (string) $i->preco_unitario : null,
                'valor_total' => $i->valor_total !== null ? (string) $i->valor_total : null,
                'status' => $i->status,
                'produto_pa' => $i->produtoPa ? [
                    'id' => $i->produtoPa->id,
                    'codigo' => $i->produtoPa->codigo,
                    'descricao_fiscal' => $i->produtoPa->descricao_fiscal,
                ] : null,
            ])->all(),
            'created_at' => optional($p->created_at)?->toIso8601String(),
            'updated_at' => optional($p->updated_at)?->toIso8601String(),
            'apto_faturar' => $p->status === Pedido::STATUS_FATURADO
                ? false
                : ($p->status === Pedido::STATUS_PRODUZIDO),
            'faturamento' => $p->relationLoaded('faturamento') && $p->faturamento
                ? [
                    'id' => $p->faturamento->id,
                    'codigo' => $p->faturamento->codigo,
                    'status' => $p->faturamento->status,
                    'nf_status' => $p->faturamento->nf_status,
                    'valor_bruto' => (string) $p->faturamento->valor_bruto,
                    'valor_adiantamento' => (string) $p->faturamento->valor_adiantamento,
                    'valor_a_cobrar' => (string) $p->faturamento->valor_a_cobrar,
                ]
                : null,
            'entrega' => $p->relationLoaded('entrega') && $p->entrega
                ? [
                    'id' => $p->entrega->id,
                    'codigo' => $p->entrega->codigo,
                    'status' => $p->entrega->status,
                ]
                : null,
        ];

        if ($detalhe) {
            $out['snapshot'] = $p->snapshot;
            $out['pode_editar_pedido_cliente'] = $this->podeEditarPedidoCliente($p);
            $out['pode_cancelar'] = $this->podeCancelar($p);
            $out['motivo_cancelamento'] = $p->motivo_cancelamento;
            $out['cancelado_em'] = optional($p->cancelado_em)?->toIso8601String();
            $out['cancelado_por'] = Pedido::userStampFrom(
                $p->relationLoaded('canceladoPor') ? $p->canceladoPor : null
            );
            $out['criado_por'] = Pedido::userStampFrom($p->criador);
            $out['atualizado_por'] = Pedido::userStampFrom($p->atualizador);
            $out['empresa'] = $this->empresaComercialOut($p);
            if ($p->parceiro) {
                $out['parceiro'] = array_merge($out['parceiro'] ?? [], [
                    'nome_fantasia' => $p->parceiro->nome_fantasia,
                    'cnpj_cpf' => $p->parceiro->cnpj_cpf,
                    'email' => $p->parceiro->email,
                    'telefone' => $p->parceiro->telefone,
                    'whatsapp' => $p->parceiro->whatsapp ?? null,
                    'logradouro' => $p->parceiro->logradouro,
                    'numero' => $p->parceiro->numero,
                    'complemento' => $p->parceiro->complemento,
                    'bairro' => $p->parceiro->bairro,
                    'municipio' => $p->parceiro->municipio,
                    'uf' => $p->parceiro->uf,
                    'cep' => $p->parceiro->cep,
                ]);
            }
            $out['ordens_producao'] = $p->ordensProducao->map(function ($o) {
                $mats = $o->relationLoaded('materiais') ? $o->materiais : collect();
                $pendentes = $mats->filter(fn ($m) => $m->saida_movimento_id === null)->count();
                $requisitados = $mats->filter(fn ($m) => $m->saida_movimento_id !== null)->count();

                return [
                    'id' => $o->id,
                    'codigo' => $o->codigo,
                    'status' => $o->status,
                    'pedido_item_id' => $o->pedido_item_id,
                    'qtde_planejada' => (string) $o->qtde_planejada,
                    'qtde_boa' => $o->qtde_boa !== null ? (string) $o->qtde_boa : null,
                    'materiais_resumo' => [
                        'total' => $mats->count(),
                        'pendentes' => $pendentes,
                        'requisitados' => $requisitados,
                    ],
                ];
            })->all();
            $out['ordens_servico'] = $p->ordensServico->map(fn ($o) => [
                'id' => $o->id,
                'codigo' => $o->codigo,
                'status' => $o->status,
                'pedido_item_id' => $o->pedido_item_id,
                'qtde_planejada' => (string) $o->qtde_planejada,
                'qtde_executada' => $o->qtde_executada !== null ? (string) $o->qtde_executada : null,
            ])->all();
        }

        return $out;
    }

    /**
     * Identidade comercial da EMP para confirmação de pedido ao cliente.
     *
     * @return array<string, mixed>|null
     */
    private function empresaComercialOut(Pedido $p): ?array
    {
        $emp = $p->relationLoaded('empresa') ? $p->empresa : null;
        if ($emp === null) {
            return null;
        }

        return [
            'id' => $emp->id,
            'codigo' => $emp->codigo,
            'razao_social' => $emp->razao_social,
            'nome_fantasia' => $emp->nome_fantasia,
            'cnpj' => $emp->cnpj,
            'email' => $emp->email,
            'telefone' => $emp->telefone,
            'logradouro' => $emp->logradouro,
            'numero' => $emp->numero,
            'complemento' => $emp->complemento,
            'bairro' => $emp->bairro,
            'municipio' => $emp->municipio,
            'uf' => $emp->uf,
            'cep' => $emp->cep,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function faixaAprovada(Orcamento $orcamento, int $faixaIndex): array
    {
        $faixas = $orcamento->result_snapshot['faixas'] ?? [];
        if (! is_array($faixas) || ! array_key_exists($faixaIndex, $faixas) || ! is_array($faixas[$faixaIndex])) {
            throw ValidationException::withMessages([
                'faixa_index' => ['Faixa aprovada inválida.'],
            ]);
        }

        return $faixas[$faixaIndex];
    }

    /**
     * @return list<array{ordem: int, input: array<string, mixed>, result: array<string, mixed>}>
     */
    private function jobsDoOrcamento(Orcamento $orcamento): array
    {
        $orcamento->loadMissing('itens');
        if ($orcamento->itens->isNotEmpty()) {
            return $orcamento->itens
                ->sortBy('ordem')
                ->values()
                ->map(static fn ($item) => [
                    'ordem' => (int) $item->ordem,
                    'input' => is_array($item->input_snapshot) ? $item->input_snapshot : [],
                    'result' => is_array($item->result_snapshot) ? $item->result_snapshot : [],
                ])
                ->all();
        }

        return [[
            'ordem' => 1,
            'input' => is_array($orcamento->input_snapshot) ? $orcamento->input_snapshot : [],
            'result' => is_array($orcamento->result_snapshot) ? $orcamento->result_snapshot : [],
        ]];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function faixaDoJob(array $result, int $faixaIndex): array
    {
        $faixas = $result['faixas'] ?? [];
        if (is_array($faixas) && isset($faixas[$faixaIndex]) && is_array($faixas[$faixaIndex])) {
            return $faixas[$faixaIndex];
        }
        if (is_array($faixas) && isset($faixas[0]) && is_array($faixas[0])) {
            return $faixas[0];
        }

        throw ValidationException::withMessages([
            'faixa_index' => ['Faixa aprovada inválida.'],
        ]);
    }

    /**
     * @param  array{input: array<string, mixed>, result: array<string, mixed>}  $job
     */
    private function criarItemDeJob(
        Orcamento $orcamento,
        Pedido $pedido,
        array $job,
        int $faixaIndex,
        int $ordem,
    ): PedidoItem {
        $input = $job['input'];
        $faixa = $this->faixaDoJob($job['result'], $faixaIndex);
        $necessidade = $this->resolverNecessidade($input);
        $tipoOp = TipoOperacaoSaida::fromInput($input['tipo_operacao'] ?? $necessidade);
        if ($tipoOp === TipoOperacaoSaida::SERVICO) {
            $necessidade = PedidoItem::NEC_SERVICO;
        }

        $travado = PrecoTravadoPedido::daFaixa($faixa);
        $qtde = $travado['qtde_faixa'];
        if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) <= 0) {
            throw ValidationException::withMessages([
                'quantidade' => ['Faixa aprovada sem quantidade válida.'],
            ]);
        }

        $servico = $necessidade === PedidoItem::NEC_SERVICO
            ? CatalogoServicoSaida::get((string) ($input['tipo_servico'] ?? CatalogoServicoSaida::AVULSO))
            : null;
        $produto = $this->resolverProdutoDoItem($orcamento->empresa, $necessidade, $input);

        $unidade = 'MIL';
        $familia = 'PA-ETQ';
        if ($servico !== null) {
            $familia = $servico['familia_fiscal'];
            $unidade = strtoupper(trim((string) ($input['unidade'] ?? $servico['unidade_padrao']))) ?: $servico['unidade_padrao'];
        } elseif ($necessidade === PedidoItem::NEC_SERVICO) {
            $familia = 'SVC';
            $unidade = 'UN';
        } elseif ($necessidade === PedidoItem::NEC_REVENDA) {
            $familia = strtoupper(trim((string) ($input['familia_fiscal'] ?? $produto?->grupo ?? 'REV'))) ?: 'REV';
            $unidade = strtoupper(trim((string) ($input['unidade'] ?? $produto?->unidade_comercial ?? 'UN'))) ?: 'UN';
        }

        return PedidoItem::query()->create([
            'empresa_id' => $orcamento->empresa_id,
            'pedido_id' => $pedido->id,
            'ordem' => $ordem,
            'necessidade' => $necessidade,
            'familia_fiscal' => $familia,
            'descricao' => $this->montarDescricao($input, $faixa),
            'especificacao' => $this->montarEspecificacao($input, $servico, $faixa, $faixaIndex),
            'qtde_pedida' => $qtde,
            'qtde_produzida' => '0',
            'qtde_faturavel' => '0',
            'unidade' => $unidade,
            'preco_unitario' => $travado['preco_unitario'],
            'valor_total' => $travado['valor_comercial'],
            'status' => PedidoItem::STATUS_PENDENTE,
            'produto_pa_id' => $produto?->id,
        ]);
    }

    /**
     * @param  list<array{input: array<string, mixed>, result: array<string, mixed>}>  $jobs
     */
    private function toleranciaDoPedido(Orcamento $orcamento, array $jobs): string
    {
        $soRevenda = $jobs !== [] && collect($jobs)->every(
            fn (array $job) => PedidoItem::isRevenda($this->resolverNecessidade($job['input']))
        );

        return $soRevenda ? '0' : (string) ($orcamento->tolerancia_qtd_pct ?? '20');
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolverNecessidade(array $input): string
    {
        $raw = strtoupper(trim((string) ($input['necessidade'] ?? $input['tipo_pedido'] ?? 'PRODUCAO')));
        if (in_array($raw, PedidoItem::NECESSIDADES, true)) {
            return $raw;
        }
        if (str_contains($raw, 'SERV')) {
            return PedidoItem::NEC_SERVICO;
        }
        if (str_contains($raw, 'REV')) {
            return PedidoItem::NEC_REVENDA;
        }

        return PedidoItem::NEC_PRODUCAO;
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function resolverProdutoDoItem(?Empresa $empresa, string $necessidade, array $input): ?Produto
    {
        if ($empresa === null) {
            return null;
        }

        if ($necessidade === PedidoItem::NEC_REVENDA) {
            $id = (int) ($input['produto_id'] ?? 0);
            if ($id < 1) {
                return null;
            }

            return Produto::query()
                ->where('empresa_id', $empresa->id)
                ->whereKey($id)
                ->where('familia', 'REV')
                ->where('situacao', 'ATIVO')
                ->first();
        }

        if ($necessidade !== PedidoItem::NEC_PRODUCAO) {
            return null;
        }

        return Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('codigo', 'like', 'PA-ETQ%')
            ->where('situacao', 'ATIVO')
            ->orderBy('codigo')
            ->first();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $faixa
     */
    private function montarDescricao(array $input, array $faixa): string
    {
        $revendaDesc = trim((string) ($input['produto_descricao'] ?? $input['produto_codigo'] ?? ''));
        if (PedidoItem::isRevenda($input['necessidade'] ?? null) && $revendaDesc !== '') {
            $codigo = trim((string) ($input['produto_codigo'] ?? ''));
            $label = $codigo !== '' && ! str_contains($revendaDesc, $codigo)
                ? $codigo.' · '.$revendaDesc
                : $revendaDesc;
            $q = isset($faixa['quantidade'])
                ? PadraoDecimal::roundHalfUp((string) $faixa['quantidade'], 0)
                : null;

            return mb_substr($q ? $label.' · Q '.$q : $label, 0, 255);
        }

        $servicoDesc = trim((string) ($input['descricao_servico'] ?? ''));
        if ($servicoDesc !== '') {
            $q = isset($faixa['quantidade'])
                ? PadraoDecimal::roundHalfUp((string) $faixa['quantidade'], 0)
                : null;

            return mb_substr($q ? $servicoDesc.' · Q '.$q : $servicoDesc, 0, 255);
        }

        $parts = array_filter([
            $input['medida'] ?? null,
            isset($input['papel']) ? (string) $input['papel'] : null,
            isset($input['cores']) ? $input['cores'].' cor(es)' : null,
            $input['acabamento'] ?? null,
            isset($faixa['quantidade']) ? 'Q '.PadraoDecimal::roundHalfUp((string) $faixa['quantidade'], 0) : null,
        ]);

        $desc = implode(' · ', $parts);

        return $desc !== '' ? mb_substr($desc, 0, 255) : 'Item do pedido';
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $servico
     * @param  array<string, mixed>  $faixa
     * @return array<string, mixed>
     */
    private function montarEspecificacao(array $input, ?array $servico, array $faixa, int $faixaIndex): array
    {
        $contrato = [
            'faixa_index' => $faixaIndex,
            'faixa' => $faixa,
        ];

        if (PedidoItem::isRevenda($input['necessidade'] ?? null)) {
            return [
                'tipo_operacao' => TipoOperacaoSaida::INDUSTRIALIZACAO,
                'necessidade' => PedidoItem::NEC_REVENDA,
                'produto_id' => $input['produto_id'] ?? null,
                'produto_codigo' => $input['produto_codigo'] ?? null,
                'produto_descricao' => $input['produto_descricao'] ?? null,
                'familia_fiscal' => $input['familia_fiscal'] ?? null,
                'unidade' => $input['unidade'] ?? null,
                ...$contrato,
            ];
        }

        if ($servico !== null || TipoOperacaoSaida::isServico($input['tipo_operacao'] ?? $input['necessidade'] ?? null)) {
            $cat = $servico ?? CatalogoServicoSaida::get((string) ($input['tipo_servico'] ?? CatalogoServicoSaida::AVULSO));

            return [
                'tipo_operacao' => TipoOperacaoSaida::SERVICO,
                'tipo_servico' => $cat['codigo'],
                'descricao_servico' => $input['descricao_servico'] ?? $cat['descricao_padrao'],
                'material_cliente' => (bool) ($input['material_cliente'] ?? $cat['material_cliente_padrao']),
                'unidade' => $input['unidade'] ?? $cat['unidade_padrao'],
                'horas_maquina' => $input['horas_maquina'] ?? null,
                'maquina' => $input['maquina'] ?? null,
                'cessao_bem_id' => $input['cessao_bem_id'] ?? null,
                'codigo_tributacao_nacional_iss' => $input['codigo_tributacao_nacional_iss'] ?? $cat['codigo_tributacao_nacional_iss'],
                'codigo_nbs' => $input['codigo_nbs'] ?? $cat['codigo_nbs'],
                ...$contrato,
            ];
        }

        return [
            'tipo_operacao' => TipoOperacaoSaida::INDUSTRIALIZACAO,
            'necessidade' => PedidoItem::NEC_PRODUCAO,
            'medida' => $input['medida'] ?? null,
            'papel' => $input['papel'] ?? null,
            'papel_tarifa' => $input['papel_tarifa'] ?? null,
            'papel_produto_id' => $input['papel_produto_id'] ?? null,
            'papel_produto_codigo' => $input['papel_produto_codigo'] ?? null,
            'cores' => $input['cores'] ?? null,
            'acabamento' => $input['acabamento'] ?? null,
            'acabamento_tarifa' => $input['acabamento_tarifa'] ?? null,
            'acabamento_complemento' => $input['acabamento_complemento'] ?? null,
            'acabamento_produto_id' => $input['acabamento_produto_id'] ?? null,
            'acabamento_produto_codigo' => $input['acabamento_produto_codigo'] ?? null,
            'maquina' => $input['maquina'] ?? null,
            'tubete' => $input['tubete'] ?? null,
            'tubete_rotulo' => $input['tubete_rotulo'] ?? null,
            'tubete_produto_id' => $input['tubete_produto_id'] ?? null,
            'tubete_produto_codigo' => $input['tubete_produto_codigo'] ?? null,
            'etiq_por_rolo' => $input['etiq_por_rolo'] ?? null,
            'largura_cm' => $input['largura_cm'] ?? null,
            'puxada_cm' => $input['puxada_cm'] ?? null,
            'z' => $input['z'] ?? null,
            'colunas' => $input['colunas'] ?? null,
            'formato_faca' => $input['formato_faca'] ?? null,
            'faca_nova' => $input['faca_nova'] ?? $faixa['faca_nova'] ?? null,
            'faca_posicao' => $this->facaPosicaoDoInput($input),
            'coluna_rebobinacao' => $input['coluna_rebobinacao'] ?? null,
            'saida_etiqueta' => $input['saida_etiqueta'] ?? null,
            'facas' => $input['facas'] ?? $faixa['facas'] ?? null,
            'modelos_composicao' => $input['modelos_composicao'] ?? null,
            'modelos_composicao_quantidades' => $input['modelos_composicao_quantidades'] ?? null,
            ...$contrato,
        ];
    }

    public static function faixaIndexDoItem(PedidoItem $item): ?int
    {
        $spec = is_array($item->especificacao) ? $item->especificacao : [];
        if (! array_key_exists('faixa_index', $spec) || $spec['faixa_index'] === null) {
            return null;
        }

        return (int) $spec['faixa_index'];
    }

    /**
     * Posição no cilindro: escalar do job ou faca principal.
     *
     * @param  array<string, mixed>  $input
     */
    private function facaPosicaoDoInput(array $input): ?string
    {
        $top = $input['faca_posicao'] ?? null;
        if (is_string($top) && $top !== '') {
            return $top;
        }

        $principal = FacasComposicao::principal($input['facas'] ?? null);
        $pos = $principal['posicao'] ?? null;

        return is_string($pos) && $pos !== '' ? $pos : null;
    }
}

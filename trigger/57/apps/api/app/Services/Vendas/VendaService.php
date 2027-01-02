<?php

namespace App\Services\Vendas;

use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Models\VendaItem;
use App\Models\VendaItemVolume;
use App\Services\Checkout\CheckoutLinkService;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Financeiro\ConciliacaoService;
use App\Services\Parceiros\EnderecoEntregaService;
use App\Support\Cnpj;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Venda a partir do estoque (ADR-008 + BL-023).
 * Confirmar NÃO gera MOV — baixa só na NF oficial (ADR-009).
 * Com volumes: reserva rolos no confirmar; qtde linha = Σ etiquetas.
 * Pré-recebimento (ADR-018): Confirmar exige PAGA|DISPENSADA quando o gate está ligado.
 */
final class VendaService
{
    public function __construct(
        private readonly EstoqueVolumeService $volumes,
        private readonly CheckoutLinkService $checkout,
        private readonly ConciliacaoService $conciliacao,
        private readonly EnderecoEntregaService $enderecosEntrega,
    ) {}

    /**
     * @param  array{
     *   parceiro_id: int,
     *   observacao?: ?string,
     *   n_caixas?: int|null,
     *   rolos_por_caixa?: int|null,
     *   especie_volume?: ?string,
     *   tipo_entrega?: string,
     *   frete?: array<string, mixed>|null,
     *   itens: list<array{
     *     produto_id: int,
     *     qtde?: numeric-string|float|int,
     *     preco_unitario: numeric-string|float|int,
     *     volume_ids?: list<int>
     *   }>
     * }  $input
     */
    public function criar(array $input, User $user): Venda
    {
        return DB::transaction(function () use ($input, $user) {
            $cliente = $this->assertCliente((int) $input['parceiro_id']);
            $itens = $this->normalizeItens($input['itens'] ?? []);
            $this->assertSaldoDisponivel($itens);
            $tipo = $this->normalizeTipoEntrega($input['tipo_entrega'] ?? null);

            $venda = Venda::query()->create([
                'codigo' => $this->nextCodigo(),
                'parceiro_id' => $cliente->id,
                'status' => 'RASCUNHO',
                'total' => '0',
                'ajuste' => $this->normalizarAjuste($input['ajuste'] ?? '0'),
                'observacao' => $this->nullIfEmpty($input['observacao'] ?? null),
                'n_caixas' => $this->intOrNull($input['n_caixas'] ?? null),
                'rolos_por_caixa' => $this->intOrNull($input['rolos_por_caixa'] ?? null),
                'especie_volume' => $this->nullIfEmpty($input['especie_volume'] ?? null) ?: null,
                'tipo_entrega' => $tipo,
                'endereco_entrega_json' => $this->snapshotEntrega($cliente, $tipo, $input['endereco_entrega_id'] ?? null),
                'frete_valor' => '0.00',
                'cobranca_status' => 'NENHUMA',
                'created_by' => $user->id,
            ]);

            $this->replaceItens($venda, $itens);
            $this->sugerirCaixasSeVazio($venda);
            $this->aplicarFrete($venda, $tipo, $input['frete'] ?? null);
            $venda->total = $this->totalComFrete($venda);
            $venda->save();

            if (! empty($input['recebimento_ids'])) {
                $this->conciliacao->reservarParaVenda($venda, $input['recebimento_ids'], $user);
            }

            return $this->load($venda->id);
        });
    }

    /**
     * @param  array{
     *   parceiro_id?: int,
     *   observacao?: ?string,
     *   n_caixas?: int|null,
     *   rolos_por_caixa?: int|null,
     *   especie_volume?: ?string,
     *   tipo_entrega?: string,
     *   frete?: array<string, mixed>|null,
     *   itens?: list<array{
     *     produto_id: int,
     *     qtde?: numeric-string|float|int,
     *     preco_unitario: numeric-string|float|int,
     *     volume_ids?: list<int>
     *   }>
     * }  $input
     */
    public function atualizar(Venda $venda, array $input): Venda
    {
        if ($venda->status !== 'RASCUNHO') {
            throw ValidationException::withMessages([
                'venda' => 'Só rascunho pode ser editado.',
            ]);
        }

        return DB::transaction(function () use ($venda, $input) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();

            $cobranca = strtoupper((string) ($venda->cobranca_status ?: 'NENHUMA'));
            $alteraValor = isset($input['itens'])
                || array_key_exists('frete', $input)
                || array_key_exists('tipo_entrega', $input)
                || array_key_exists('ajuste', $input);
            if ($alteraValor && in_array($cobranca, ['PENDENTE', 'PAGA'], true)) {
                throw ValidationException::withMessages([
                    'cobranca' => 'Venda com cobrança '.$cobranca.' — não altere itens/frete/total. Cancele a cobrança ou a venda antes.',
                ]);
            }

            $trocaEntrega = array_key_exists('endereco_entrega_id', $input);
            if ($trocaEntrega && in_array($cobranca, ['PENDENTE', 'PAGA'], true)) {
                throw ValidationException::withMessages([
                    'endereco_entrega_id' => 'Venda com cobrança '.$cobranca.' — o endereço de entrega não pode mudar.',
                ]);
            }
            $entregaAnterior = $venda->enderecoEntrega();
            $clienteAnterior = (int) $venda->parceiro_id;

            if (isset($input['parceiro_id'])) {
                $cliente = $this->assertCliente((int) $input['parceiro_id']);
                $venda->parceiro_id = $cliente->id;
            }
            if (array_key_exists('observacao', $input)) {
                $venda->observacao = $this->nullIfEmpty($input['observacao']);
            }
            if (array_key_exists('n_caixas', $input)) {
                $venda->n_caixas = $this->intOrNull($input['n_caixas']);
            }
            if (array_key_exists('rolos_por_caixa', $input)) {
                $venda->rolos_por_caixa = $this->intOrNull($input['rolos_por_caixa']);
            }
            if (array_key_exists('especie_volume', $input)) {
                $venda->especie_volume = $this->nullIfEmpty($input['especie_volume']);
            }
            if (array_key_exists('ajuste', $input)) {
                $venda->ajuste = $this->normalizarAjuste($input['ajuste']);
            }
            if (isset($input['itens'])) {
                $itens = $this->normalizeItens($input['itens'], (int) $venda->id);
                $this->assertSaldoDisponivel($itens);
                $this->replaceItens($venda, $itens);
                $this->sugerirCaixasSeVazio($venda);
            }

            $tipo = array_key_exists('tipo_entrega', $input)
                ? $this->normalizeTipoEntrega($input['tipo_entrega'])
                : ($venda->tipo_entrega ?: Venda::ENTREGA_RETIRAR);
            $venda->tipo_entrega = $tipo;

            if ($trocaEntrega) {
                $cliente = Parceiro::query()->findOrFail($venda->parceiro_id);
                $venda->endereco_entrega_json = $this->snapshotEntrega($cliente, $tipo, $input['endereco_entrega_id']);
            } elseif ($tipo === Venda::ENTREGA_RETIRAR || (int) $venda->parceiro_id !== $clienteAnterior) {
                $venda->endereco_entrega_json = null;
            }
            if ($entregaAnterior != $venda->enderecoEntrega() && $tipo === Venda::ENTREGA_TERCEIROS) {
                // Cotação anterior era para outro destino.
                if (! $venda->freteManual()) {
                    $this->limparSnapshotFrete($venda);
                }
                $venda->checkout_frete_token = null;
                $venda->checkout_frete_opcoes_json = null;
                $venda->checkout_frete_expira_em = null;
            }

            if (array_key_exists('frete', $input) || array_key_exists('tipo_entrega', $input)) {
                $this->aplicarFrete($venda, $tipo, $input['frete'] ?? null);
            }

            $venda->total = $this->totalComFrete($venda);
            $venda->save();
            $this->assertRecebimentoFecha($venda);

            return $this->load($venda->id);
        });
    }

    public function confirmar(Venda $venda, User $user): Venda
    {
        if ($venda->status !== 'RASCUNHO') {
            throw ValidationException::withMessages([
                'venda' => 'Só rascunho pode ser confirmado.',
            ]);
        }

        return DB::transaction(function () use ($venda, $user) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            $venda->load(['itens.volumesVinculo.volume']);

            if ($venda->itens->isEmpty()) {
                throw ValidationException::withMessages(['itens' => 'Informe ao menos um item.']);
            }

            if (($venda->tipo_entrega ?? Venda::ENTREGA_RETIRAR) === Venda::ENTREGA_TERCEIROS
                && ! $venda->temFreteTerceiros()) {
                throw ValidationException::withMessages([
                    'frete' => 'Entrega Terceiros exige frete (cotação SuperFrete, link do cliente ou valor manual) antes de confirmar.',
                ]);
            }

            if (! $this->checkout->aptaParaFaturarPorCobranca($venda)) {
                throw ValidationException::withMessages([
                    'cobranca' => 'Defina a cobrança: pague o Bolepix (PAGA) ou use “Seguir sem cobrança” (DISPENSADA) antes de Confirmar venda.',
                ]);
            }

            $this->conciliacao->reservaDaVenda($venda);

            $itens = $venda->itens->map(fn (VendaItem $i) => [
                'produto_id' => (int) $i->produto_id,
                'qtde' => (string) $i->qtde,
                'preco_unitario' => (string) $i->preco_unitario,
            ])->all();
            $this->assertSaldoDisponivel($itens, lock: true);

            $volsReservar = [];
            foreach ($venda->itens as $item) {
                foreach ($item->volumesVinculo as $link) {
                    $vol = $link->volume;
                    if (! $vol) {
                        throw ValidationException::withMessages([
                            'itens' => 'Rolo vinculado ausente — reedite a venda.',
                        ]);
                    }
                    if ($vol->status !== 'DISPONIVEL') {
                        throw ValidationException::withMessages([
                            'itens' => "Rolo {$vol->codigo} não está mais disponível.",
                        ]);
                    }
                    $volsReservar[] = $vol;
                }
            }
            if ($volsReservar !== []) {
                $this->volumes->reservar($volsReservar);
            }

            $venda->status = 'CONFIRMADA';
            $venda->confirmado_em = now();
            $venda->confirmado_by = $user->id;
            $venda->save();

            return $this->load($venda->id);
        });
    }

    public function cancelar(Venda $venda, User $user): Venda
    {
        if (! in_array($venda->status, ['RASCUNHO', 'CONFIRMADA'], true)) {
            throw ValidationException::withMessages([
                'venda' => 'Venda não pode ser cancelada neste status (use estorno após faturar).',
            ]);
        }

        return DB::transaction(function () use ($venda, $user) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            $venda->load('itens.volumesVinculo');
            $itemIds = [];
            $ids = [];
            foreach ($venda->itens as $item) {
                $itemIds[] = (int) $item->id;
                foreach ($item->volumesVinculo as $link) {
                    $ids[] = (int) $link->estoque_volume_id;
                }
            }
            // Libera status do rolo e remove o vínculo de picking.
            // Unique em estoque_volume_id = ocupação atual; venda CANCELADA não pode reter o rolo.
            $this->volumes->liberarPorIds($ids);
            if ($itemIds !== []) {
                VendaItemVolume::query()->whereIn('venda_item_id', $itemIds)->delete();
            }

            $this->conciliacao->soltarReserva((int) $venda->id);

            $venda->status = 'CANCELADA';
            $venda->cancelado_em = now();
            $venda->cancelado_by = $user->id;
            $venda->save();

            return $this->load($venda->id);
        });
    }

    public function obter(int $id): Venda
    {
        return $this->load($id);
    }

    /**
     * @param  array{q?: ?string, de?: ?string, ate?: ?string, status?: ?string, cobranca?: ?string}  $filtros
     * @return array{items: list<Venda>, meta: array{page: int, per_page: int, total: int, last_page: int}, resumo: array{total_geral: int, qtd: int, em_aberto: int, nf_pendente: int, total: string, total_cancelado: string}}
     */
    public function listar(int $page = 1, int $perPage = 50, array $filtros = []): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $base = $this->consultaLista($filtros);
        $p = (clone $base)
            ->with([
                'cliente:id,codigo,nome,documento',
                'itens.produto:id,codigo,descricao,unidade_interna,modelo_id',
                'itens.produto.modelo:id,codigo,nome',
                'itens.volumesVinculo.volume.modelo:id,codigo,nome',
                'faturamento.dfs:id,faturamento_id,codigo,status',
                'recebimentos.conta:id,nome',
            ])
            ->orderByDesc('vendas.id')
            ->paginate($perPage, ['vendas.*'], 'page', $page);

        return [
            'items' => array_values($p->items()),
            'meta' => \App\Support\Paginacao::meta($p),
            'resumo' => $this->resumoLista($base),
        ];
    }

    /**
     * @param  array{q?: ?string, de?: ?string, ate?: ?string, status?: ?string, cobranca?: ?string}  $filtros
     * @return Builder<Venda>
     */
    private function consultaLista(array $filtros): Builder
    {
        $q = Venda::query();

        $status = strtoupper(trim((string) ($filtros['status'] ?? '')));
        match ($status) {
            'RASCUNHO', 'CONFIRMADA', 'CANCELADA' => $q->where('vendas.status', $status),
            'FATURADA_NF_OK' => $this->whereNfStatus($q, ['AUTORIZADO']),
            'FATURADA_NF_REJEITADA' => $this->whereNfStatus($q, ['REJEITADO']),
            'FATURADA_NF_CANCELADA' => $this->whereNfStatus($q, ['CANCELADO']),
            'FATURADA_NF_ERRO' => $this->whereNfStatus($q, ['ERRO']),
            'FATURADA_NF_PENDENTE' => $this->whereNfPendente($q),
            default => null,
        };

        $cobranca = strtoupper(trim((string) ($filtros['cobranca'] ?? '')));
        if (in_array($cobranca, ['PENDENTE', 'PAGA', 'DISPENSADA'], true)) {
            $q->where('vendas.cobranca_status', $cobranca);
        } elseif ($cobranca === 'NENHUMA') {
            $q->where(function (Builder $w) {
                $w->whereNull('vendas.cobranca_status')
                    ->orWhere('vendas.cobranca_status', '')
                    ->orWhere('vendas.cobranca_status', 'NENHUMA');
            });
        }

        [$inicio, $fim] = $this->intervaloCriacaoUtc(
            isset($filtros['de']) ? (string) $filtros['de'] : null,
            isset($filtros['ate']) ? (string) $filtros['ate'] : null,
        );
        if ($inicio !== null) {
            $q->where('vendas.created_at', '>=', $inicio);
        }
        if ($fim !== null) {
            $q->where('vendas.created_at', '<=', $fim);
        }

        $busca = trim((string) ($filtros['q'] ?? ''));
        if ($busca !== '') {
            $like = '%'.addcslashes($busca, '%_\\').'%';
            $q->where(function (Builder $w) use ($like) {
                $w->where('vendas.codigo', 'like', $like)
                    ->orWhereHas('cliente', function (Builder $c) use ($like) {
                        $c->where('nome', 'like', $like)->orWhere('documento', 'like', $like);
                    });
            });
        }

        return $q;
    }

    /**
     * @param  Builder<Venda>  $base
     * @return array{total_geral: int, qtd: int, em_aberto: int, nf_pendente: int, total: string, total_cancelado: string}
     */
    private function resumoLista(Builder $base): array
    {
        $filtrado = clone $base;
        $pendente = clone $filtrado;
        $this->whereNfPendente($pendente);

        return [
            'total_geral' => Venda::query()->count(),
            'qtd' => (clone $filtrado)->count(),
            'em_aberto' => (clone $filtrado)->whereIn('vendas.status', ['RASCUNHO', 'CONFIRMADA'])->count(),
            'nf_pendente' => $pendente->count(),
            'total' => $this->dinheiro((clone $filtrado)->where('vendas.status', '!=', 'CANCELADA')->sum('vendas.total')),
            'total_cancelado' => $this->dinheiro((clone $filtrado)->where('vendas.status', 'CANCELADA')->sum('vendas.total')),
        ];
    }

    /**
     * NF do último faturamento da venda — o mesmo recorte da lista.
     *
     * @param  Builder<Venda>  $q
     * @param  list<string>  $statuses
     */
    private function whereNfStatus(Builder $q, array $statuses): void
    {
        $q->where('vendas.status', 'FATURADA')
            ->whereHas('faturamento.dfs', fn (Builder $d) => $d->whereIn('status', $statuses));
    }

    /** @param  Builder<Venda>  $q */
    private function whereNfPendente(Builder $q): void
    {
        $q->where('vendas.status', 'FATURADA')
            ->where(function (Builder $w) {
                $w->whereDoesntHave('faturamento')
                    ->orWhereHas('faturamento', function (Builder $f) {
                        $f->whereDoesntHave('dfs')
                            ->orWhereHas('dfs', function (Builder $d) {
                                $d->whereIn('status', ['PLANEJADO', 'PROCESSANDO'])
                                    ->orWhereNull('status')
                                    ->orWhere('status', '');
                            });
                    });
            });
    }

    /** @return array{0: ?string, 1: ?string} */
    private function intervaloCriacaoUtc(?string $de, ?string $ate): array
    {
        $de = is_string($de) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $de) === 1 ? $de : null;
        $ate = is_string($ate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ate) === 1 ? $ate : null;

        return [
            $de ? Carbon::parse($de, 'America/Sao_Paulo')->startOfDay()->utc()->format('Y-m-d H:i:s') : null,
            $ate ? Carbon::parse($ate, 'America/Sao_Paulo')->endOfDay()->utc()->format('Y-m-d H:i:s') : null,
        ];
    }

    private function dinheiro(mixed $valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }

    /**
     * IDs de volumes ligados à venda (para baixa/estorno NF).
     *
     * @return list<int>
     */
    public function volumeIdsDaVenda(Venda $venda): array
    {
        $venda->loadMissing('itens.volumesVinculo');
        $ids = [];
        foreach ($venda->itens as $item) {
            foreach ($item->volumesVinculo as $link) {
                $ids[] = (int) $link->estoque_volume_id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function load(int $id): Venda
    {
        return Venda::query()
            ->with([
                'cliente:id,codigo,nome,documento,papel',
                'itens.produto:id,codigo,descricao,unidade_interna,estoqueavel,modelo_id',
                'itens.produto.modelo:id,codigo,nome',
                'itens.volumesVinculo.volume.modelo:id,codigo,nome',
                'faturamento.dfs:id,faturamento_id,codigo,status',
                'recebimentos.conta:id,nome',
            ])
            ->findOrFail($id);
    }

    private function assertCliente(int $parceiroId): Parceiro
    {
        $par = Parceiro::query()->findOrFail($parceiroId);
        if (! in_array($par->papel, ['CLIENTE', 'AMBOS'], true)) {
            throw ValidationException::withMessages([
                'parceiro_id' => 'Parceiro deve ter papel CLIENTE ou AMBOS.',
            ]);
        }
        if (! $par->ativo) {
            throw ValidationException::withMessages(['parceiro_id' => 'Cliente inativo.']);
        }

        return $par;
    }

    /**
     * @param  list<array{produto_id: int, qtde?: mixed, preco_unitario: mixed, volume_ids?: list<int>}>  $raw
     * @return list<array{produto_id: int, qtde: string, preco_unitario: string, total: string, volume_ids: list<int>, volumes: list<EstoqueVolume>}>
     */
    private function normalizeItens(array $raw, ?int $excetoVendaId = null): array
    {
        if ($raw === []) {
            throw ValidationException::withMessages(['itens' => 'Informe ao menos um item.']);
        }

        $out = [];
        $seenVol = [];
        foreach ($raw as $idx => $row) {
            $pid = (int) ($row['produto_id'] ?? 0);
            if ($pid <= 0) {
                throw ValidationException::withMessages(["itens.$idx.produto_id" => 'Produto obrigatório.']);
            }
            // Mesmo SKU em várias linhas é válido quando há modelos distintos
            // (ADR_016 · eco comercial; saldo continua agregado por produto).

            $produto = Produto::query()->find($pid);
            if (! $produto || ! $produto->ativo) {
                throw ValidationException::withMessages(["itens.$idx.produto_id" => 'Produto inválido.']);
            }
            if (! $produto->estoqueavel) {
                throw ValidationException::withMessages([
                    "itens.$idx.produto_id" => 'Produto não estoqueável — use outro trilho.',
                ]);
            }

            $volumeIds = array_values(array_unique(array_map(
                'intval',
                is_array($row['volume_ids'] ?? null) ? $row['volume_ids'] : []
            )));
            $vols = [];
            if ($volumeIds !== []) {
                foreach ($volumeIds as $vid) {
                    if (isset($seenVol[$vid])) {
                        throw ValidationException::withMessages([
                            "itens.$idx.volume_ids" => 'Rolo repetido em mais de uma linha.',
                        ]);
                    }
                    $seenVol[$vid] = true;
                }
                $vols = $this->volumes->carregarDisponiveisDoProduto(
                    $pid,
                    $volumeIds,
                    $idx,
                    $excetoVendaId,
                );
                $somaVol = '0';
                foreach ($vols as $v) {
                    $somaVol = bcadd($somaVol, (string) $v->qtde, 6);
                }
                $qtdeInformada = isset($row['qtde']) && $row['qtde'] !== '' && $row['qtde'] !== null
                    ? $this->dec((string) $row['qtde'])
                    : null;
                if ($qtdeInformada !== null && bccomp($qtdeInformada, $somaVol, 6) !== 0) {
                    throw ValidationException::withMessages([
                        "itens.$idx.qtde" => "Qtde ({$qtdeInformada}) deve igualar a soma dos rolos ({$somaVol}).",
                    ]);
                }
                $qtde = $somaVol;
            } else {
                $qtde = $this->dec((string) ($row['qtde'] ?? '0'));
            }

            $preco = $this->dec((string) ($row['preco_unitario'] ?? '0'));
            if (bccomp($qtde, '0', 6) <= 0) {
                throw ValidationException::withMessages(["itens.$idx.qtde" => 'Quantidade deve ser positiva.']);
            }
            if (bccomp($preco, '0', 6) < 0) {
                throw ValidationException::withMessages(["itens.$idx.preco_unitario" => 'Preço inválido.']);
            }

            $line = bcmul($qtde, $preco, 6);
            $out[] = [
                'produto_id' => $pid,
                'qtde' => $qtde,
                'preco_unitario' => $preco,
                'total' => bcadd($line, '0', 2),
                'volume_ids' => $volumeIds,
                'volumes' => $vols,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{produto_id: int, qtde: string, preco_unitario?: string}>  $itens
     */
    private function assertSaldoDisponivel(array $itens, bool $lock = false): void
    {
        $needed = [];
        foreach ($itens as $row) {
            $pid = (int) $row['produto_id'];
            $needed[$pid] = isset($needed[$pid])
                ? bcadd($needed[$pid], (string) $row['qtde'], 6)
                : (string) $row['qtde'];
        }

        foreach ($needed as $pid => $qtde) {
            $query = EstoqueSaldo::query()->where('produto_id', $pid);
            $saldo = $lock ? $query->lockForUpdate()->first() : $query->first();
            $disp = $saldo ? (string) $saldo->qtde : '0';
            if (bccomp($qtde, $disp, 6) > 0) {
                $produto = Produto::query()->find($pid);
                $sku = $produto?->codigo ?? (string) $pid;
                throw ValidationException::withMessages([
                    'itens' => "Quantidade acima do saldo para {$sku} (pedido {$qtde}, disponível {$disp}). Confirmação não reserva estoque — baixa só na NF-e oficial.",
                ]);
            }
        }
    }

    /**
     * @param  list<array{produto_id: int, qtde: string, preco_unitario: string, total: string, volume_ids?: list<int>, volumes?: list<EstoqueVolume>}>  $itens
     */
    private function replaceItens(Venda $venda, array $itens): void
    {
        $oldIds = VendaItem::query()->where('venda_id', $venda->id)->pluck('id');
        if ($oldIds->isNotEmpty()) {
            $volIds = VendaItemVolume::query()->whereIn('venda_item_id', $oldIds)->pluck('estoque_volume_id')->all();
            $this->volumes->liberarPorIds($volIds);
            VendaItemVolume::query()->whereIn('venda_item_id', $oldIds)->delete();
            VendaItem::query()->where('venda_id', $venda->id)->delete();
        }

        $n = 1;
        foreach ($itens as $row) {
            $item = VendaItem::query()->create([
                'venda_id' => $venda->id,
                'n_item' => $n++,
                'produto_id' => $row['produto_id'],
                'qtde' => $row['qtde'],
                'preco_unitario' => $row['preco_unitario'],
                'total' => $row['total'],
            ]);
            foreach ($row['volumes'] ?? [] as $vol) {
                VendaItemVolume::query()->create([
                    'venda_item_id' => $item->id,
                    'estoque_volume_id' => $vol->id,
                    'qtde' => (string) $vol->qtde,
                ]);
            }
        }
    }

    private function sugerirCaixasSeVazio(Venda $venda): void
    {
        if ($venda->n_caixas !== null && (int) $venda->n_caixas > 0) {
            return;
        }
        $venda->load('itens.volumesVinculo');
        $nRolos = 0;
        foreach ($venda->itens as $item) {
            $nRolos += $item->volumesVinculo->count();
        }
        if ($nRolos <= 0) {
            return;
        }
        $porCaixa = (int) ($venda->rolos_por_caixa ?: 0);
        if ($porCaixa < 1) {
            $porCaixa = 10;
            $venda->rolos_por_caixa = $porCaixa;
        }
        $venda->n_caixas = (int) ceil($nRolos / $porCaixa);
        if (! $venda->especie_volume) {
            $venda->especie_volume = 'CAIXA';
        }
    }

    private function sumItens(Venda $venda): string
    {
        $sum = '0.00';
        foreach (VendaItem::query()->where('venda_id', $venda->id)->get() as $item) {
            $sum = bcadd($sum, (string) $item->total, 2);
        }

        return $sum;
    }

    private function totalComFrete(Venda $venda): string
    {
        $venda->unsetRelation('itens');
        $total = $venda->totalComAjuste();
        if (bccomp($total, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'ajuste' => 'O total da venda precisa continuar maior que zero.',
            ]);
        }

        return $total;
    }

    private function normalizarAjuste(mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '0.00';
        }
        if (! is_numeric($valor)) {
            throw ValidationException::withMessages([
                'ajuste' => 'Informe o ajuste em reais, com até dois centavos.',
            ]);
        }
        $ajuste = number_format((float) $valor, 2, '.', '');
        $abs = str_starts_with($ajuste, '-') ? substr($ajuste, 1) : $ajuste;
        if (bccomp($abs, Venda::AJUSTE_LIMITE, 2) > 0) {
            throw ValidationException::withMessages([
                'ajuste' => 'O ajuste da venda fica entre -0,99 e 0,99.',
            ]);
        }

        return $ajuste;
    }

    private function assertRecebimentoFecha(Venda $venda): void
    {
        $venda->loadMissing('recebimentos');
        if ($venda->recebimentos->isEmpty()) {
            return;
        }
        $soma = '0.00';
        foreach ($venda->recebimentos as $mov) {
            $soma = bcadd($soma, (string) $mov->valor, 2);
        }
        if (bccomp($soma, (string) $venda->total, 2) !== 0) {
            throw ValidationException::withMessages([
                'ajuste' => 'O total da venda precisa fechar com o recebimento do extrato.',
            ]);
        }
    }

    private function normalizeTipoEntrega(mixed $v): string
    {
        $s = strtoupper(trim((string) ($v ?: Venda::ENTREGA_RETIRAR)));
        if (! in_array($s, Venda::TIPOS_ENTREGA, true)) {
            throw ValidationException::withMessages([
                'tipo_entrega' => 'Use RETIRAR, PROPRIA ou TERCEIROS.',
            ]);
        }

        return $s;
    }

    /** @return array<string, mixed>|null */
    private function snapshotEntrega(Parceiro $cliente, string $tipo, mixed $id): ?array
    {
        if ($tipo === Venda::ENTREGA_RETIRAR || empty($id)) {
            return null;
        }

        return $this->enderecosEntrega->doCliente($cliente, (int) $id)->snapshot();
    }

    /**
     * @param  array<string, mixed>|null  $frete
     */
    private function aplicarFrete(Venda $venda, string $tipo, ?array $frete): void
    {
        if ($tipo !== Venda::ENTREGA_TERCEIROS) {
            $this->limparSnapshotFrete($venda);

            return;
        }

        if ($frete === null) {
            // Rascunho pode ficar sem frete (link público SuperFrete). Confirmar valida.
            // Preserva snapshot já fechado (cotado ou manual).
            if ($venda->temFreteTerceiros()
                && (
                    (int) ($venda->frete_servico_id ?? 0) >= 1
                    || $venda->freteManual()
                )) {
                return;
            }
            $this->limparSnapshotFrete($venda);

            return;
        }

        $origem = $this->normalizeFreteOrigem($frete['origem'] ?? null);
        if ($origem === Venda::FRETE_MANUAL) {
            $this->aplicarFreteManual($venda, $frete);

            return;
        }

        $this->aplicarFreteSuperFrete($venda, $frete);
    }

    /**
     * @param  array<string, mixed>  $frete
     */
    private function aplicarFreteSuperFrete(Venda $venda, array $frete): void
    {
        $servicoId = (int) ($frete['servico_id'] ?? 0);
        $preco = $this->dec((string) ($frete['preco'] ?? '0'));
        if ($servicoId < 1 || bccomp($preco, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'frete' => 'Selecione uma opção de frete válida.',
            ]);
        }

        $caixa = is_array($frete['caixa'] ?? null) ? $frete['caixa'] : [];
        $venda->frete_origem = Venda::FRETE_SUPERFRETE;
        $venda->frete_valor = number_format((float) $preco, 2, '.', '');
        $venda->frete_servico_id = $servicoId;
        $venda->frete_servico_nome = $this->nullIfEmpty($frete['servico_nome'] ?? null);
        $venda->frete_transportadora = $this->nullIfEmpty($frete['transportadora'] ?? null);
        $venda->frete_transportador_parceiro_id = null;
        $venda->frete_transportador_cnpj = null;
        $venda->frete_prazo_dias = isset($frete['prazo_dias']) ? max(0, (int) $frete['prazo_dias']) : null;
        $venda->frete_altura = isset($caixa['altura']) ? (float) $caixa['altura'] : null;
        $venda->frete_largura = isset($caixa['largura']) ? (float) $caixa['largura'] : null;
        $venda->frete_comprimento = isset($caixa['comprimento']) ? (float) $caixa['comprimento'] : null;
        $venda->frete_peso_kg = isset($caixa['peso_kg']) ? (float) $caixa['peso_kg'] : null;
        $venda->frete_cotacao_json = $frete;
    }

    /**
     * Frete informado no ERP: valor + transportador (fornecedor), sem cotação/etiqueta.
     *
     * @param  array<string, mixed>  $frete
     */
    private function aplicarFreteManual(Venda $venda, array $frete): void
    {
        $preco = $this->dec((string) ($frete['preco'] ?? '0'));
        if (bccomp($preco, '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'frete.preco' => 'Informe o valor do frete (maior que zero).',
            ]);
        }

        $parceiroId = isset($frete['transportador_parceiro_id'])
            ? (int) $frete['transportador_parceiro_id']
            : 0;
        $cnpjIn = Cnpj::onlyDigits((string) ($frete['transportador_cnpj'] ?? ''));
        $nomeIn = trim((string) ($frete['transportadora'] ?? ''));

        $parceiro = null;
        if ($parceiroId > 0) {
            $parceiro = Parceiro::query()
                ->where('id', $parceiroId)
                ->whereIn('papel', ['FORNECEDOR', 'AMBOS'])
                ->where('ativo', true)
                ->first();
            if (! $parceiro) {
                throw ValidationException::withMessages([
                    'frete.transportador_parceiro_id' => 'Transportador/fornecedor inválido.',
                ]);
            }
        }

        $cnpj = $parceiro
            ? Cnpj::onlyDigits((string) $parceiro->documento)
            : $cnpjIn;
        $nome = $parceiro
            ? trim((string) $parceiro->nome)
            : $nomeIn;

        if (strlen($cnpj) !== 14 || ! Cnpj::isValid($cnpj)) {
            throw ValidationException::withMessages([
                'frete.transportador_cnpj' => strlen($cnpj) === 11
                    ? 'Transportador deve ser CNPJ (14 dígitos) — CPF não entra no bloco transporta da NF-e.'
                    : 'CNPJ do transportador é obrigatório e deve ser válido.',
            ]);
        }
        if ($nome === '') {
            throw ValidationException::withMessages([
                'frete.transportadora' => 'Informe a razão social do transportador.',
            ]);
        }

        $venda->frete_origem = Venda::FRETE_MANUAL;
        $venda->frete_valor = number_format((float) $preco, 2, '.', '');
        $venda->frete_servico_id = null;
        $venda->frete_servico_nome = null;
        $venda->frete_transportadora = mb_substr($nome, 0, 100);
        $venda->frete_transportador_parceiro_id = $parceiro?->id;
        $venda->frete_transportador_cnpj = $cnpj;
        $venda->frete_prazo_dias = isset($frete['prazo_dias']) ? max(0, (int) $frete['prazo_dias']) : null;
        $venda->frete_altura = null;
        $venda->frete_largura = null;
        $venda->frete_comprimento = null;
        $venda->frete_peso_kg = null;
        $venda->frete_cotacao_json = [
            'origem' => Venda::FRETE_MANUAL,
            'preco' => $venda->frete_valor,
            'transportadora' => $venda->frete_transportadora,
            'transportador_parceiro_id' => $venda->frete_transportador_parceiro_id,
            'transportador_cnpj' => $cnpj,
        ];
    }

    private function limparSnapshotFrete(Venda $venda): void
    {
        $venda->frete_valor = '0.00';
        $venda->frete_origem = null;
        $venda->frete_servico_id = null;
        $venda->frete_servico_nome = null;
        $venda->frete_transportadora = null;
        $venda->frete_transportador_parceiro_id = null;
        $venda->frete_transportador_cnpj = null;
        $venda->frete_prazo_dias = null;
        $venda->frete_altura = null;
        $venda->frete_largura = null;
        $venda->frete_comprimento = null;
        $venda->frete_peso_kg = null;
        $venda->frete_cotacao_json = null;
        // Mantém etiqueta já emitida (histórico).
    }

    private function normalizeFreteOrigem(mixed $v): string
    {
        $s = strtoupper(trim((string) ($v ?: Venda::FRETE_SUPERFRETE)));
        if (! in_array($s, Venda::FRETE_ORIGENS, true)) {
            throw ValidationException::withMessages([
                'frete.origem' => 'Use SUPERFRETE ou MANUAL.',
            ]);
        }

        return $s;
    }

    private function nextCodigo(): string
    {
        return \App\Support\CodigoSequencia::next(
            'venda',
            'VEN-',
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo('vendas'),
        );
    }

    private function dec(string $v): string
    {
        $v = str_replace(',', '.', trim($v));
        if ($v === '' || ! is_numeric($v)) {
            return '0';
        }

        return bcadd($v, '0', 6);
    }

    private function intOrNull(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }

        return max(0, (int) $v);
    }

    private function nullIfEmpty(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }
}

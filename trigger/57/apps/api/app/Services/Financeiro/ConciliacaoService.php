<?php

namespace App\Services\Financeiro;

use App\Models\Faturamento;
use App\Models\FinanceiroConciliacao;
use App\Models\FinanceiroMovimento;
use App\Models\FinanceiroNatureza;
use App\Models\Parceiro;
use App\Models\Titulo;
use App\Models\User;
use App\Models\Venda;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Checkout\CheckoutLinkService;
use App\Support\ExtratoContraparte;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Vínculo entre extrato bancário e títulos (ADR-023).
 * Aceita 1 movimento → N títulos ou N movimentos → 1 título, sempre com soma exata.
 * Conta a receber pode fechar pelo líquido (entrada − devolução).
 */
final class ConciliacaoService
{
    private const JANELA_DATA = 5;

    private const JANELA_PARCEIRO = 90;

    private const LIMITE_CANDIDATOS = 40;

    public function __construct(
        private readonly AuditoriaService $auditoria,
        private readonly CheckoutLinkService $checkout,
    ) {}

    /**
     * Títulos ainda sem vínculo, carregados uma vez por listagem.
     *
     * @return Collection<int, Titulo>
     */
    public function titulosLivres(?string $tipo = null): Collection
    {
        $q = Titulo::query()
            ->with([
                'cliente:id,codigo,nome,nome_fantasia,documento',
                'faturamento:id,codigo,venda_id',
                'faturamento.venda:id,cobranca_txid,cobranca_codigo_solicitacao',
                'faturamento.dfs:id,faturamento_id,numero,status',
                'documentoEntrada:id,numero',
                'nfseTomada:id,numero',
            ])
            ->whereIn('status', ['ABERTO', 'BAIXADO'])
            ->whereDoesntHave('conciliacoes');
        if ($tipo === 'PAGAR') {
            $q->where('tipo', 'PAGAR');
        } elseif ($tipo === 'RECEBER') {
            $q->where(fn ($w) => $w->where('tipo', 'RECEBER')->orWhereNull('tipo'));
        }

        return $q->orderByDesc('vencimento')->orderByDesc('id')->get();
    }

    /**
     * @param  Collection<int, Titulo>|null  $livres
     * @param  Collection<int, FinanceiroMovimento>|null  $pendentes
     * @return list<array<string, mixed>>
     */
    public function sugestoes(FinanceiroMovimento $mov, ?Collection $livres = null, ?Collection $pendentes = null): array
    {
        if ($mov->status !== 'PENDENTE' || $mov->venda_id) {
            return [];
        }
        $tipo = $this->tipoDoMovimento($mov);
        $valor = $this->abs($mov->valor);
        $livres ??= $this->titulosLivres($tipo);
        $desc = mb_strtoupper((string) $mov->descricao);

        $out = [];
        foreach ($livres as $t) {
            if ($this->tipoDoTitulo($t) !== $tipo) {
                continue;
            }
            $dias = $this->distanciaDias($mov, $t);
            $cmp = bccomp((string) $t->valor, $valor, 2);
            if ($cmp < 0) {
                continue;
            }

            if ($cmp > 0) {
                $grupo = $pendentes !== null && $dias <= self::JANELA_PARCEIRO
                    ? $this->grupoDoDia($mov, $t, $pendentes)
                    : null;
                if ($grupo !== null) {
                    $out[] = $this->sugestaoOut($t, 'soma de lançamentos do dia', 1, $dias, $grupo);
                }

                continue;
            }

            $venda = $t->faturamento?->venda;
            $txid = (string) ($venda?->cobranca_txid ?? '');
            $cod = (string) ($venda?->cobranca_codigo_solicitacao ?? '');
            if (($txid !== '' && str_contains($desc, mb_strtoupper($txid)))
                || ($cod !== '' && str_contains($desc, mb_strtoupper($cod)))) {
                $out[] = $this->sugestaoOut($t, 'cobrança Inter', 0, $dias);

                continue;
            }

            $par = $dias <= self::JANELA_PARCEIRO ? ExtratoContraparte::corresponde($mov->descricao, $t->cliente) : null;
            if ($par !== null) {
                $out[] = $this->sugestaoOut($t, $par === 'documento' ? 'valor e CPF/CNPJ' : 'valor e nome', 1, $dias);
            } elseif ($dias <= self::JANELA_DATA) {
                $out[] = $this->sugestaoOut($t, 'valor e data', 2, $dias);
            }
        }

        usort($out, fn ($a, $b) => [$a['_p'], $a['_d']] <=> [$b['_p'], $b['_d']]);

        return array_map(fn ($s) => array_diff_key($s, ['_p' => 1, '_d' => 1]), array_slice($out, 0, 8));
    }

    /**
     * Busca manual de títulos para um lançamento, sem limite de data.
     *
     * @return list<array<string, mixed>>
     */
    public function candidatosTitulos(FinanceiroMovimento $mov, ?string $busca = null): array
    {
        $valor = $this->abs($mov->valor);
        $termo = ExtratoContraparte::normalizar($busca);
        $rows = [];
        foreach ($this->titulosLivres($this->tipoDoMovimento($mov)) as $t) {
            $nota = $this->notaDoTitulo($t);
            if ($termo !== '') {
                $alvo = ExtratoContraparte::normalizar(implode(' ', [
                    $t->codigo, $t->cliente?->nome, $t->cliente?->documento, $t->descricao,
                    $t->faturamento?->codigo, $nota !== null ? 'NF '.$nota.' NF'.$nota : '', (string) $t->valor,
                ]));
                if (! str_contains($alvo, $termo)) {
                    continue;
                }
            }
            $par = ExtratoContraparte::corresponde($mov->descricao, $t->cliente);
            $exato = bccomp((string) $t->valor, $valor, 2) === 0;
            $rows[] = [
                'titulo_id' => $t->id,
                'codigo' => $t->codigo,
                'tipo' => $this->tipoDoTitulo($t),
                'parceiro' => $t->cliente?->nome,
                'descricao' => $t->descricao,
                'faturamento' => $t->faturamento?->codigo,
                'nota' => $nota,
                'valor' => (string) $t->valor,
                'status' => $t->status,
                'vencimento' => $t->vencimento?->toDateString(),
                'motivo' => $this->motivo($par, $exato),
                '_ordem' => [$par !== null && $exato ? 0 : ($exato ? 1 : ($par !== null ? 2 : 3)), $this->distanciaDias($mov, $t)],
            ];
        }

        return $this->ordenar($rows);
    }

    /**
     * Lançamentos pendentes que podem quitar um valor de um parceiro.
     *
     * @return list<array<string, mixed>>
     */
    public function candidatosMovimentos(
        string $tipo,
        string $valor,
        ?Parceiro $parceiro,
        ?string $referencia = null,
        ?string $busca = null,
        ?int $vendaId = null,
    ): array {
        $valor = number_format((float) $valor, 2, '.', '');
        $ref = $referencia ? Carbon::parse($referencia) : now();
        $termo = ExtratoContraparte::normalizar($busca);

        $incluirDevolucao = $tipo === 'RECEBER';
        $movs = FinanceiroMovimento::query()
            ->with('conta:id,nome')
            ->where('status', 'PENDENTE')
            ->where(function ($q) use ($tipo, $incluirDevolucao) {
                if ($tipo === 'PAGAR') {
                    $q->where('valor', '<', 0);
                } elseif ($incluirDevolucao) {
                    $q->where('valor', '!=', 0);
                } else {
                    $q->where('valor', '>', 0);
                }
            })
            ->where(function ($q) use ($vendaId) {
                $q->whereNull('venda_id');
                if ($vendaId) {
                    $q->orWhere('venda_id', $vendaId);
                }
            })
            ->orderByDesc('data')
            ->orderByDesc('id')
            ->limit(2000)
            ->get();

        $rows = [];
        foreach ($movs as $m) {
            $reservado = $vendaId !== null && (int) $m->venda_id === $vendaId;
            $saida = bccomp((string) $m->valor, '0', 2) < 0;
            if ($termo !== '' && ! $reservado) {
                $alvo = ExtratoContraparte::normalizar($m->descricao.' '.$m->conta?->nome.' '.$this->abs($m->valor).' '.$m->data->format('d/m/Y'));
                if (! str_contains($alvo, $termo)) {
                    continue;
                }
            }
            $par = ExtratoContraparte::corresponde($m->descricao, $parceiro);
            if ($incluirDevolucao && $saida && ! $reservado && $par === null && $termo === '') {
                continue;
            }
            $exato = bccomp($this->abs($m->valor), $valor, 2) === 0;
            $dias = (int) abs($m->data->diffInDays($ref->copy()->startOfDay()));
            $rows[] = $this->movimentoResumo($m) + [
                'motivo' => $incluirDevolucao && $saida
                    ? trim('devolução'.($this->motivo($par, $exato) ? ' · '.$this->motivo($par, $exato) : ''))
                    : $this->motivo($par, $exato),
                '_ordem' => [$reservado ? -1 : ($par !== null && $exato ? 0 : ($par !== null ? 1 : ($exato ? 2 : ($saida ? 4 : 3)))), $dias],
            ];
        }

        return $this->ordenar($rows);
    }

    /** @return array<string, mixed> */
    public function movimentoResumo(FinanceiroMovimento $m): array
    {
        $assinado = number_format((float) $m->valor, 2, '.', '');

        return [
            'id' => $m->id,
            'conta' => $m->conta?->nome,
            'data' => $m->data?->toDateString(),
            'valor' => $this->abs($m->valor),
            'valor_assinado' => $assinado,
            'sentido' => bccomp($assinado, '0', 2) < 0 ? 'SAIDA' : 'ENTRADA',
            'descricao' => $m->descricao,
        ];
    }

    /**
     * @param  list<int>  $movimentoIds
     * @param  list<int>  $tituloIds
     * @return Collection<int, FinanceiroMovimento>
     */
    public function vincular(array $movimentoIds, array $tituloIds, User $user, ?int $naturezaId = null, ?int $vendaId = null): Collection
    {
        $movimentoIds = $this->ids($movimentoIds);
        $tituloIds = $this->ids($tituloIds);
        if ($movimentoIds === [] || $tituloIds === []) {
            throw ValidationException::withMessages(['titulos' => 'Escolha o lançamento do banco e o título.']);
        }
        if (count($movimentoIds) > 1 && count($tituloIds) > 1) {
            throw ValidationException::withMessages(['titulos' => 'Vincule um lançamento a vários títulos ou vários lançamentos a um título.']);
        }
        if ($naturezaId && ! FinanceiroNatureza::query()->where('id', $naturezaId)->where('ativo', true)->exists()) {
            throw ValidationException::withMessages(['natureza_id' => 'Natureza inválida.']);
        }

        return DB::transaction(function () use ($movimentoIds, $tituloIds, $user, $naturezaId, $vendaId) {
            $movs = FinanceiroMovimento::query()->whereIn('id', $movimentoIds)->orderBy('id')->lockForUpdate()->get();
            $titulos = Titulo::query()->whereIn('id', $tituloIds)->orderBy('id')->lockForUpdate()->get();
            if ($movs->count() !== count($movimentoIds) || $titulos->count() !== count($tituloIds)) {
                throw ValidationException::withMessages(['titulos' => 'Lançamento ou título não encontrado.']);
            }

            $tipo = $this->tipoDoMovimento($movs->first());
            $temEntrada = false;
            $temSaida = false;
            $somaAbs = '0.00';
            $somaLiq = '0.00';
            foreach ($movs as $m) {
                if ($m->status !== 'PENDENTE') {
                    throw ValidationException::withMessages(['movimento' => 'Movimento já conciliado ou ignorado.']);
                }
                if ($m->venda_id && (int) $m->venda_id !== $vendaId) {
                    throw ValidationException::withMessages(['movimento' => 'Este lançamento está reservado para uma venda.']);
                }
                if (bccomp((string) $m->valor, '0', 2) > 0) {
                    $temEntrada = true;
                } elseif (bccomp((string) $m->valor, '0', 2) < 0) {
                    $temSaida = true;
                }
                $somaAbs = bcadd($somaAbs, $this->abs($m->valor), 2);
                $somaLiq = bcadd($somaLiq, number_format((float) $m->valor, 2, '.', ''), 2);
            }
            $liquidoReceber = $temEntrada && $temSaida;
            if ($temSaida && ! $temEntrada && $titulos->contains(fn (Titulo $t) => $this->tipoDoTitulo($t) === 'RECEBER')) {
                throw ValidationException::withMessages(['movimento' => 'Marque a entrada do banco. A devolução sozinha não quita a conta a receber.']);
            }
            if (! $liquidoReceber && $movs->contains(fn (FinanceiroMovimento $m) => $this->tipoDoMovimento($m) !== $tipo)) {
                throw ValidationException::withMessages(['movimento' => 'Não misture entradas e saídas no mesmo vínculo.']);
            }
            if ($liquidoReceber && bccomp($somaLiq, '0.00', 2) <= 0) {
                throw ValidationException::withMessages(['movimento' => 'O recebimento líquido precisa continuar maior que zero.']);
            }
            $somaMovs = $liquidoReceber ? $somaLiq : $somaAbs;

            $somaTitulos = '0.00';
            foreach ($titulos as $t) {
                if (! in_array($t->status, ['ABERTO', 'BAIXADO'], true)) {
                    throw ValidationException::withMessages(['titulos' => 'Título inválido para conciliar.']);
                }
                if ($liquidoReceber) {
                    if ($this->tipoDoTitulo($t) !== 'RECEBER') {
                        throw ValidationException::withMessages(['titulos' => 'Recebimento com devolução só quita conta a receber.']);
                    }
                } elseif ($this->tipoDoTitulo($t) !== $tipo) {
                    throw ValidationException::withMessages([
                        'titulos' => $tipo === 'RECEBER'
                            ? 'Entrada no banco só pode ser vinculada a conta a receber.'
                            : 'Saída do banco só pode ser vinculada a conta a pagar.',
                    ]);
                }
                if (FinanceiroConciliacao::query()->where('titulo_id', $t->id)->exists()) {
                    throw ValidationException::withMessages(['titulos' => "{$t->codigo} já está vinculado ao extrato."]);
                }
                $somaTitulos = bcadd($somaTitulos, (string) $t->valor, 2);
            }

            if (bccomp($somaMovs, $somaTitulos, 2) !== 0) {
                throw ValidationException::withMessages([
                    'titulos' => 'Os valores não fecham: banco '.$this->brl($somaMovs).' e títulos '.$this->brl($somaTitulos).'.',
                ]);
            }

            $dataBanco = $movs->max(fn (FinanceiroMovimento $m) => $m->data->toDateString());
            $forma = $movs->every(fn (FinanceiroMovimento $m) => ExtratoContraparte::ehPix($m->descricao)) ? 'PIX' : 'BANCO';

            $baixados = [];
            foreach ($titulos as $t) {
                $baixou = $t->status === 'ABERTO';
                if ($baixou) {
                    $t->status = 'BAIXADO';
                    $t->baixado_em = Carbon::parse($dataBanco.' 12:00:00');
                    $t->baixa_origem = Titulo::BAIXA_CONCILIACAO;
                    $t->baixa_forma = $forma;
                    $t->saldo = '0';
                    $t->save();
                    $baixados[] = $t->codigo;
                }
                foreach ($movs as $m) {
                    FinanceiroConciliacao::query()->create([
                        'movimento_id' => $m->id,
                        'titulo_id' => $t->id,
                        'valor' => $movs->count() > 1
                            ? ($liquidoReceber ? number_format((float) $m->valor, 2, '.', '') : $this->abs($m->valor))
                            : $t->valor,
                        'baixou_titulo' => $baixou,
                    ]);
                }
            }

            $naturezaDoTitulo = $titulos->first(fn (Titulo $t) => $t->natureza_id)?->natureza_id;
            foreach ($movs as $m) {
                if ($naturezaId) {
                    $m->natureza_id = $naturezaId;
                } elseif ($naturezaDoTitulo && ! $m->natureza_id) {
                    $m->natureza_id = $naturezaDoTitulo;
                }
                $m->status = 'CONCILIADO';
                $m->venda_id = null;
                $m->save();

                $this->auditoria->registrar('financeiro.conciliar', $user, 'financeiro_movimento', $m->id,
                    after: ['status' => 'CONCILIADO', 'natureza_id' => $m->natureza_id],
                    meta: [
                        'titulos' => $titulos->pluck('codigo')->all(),
                        'movimentos' => $movimentoIds,
                        'baixados' => $baixados,
                        'valor' => $somaMovs,
                        'venda_id' => $vendaId,
                    ],
                );
            }

            return $movs;
        });
    }

    public function classificar(FinanceiroMovimento $mov, int $naturezaId, User $user): FinanceiroMovimento
    {
        if (! FinanceiroNatureza::query()->where('id', $naturezaId)->where('ativo', true)->exists()) {
            throw ValidationException::withMessages(['natureza_id' => 'Natureza inválida.']);
        }

        return DB::transaction(function () use ($mov, $naturezaId, $user) {
            $mov = $this->pendenteLivre($mov->id);
            $mov->natureza_id = $naturezaId;
            $mov->status = 'CONCILIADO';
            $mov->save();
            $this->auditoria->registrar('financeiro.classificar', $user, 'financeiro_movimento', $mov->id,
                after: ['status' => 'CONCILIADO', 'natureza_id' => $naturezaId]);

            return $mov;
        });
    }

    public function ignorar(FinanceiroMovimento $mov, ?User $user = null): FinanceiroMovimento
    {
        return DB::transaction(function () use ($mov, $user) {
            $mov = $this->pendenteLivre($mov->id);
            $mov->status = 'IGNORADO';
            $mov->save();
            $this->auditoria->registrar('financeiro.movimento_ignorar', $user, 'financeiro_movimento', $mov->id,
                after: ['status' => 'IGNORADO']);

            return $mov;
        });
    }

    public function desfazer(FinanceiroMovimento $mov, ?User $user = null): FinanceiroMovimento
    {
        return DB::transaction(function () use ($mov, $user) {
            $mov = FinanceiroMovimento::query()->where('id', $mov->id)->lockForUpdate()->firstOrFail();
            if (! in_array($mov->status, ['CONCILIADO', 'IGNORADO'], true)) {
                throw ValidationException::withMessages(['movimento' => 'Só lançamento conferido ou ignorado pode ser revertido.']);
            }

            $tituloIds = FinanceiroConciliacao::query()->where('movimento_id', $mov->id)->pluck('titulo_id')->all();
            $grupo = $this->liberar($tituloIds, [$mov->id], reabrir: true);

            $this->auditoria->registrar('financeiro.movimento_desfazer', $user, 'financeiro_movimento', $mov->id,
                before: ['status' => $mov->getOriginal('status'), 'natureza_id' => $mov->getOriginal('natureza_id')],
                after: ['status' => 'PENDENTE'],
                meta: $grupo,
            );

            return $mov->fresh(['conta', 'natureza', 'conciliacoes.titulo.cliente', 'conciliacoes.titulo.natureza']);
        });
    }

    /**
     * Estorno do FAT: desfaz os vínculos e mantém o recebimento reservado para a venda quando possível.
     */
    public function devolverParaVenda(Faturamento $fat, User $user): void
    {
        $tituloIds = Titulo::query()->where('faturamento_id', $fat->id)->pluck('id')->all();
        if ($tituloIds === [] || ! FinanceiroConciliacao::query()->whereIn('titulo_id', $tituloIds)->exists()) {
            return;
        }
        $grupo = $this->liberar($tituloIds, [], reabrir: true);

        $venda = Venda::query()->find($fat->venda_id);
        $movs = FinanceiroMovimento::query()->whereIn('id', $grupo['movimentos'])->get();
        $soma = $movs->reduce(fn (string $acc, FinanceiroMovimento $m) => bcadd($acc, (string) $m->valor, 2), '0.00');
        $reserva = $venda !== null
            && $venda->cobranca_status === CheckoutLinkService::STATUS_DISPENSADA
            && bccomp($soma, number_format((float) $venda->total, 2, '.', ''), 2) === 0;
        if ($reserva) {
            FinanceiroMovimento::query()->whereIn('id', $grupo['movimentos'])->update(['venda_id' => $venda->id]);
        }

        $this->auditoria->registrar('financeiro.vinculo_liberado', $user, 'faturamento', $fat->id,
            meta: $grupo + ['motivo' => 'Estorno '.$fat->codigo, 'reservado_venda' => $reserva]);
    }

    /**
     * Reserva recebimentos do extrato para a venda. Lista vazia remove a reserva.
     *
     * @param  list<int>  $movimentoIds
     */
    public function reservarParaVenda(Venda $venda, array $movimentoIds, User $user): void
    {
        $movimentoIds = $this->ids($movimentoIds);

        DB::transaction(function () use ($venda, $movimentoIds, $user) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            if (! in_array($venda->status, ['RASCUNHO', 'CONFIRMADA'], true)) {
                throw ValidationException::withMessages(['venda' => 'Só rascunho ou venda confirmada pode receber vínculo do extrato.']);
            }

            $antes = FinanceiroMovimento::query()->where('venda_id', $venda->id)->pluck('id')->all();
            $movs = FinanceiroMovimento::query()->whereIn('id', $movimentoIds)->orderBy('id')->lockForUpdate()->get();
            if ($movs->count() !== count($movimentoIds)) {
                throw ValidationException::withMessages(['recebimento' => 'Lançamento do banco não encontrado.']);
            }
            $temEntrada = false;
            $soma = '0.00';
            foreach ($movs as $m) {
                if ($m->status !== 'PENDENTE' || bccomp((string) $m->valor, '0', 2) === 0) {
                    throw ValidationException::withMessages(['recebimento' => 'Escolha lançamentos do banco que ainda estejam a conferir.']);
                }
                if ($m->venda_id && (int) $m->venda_id !== (int) $venda->id) {
                    throw ValidationException::withMessages(['recebimento' => 'Este lançamento já está reservado para outra venda.']);
                }
                if (bccomp((string) $m->valor, '0', 2) > 0) {
                    $temEntrada = true;
                }
                $soma = bcadd($soma, number_format((float) $m->valor, 2, '.', ''), 2);
            }
            if ($movimentoIds !== [] && ! $temEntrada) {
                throw ValidationException::withMessages(['recebimento' => 'Marque a entrada do banco. A devolução sozinha não quita a venda.']);
            }
            if ($movimentoIds !== [] && bccomp($soma, '0.00', 2) <= 0) {
                throw ValidationException::withMessages(['recebimento' => 'O recebimento líquido precisa continuar maior que zero.']);
            }

            if ($movimentoIds !== []) {
                $this->checkout->dispensarCobranca($venda);
            }
            FinanceiroMovimento::query()->where('venda_id', $venda->id)->update(['venda_id' => null]);
            if ($movimentoIds !== []) {
                FinanceiroMovimento::query()->whereIn('id', $movimentoIds)->update(['venda_id' => $venda->id]);
            }

            $this->auditoria->registrar('venda.recebimento_extrato', $user, 'venda', $venda->id,
                before: ['movimentos' => $antes], after: ['movimentos' => $movimentoIds]);
        });
    }

    public function soltarReserva(int $vendaId): void
    {
        FinanceiroMovimento::query()->where('venda_id', $vendaId)->update(['venda_id' => null]);
    }

    /** @return list<int> */
    public function reservaDaVenda(Venda $venda): array
    {
        $movs = FinanceiroMovimento::query()->where('venda_id', $venda->id)->orderBy('id')->get();
        if ($movs->isEmpty()) {
            return [];
        }
        $soma = $movs->reduce(fn (string $acc, FinanceiroMovimento $m) => bcadd($acc, (string) $m->valor, 2), '0.00');
        $total = number_format((float) $venda->total, 2, '.', '');
        $temEntrada = $movs->contains(fn (FinanceiroMovimento $m) => bccomp((string) $m->valor, '0', 2) > 0);
        if (! $temEntrada || bccomp($soma, '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'recebimento' => 'O recebimento do extrato precisa ter entrada e líquido maior que zero.',
            ]);
        }
        if (bccomp($soma, $total, 2) !== 0) {
            throw ValidationException::withMessages([
                'recebimento' => 'O recebimento líquido do extrato ('.$this->brl($soma).') difere do total da venda ('.$this->brl($total).'). Altere ou remova o recebimento.',
            ]);
        }

        return $movs->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Cliente provável de uma entrada do extrato. */
    public function clienteProvavel(FinanceiroMovimento $mov): ?Parceiro
    {
        $porNome = [];
        $clientes = Parceiro::query()
            ->whereIn('papel', ['CLIENTE', 'AMBOS'])
            ->where('ativo', true)
            ->get(['id', 'codigo', 'nome', 'nome_fantasia', 'documento']);
        foreach ($clientes as $c) {
            $r = ExtratoContraparte::corresponde($mov->descricao, $c);
            if ($r === 'documento') {
                return $c;
            }
            if ($r === 'nome') {
                $porNome[] = $c;
            }
        }

        return count($porNome) === 1 ? $porNome[0] : null;
    }

    public function notaDoTitulo(Titulo $t): ?string
    {
        $n = $t->faturamento?->dfs?->numero ?? $t->documentoEntrada?->numero ?? $t->nfseTomada?->numero;

        return $n !== null && $n !== '' ? (string) $n : null;
    }

    public function tipoDoTitulo(Titulo $t): string
    {
        return $t->tipo === 'PAGAR' ? 'PAGAR' : 'RECEBER';
    }

    /**
     * @param  list<int>  $tituloIds
     * @param  list<int>  $movimentoIds
     * @return array{movimentos: list<int>, titulos: list<string>, reabertos: list<string>}
     */
    private function liberar(array $tituloIds, array $movimentoIds, bool $reabrir): array
    {
        // Expande o grupo: lançamentos que dividem o mesmo título saem juntos.
        $tituloIds = $this->ids($tituloIds);
        $movimentoIds = $this->ids($movimentoIds);
        do {
            $antes = [count($tituloIds), count($movimentoIds)];
            $vinculos = FinanceiroConciliacao::query()
                ->where(fn ($q) => $q->whereIn('titulo_id', $tituloIds)->orWhereIn('movimento_id', $movimentoIds))
                ->lockForUpdate()
                ->get();
            $tituloIds = $this->ids(array_merge($tituloIds, $vinculos->pluck('titulo_id')->all()));
            $movimentoIds = $this->ids(array_merge($movimentoIds, $vinculos->pluck('movimento_id')->all()));
        } while ($antes !== [count($tituloIds), count($movimentoIds)]);

        $baixouNoVinculo = $vinculos->where('baixou_titulo', true)->pluck('titulo_id')->map(fn ($id) => (int) $id)->all();
        FinanceiroConciliacao::query()->whereIn('id', $vinculos->pluck('id')->all())->delete();

        $codigos = [];
        $reabertos = [];
        foreach (Titulo::query()->whereIn('id', $tituloIds)->orderBy('id')->lockForUpdate()->get() as $t) {
            $codigos[] = $t->codigo;
            if ($reabrir && $t->status === 'BAIXADO'
                && $t->baixa_origem !== Titulo::BAIXA_PRE_RECEBIMENTO
                && in_array((int) $t->id, $baixouNoVinculo, true)) {
                $t->status = 'ABERTO';
                $t->baixado_em = null;
                $t->baixa_origem = null;
                $t->baixa_forma = null;
                $t->saldo = $t->valor;
                $t->save();
                $reabertos[] = $t->codigo;
            }
        }

        FinanceiroMovimento::query()->whereIn('id', $movimentoIds)->update(['natureza_id' => null, 'status' => 'PENDENTE']);

        return ['movimentos' => $movimentoIds, 'titulos' => $codigos, 'reabertos' => $reabertos];
    }

    private function pendenteLivre(int $id): FinanceiroMovimento
    {
        $mov = FinanceiroMovimento::query()->where('id', $id)->lockForUpdate()->firstOrFail();
        if ($mov->status !== 'PENDENTE') {
            throw ValidationException::withMessages(['movimento' => 'Movimento já conciliado ou ignorado.']);
        }
        if ($mov->venda_id) {
            throw ValidationException::withMessages(['movimento' => 'Este lançamento está reservado para uma venda.']);
        }

        return $mov;
    }

    /**
     * Lançamentos do mesmo dia e do mesmo parceiro que somam exatamente o título.
     *
     * @param  Collection<int, FinanceiroMovimento>  $pendentes
     * @return list<int>|null
     */
    private function grupoDoDia(FinanceiroMovimento $mov, Titulo $t, Collection $pendentes): ?array
    {
        if (ExtratoContraparte::corresponde($mov->descricao, $t->cliente) === null) {
            return null;
        }
        $dia = $mov->data->toDateString();
        $tipo = $this->tipoDoMovimento($mov);
        $grupo = $pendentes->filter(fn (FinanceiroMovimento $m) => $m->data->toDateString() === $dia
            && ! $m->venda_id
            && $this->tipoDoMovimento($m) === $tipo
            && ExtratoContraparte::corresponde($m->descricao, $t->cliente) !== null);
        if ($grupo->count() < 2 || ! $grupo->contains('id', $mov->id)) {
            return null;
        }
        $soma = $grupo->reduce(fn (string $acc, FinanceiroMovimento $m) => bcadd($acc, $this->abs($m->valor), 2), '0.00');

        return bccomp($soma, (string) $t->valor, 2) === 0 ? $grupo->pluck('id')->map(fn ($id) => (int) $id)->values()->all() : null;
    }

    /** @param list<int>|null $grupo */
    private function sugestaoOut(Titulo $t, string $motivo, int $prioridade, int $dias, ?array $grupo = null): array
    {
        return [
            'titulo_id' => $t->id,
            'codigo' => $t->codigo,
            'parceiro' => $t->cliente?->nome,
            'valor' => (string) $t->valor,
            'status' => $t->status,
            'motivo' => $motivo,
            'movimento_ids' => $grupo,
            '_p' => $prioridade,
            '_d' => $dias,
        ];
    }

    private function distanciaDias(FinanceiroMovimento $mov, Titulo $t): int
    {
        $datas = array_filter([$t->vencimento, $t->baixado_em]);
        $min = PHP_INT_MAX;
        foreach ($datas as $d) {
            $min = min($min, (int) abs($mov->data->copy()->startOfDay()->diffInDays($d->copy()->startOfDay())));
        }

        return $min;
    }

    private function motivo(?string $par, bool $exato): ?string
    {
        $partes = array_filter([
            $exato ? 'mesmo valor' : null,
            $par === 'documento' ? 'mesmo CPF/CNPJ' : ($par === 'nome' ? 'mesmo nome' : null),
        ]);

        return $partes === [] ? null : implode(' e ', $partes);
    }

    private function ordenar(array $rows): array
    {
        usort($rows, fn ($a, $b) => $a['_ordem'] <=> $b['_ordem']);

        return array_map(fn ($r) => array_diff_key($r, ['_ordem' => 1]), array_slice($rows, 0, self::LIMITE_CANDIDATOS));
    }

    private function tipoDoMovimento(FinanceiroMovimento $m): string
    {
        return bccomp((string) $m->valor, '0', 2) >= 0 ? 'RECEBER' : 'PAGAR';
    }

    private function abs(mixed $v): string
    {
        return number_format(abs((float) $v), 2, '.', '');
    }

    private function brl(string $v): string
    {
        return 'R$ '.number_format((float) $v, 2, ',', '.');
    }

    /** @return list<int> */
    private function ids(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids);

        return $ids;
    }
}

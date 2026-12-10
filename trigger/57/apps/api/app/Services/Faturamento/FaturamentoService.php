<?php

namespace App\Services\Faturamento;

use App\Models\DocumentoFiscalSaida;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\Produto;
use App\Models\Titulo;
use App\Models\User;
use App\Models\Venda;
use App\Models\VendaItem;
use App\Services\Checkout\CheckoutLinkService;
use App\Services\Parceiros\ClienteAptidao;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Faturamento comercial + TIT + DFS planejado (ADR-009).
 * Não emite SEFAZ e não move estoque nesta fatia (BL-012).
 */
final class FaturamentoService
{
    public function __construct(
        private readonly ClienteAptidao $aptidao,
        private readonly CheckoutLinkService $checkout,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Venda $venda, int $parcelas = 1, int $diasPrimeira = 0): array
    {
        $venda = $this->assertAptaParaFaturar($venda, lock: false);
        $parcelas = $this->clampParcelas($parcelas);
        $diasPrimeira = max(0, $diasPrimeira);
        $titulos = $this->planejarTitulos((string) $venda->total, $parcelas, $diasPrimeira);

        return [
            'venda' => [
                'id' => $venda->id,
                'codigo' => $venda->codigo,
                'status' => $venda->status,
                'total' => (string) $venda->total,
            ],
            'cliente' => [
                'id' => $venda->cliente?->id,
                'nome' => $venda->cliente?->nome,
                'documento' => $venda->cliente?->documento,
                'apto_nfe' => true,
            ],
            'titulos_planejados' => $titulos,
            'dfs' => [
                'tipo' => 'NFE',
                'status' => 'PLANEJADO',
                'nota' => 'Emissão oficial na BL-012. FAT não espera SEFAZ.',
            ],
            'natureza_gerencial' => '1.01.02',
            'avisos' => $this->avisosFinanceiros($venda),
        ];
    }

    public function faturar(Venda $venda, User $user, int $parcelas = 1, int $diasPrimeira = 0): Faturamento
    {
        $parcelas = $this->clampParcelas($parcelas);
        $diasPrimeira = max(0, $diasPrimeira);

        return DB::transaction(function () use ($venda, $user, $parcelas, $diasPrimeira) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            $venda->load(['itens', 'cliente']);
            $this->assertAptaParaFaturar($venda, lock: true);

            $existente = Faturamento::query()
                ->where('venda_id', $venda->id)
                ->where('status', 'CONFIRMADO')
                ->lockForUpdate()
                ->first();
            if ($existente) {
                throw ValidationException::withMessages([
                    'venda' => 'Já existe FAT vigente para esta venda.',
                ]);
            }

            $fat = Faturamento::query()->create([
                'codigo' => $this->nextCodigo('FAT-', Faturamento::class),
                'venda_id' => $venda->id,
                'parceiro_id' => $venda->parceiro_id,
                'status' => 'CONFIRMADO',
                'total' => $venda->total,
                'parcelas' => $parcelas,
                'dias_primeira' => $diasPrimeira,
                'natureza_gerencial' => '1.01.02',
                'confirmado_em' => now(),
                'confirmado_by' => $user->id,
            ]);

            $liq = $this->liquidacaoNoFaturar($venda);
            foreach ($this->planejarTitulos((string) $venda->total, $parcelas, $diasPrimeira) as $t) {
                $naturezaReceita = \App\Models\FinanceiroNatureza::query()->where('codigo', 'REC-VENDA')->value('id');
                Titulo::query()->create([
                    'codigo' => $this->nextCodigo('TIT-', Titulo::class),
                    'tipo' => 'RECEBER',
                    'faturamento_id' => $fat->id,
                    'parceiro_id' => $venda->parceiro_id,
                    'natureza_id' => $naturezaReceita,
                    'origem' => 'FATURA',
                    'parcela' => $t['parcela'],
                    'parcelas_total' => $t['parcelas_total'],
                    'valor' => $t['valor'],
                    'saldo' => $liq['status'] === 'ABERTO' ? $t['valor'] : '0',
                    'vencimento' => $t['vencimento'],
                    'status' => $liq['status'],
                    'baixado_em' => $liq['baixado_em'],
                    'baixa_origem' => $liq['baixa_origem'],
                ]);
            }

            DocumentoFiscalSaida::query()->create([
                'codigo' => $this->nextCodigo('DFS-', DocumentoFiscalSaida::class),
                'faturamento_id' => $fat->id,
                'tipo' => 'NFE',
                'status' => 'PLANEJADO',
                'ambiente' => (string) config('app.env', 'local'),
                'payload_preview' => [
                    'venda_codigo' => $venda->codigo,
                    'total' => (string) $venda->total,
                    'itens' => $venda->itens->map(fn (VendaItem $i) => [
                        'produto_id' => $i->produto_id,
                        'qtde' => (string) $i->qtde,
                        'preco_unitario' => (string) $i->preco_unitario,
                    ])->values()->all(),
                ],
            ]);

            $venda->status = 'FATURADA';
            $venda->save();

            return $this->load($fat->id);
        });
    }

    public function estornar(Faturamento $fat, User $user, ?string $motivo = null): Faturamento
    {
        return DB::transaction(function () use ($fat, $user, $motivo) {
            $fat = Faturamento::query()->where('id', $fat->id)->lockForUpdate()->firstOrFail();
            $fat->load('dfs');

            if ($fat->status !== 'CONFIRMADO') {
                throw ValidationException::withMessages(['faturamento' => 'FAT não está vigente.']);
            }
            if ($fat->dfs && $fat->dfs->status === 'AUTORIZADO') {
                throw ValidationException::withMessages([
                    'faturamento' => 'NF oficial autorizada — cancele a NF-e na SEFAZ (ou lab) antes de estornar o faturamento.',
                ]);
            }
            if ($fat->dfs && $fat->dfs->status === 'PROCESSANDO') {
                throw ValidationException::withMessages([
                    'faturamento' => 'NF em processamento na SEFAZ — consulte a situação antes de estornar.',
                ]);
            }

            $fat->status = 'ESTORNADO';
            $fat->estornado_em = now();
            $fat->estornado_by = $user->id;
            $fat->motivo_estorno = $motivo ?: 'Estorno comercial';
            $fat->save();

            // Estorno comercial cancela o espelho financeiro (ABERTO ou já liquidado no pré-recebimento).
            Titulo::query()
                ->where('faturamento_id', $fat->id)
                ->whereIn('status', ['ABERTO', 'BAIXADO'])
                ->update(['status' => 'CANCELADO']);

            if ($fat->dfs && in_array($fat->dfs->status, ['PLANEJADO', 'STUB', 'REJEITADO'], true)) {
                $fat->dfs->status = 'CANCELADO';
                $fat->dfs->save();
            }

            $venda = Venda::query()->where('id', $fat->venda_id)->lockForUpdate()->firstOrFail();
            if ($venda->status === 'FATURADA') {
                $venda->status = 'CONFIRMADA';
                $venda->save();
            }

            return $this->load($fat->id);
        });
    }

    public function obter(int $id): Faturamento
    {
        return $this->load($id);
    }

    /**
     * @return array{items: \Illuminate\Support\Collection<int, Faturamento>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function listar(int $page = 1, int $perPage = 50): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $p = Faturamento::query()
            ->with([
                'cliente:id,codigo,nome,documento',
                'dfs',
                'titulos',
                'venda:id,codigo,status,tipo_entrega,frete_valor,frete_origem,frete_servico_id,frete_servico_nome,frete_etiqueta_id,frete_etiqueta_status,frete_tracking,frete_etiqueta_job,frete_etiqueta_erro,frete_etiqueta_job_em,frete_etiqueta_print_url',
            ])
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => collect($p->items()),
            'meta' => \App\Support\Paginacao::meta($p),
        ];
    }

    /**
     * @return array{items: \Illuminate\Support\Collection<int, Titulo>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function listarTitulos(int $page = 1, int $perPage = 100): array
    {
        $page = max(1, $page);
        $perPage = min(200, max(1, $perPage));
        $p = Titulo::query()
            ->with(['cliente:id,codigo,nome,documento', 'faturamento:id,codigo,status'])
            ->where(function ($q) {
                $q->where('tipo', 'RECEBER')->orWhereNull('tipo');
            })
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => collect($p->items()),
            'meta' => \App\Support\Paginacao::meta($p),
        ];
    }

    private function load(int $id): Faturamento
    {
        return Faturamento::query()
            ->with([
                // Ficha completa do destinatário — DANFE/XML/show precisam de endereço/IE/fone.
                'cliente',
                // Embalagem (n_caixas/espécie) entra no transp/vol do DANFE/XML — não cortar.
                'venda:id,codigo,status,total,n_caixas,rolos_por_caixa,especie_volume,parceiro_id,tipo_entrega,frete_valor,frete_origem,frete_servico_id,frete_servico_nome,frete_transportadora,frete_transportador_parceiro_id,frete_transportador_cnpj,frete_prazo_dias,frete_altura,frete_largura,frete_comprimento,frete_peso_kg,frete_etiqueta_id,frete_etiqueta_status,frete_tracking,frete_etiqueta_job,frete_etiqueta_erro,frete_etiqueta_job_em,frete_etiqueta_print_url',
                'venda.itens.produto',
                'venda.itens.volumesVinculo.volume',
                'titulos',
                'dfs',
            ])
            ->findOrFail($id);
    }

    private function assertAptaParaFaturar(Venda $venda, bool $lock): Venda
    {
        if ($venda->status !== 'CONFIRMADA') {
            throw ValidationException::withMessages([
                'venda' => 'Só venda CONFIRMADA pode ser faturada.',
            ]);
        }

        if (! $this->checkout->aptaParaFaturarPorCobranca($venda)) {
            throw ValidationException::withMessages([
                'cobranca' => $this->checkout->motivoBloqueioFaturamento($venda),
            ]);
        }

        $venda->loadMissing(['cliente', 'itens']);
        if (! $venda->cliente) {
            throw ValidationException::withMessages(['cliente' => 'Cliente obrigatório.']);
        }

        $apt = $this->aptidao->avaliar($venda->cliente);
        if (! $apt['apto']) {
            throw ValidationException::withMessages([
                'cliente' => 'Cliente inapto a NF-e: '.implode(', ', $apt['faltantes']),
            ]);
        }

        if ($venda->itens->isEmpty()) {
            throw ValidationException::withMessages(['itens' => 'Venda sem itens.']);
        }

        $needed = [];
        foreach ($venda->itens as $item) {
            $pid = (int) $item->produto_id;
            $needed[$pid] = isset($needed[$pid])
                ? bcadd($needed[$pid], (string) $item->qtde, 6)
                : (string) $item->qtde;
        }
        foreach ($needed as $pid => $qtde) {
            $q = EstoqueSaldo::query()->where('produto_id', $pid);
            $saldo = $lock ? $q->lockForUpdate()->first() : $q->first();
            $disp = $saldo ? (string) $saldo->qtde : '0';
            if (bccomp($qtde, $disp, 6) > 0) {
                $sku = Produto::query()->find($pid)?->codigo ?? (string) $pid;
                throw ValidationException::withMessages([
                    'estoque' => "Saldo insuficiente para faturar {$sku} (pedido {$qtde}, disponível {$disp}).",
                ]);
            }
        }

        return $venda;
    }

    /**
     * Pré-recebimento (ADR-018 / BL-042): PAGA liquida TIT no commit do FAT;
     * DISPENSADA (ou gate off) deixa recebível ABERTO para baixa manual.
     *
     * @return array{status: string, baixado_em: \Carbon\Carbon|\Illuminate\Support\Carbon|null, baixa_origem: string|null}
     */
    private function liquidacaoNoFaturar(Venda $venda): array
    {
        if ($venda->cobranca_status === CheckoutLinkService::STATUS_PAGA) {
            return [
                'status' => 'BAIXADO',
                'baixado_em' => $venda->cobranca_paga_em ?: now(),
                'baixa_origem' => Titulo::BAIXA_PRE_RECEBIMENTO,
            ];
        }

        return [
            'status' => 'ABERTO',
            'baixado_em' => null,
            'baixa_origem' => null,
        ];
    }

    /**
     * @return list<string>
     */
    private function avisosFinanceiros(Venda $venda): array
    {
        $avisos = [
            'Estoque não baixa no FAT — só na autorização oficial da NF-e.',
        ];
        if ($venda->cobranca_status === CheckoutLinkService::STATUS_PAGA) {
            $avisos[] = 'Cobrança já PAGA — títulos nascem liquidados (pré-recebimento).';
        } elseif ($venda->cobranca_status === CheckoutLinkService::STATUS_DISPENSADA) {
            $avisos[] = 'Cobrança DISPENSADA — títulos nascem abertos até baixa manual.';
        } else {
            $avisos[] = 'Títulos seguem o status da cobrança na venda.';
        }

        return $avisos;
    }

    /**
     * @return list<array{parcela: int, parcelas_total: int, valor: string, vencimento: string}>
     */
    private function planejarTitulos(string $total, int $parcelas, int $diasPrimeira): array
    {
        $centavos = (int) bcmul($total, '100', 0);
        if ($centavos <= 0) {
            throw ValidationException::withMessages(['total' => 'Total da venda deve ser positivo.']);
        }

        $base = intdiv($centavos, $parcelas);
        $resto = $centavos % $parcelas;
        $out = [];
        $baseDate = Carbon::today();

        for ($i = 1; $i <= $parcelas; $i++) {
            $valorCent = $base + ($i === 1 ? $resto : 0);
            $dias = $diasPrimeira + (($i - 1) * 30);
            $out[] = [
                'parcela' => $i,
                'parcelas_total' => $parcelas,
                'valor' => number_format($valorCent / 100, 2, '.', ''),
                'vencimento' => $baseDate->copy()->addDays($dias)->toDateString(),
            ];
        }

        return $out;
    }

    private function clampParcelas(int $parcelas): int
    {
        if ($parcelas < 1 || $parcelas > 12) {
            throw ValidationException::withMessages([
                'parcelas' => 'Parcelas entre 1 e 12.',
            ]);
        }

        return $parcelas;
    }

    /**
     * @param  class-string  $model
     */
    private function nextCodigo(string $prefix, string $model): string
    {
        $escopo = match ($prefix) {
            'FAT-' => 'faturamento',
            'TIT-' => 'titulo',
            'DFS-' => 'dfs',
            default => strtolower(rtrim($prefix, '-')),
        };
        $table = (new $model)->getTable();

        return \App\Support\CodigoSequencia::next(
            $escopo,
            $prefix,
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo($table),
        );
    }
}

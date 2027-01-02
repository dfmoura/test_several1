<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Venda extends Model
{
    public const ENTREGA_RETIRAR = 'RETIRAR';

    public const ENTREGA_PROPRIA = 'PROPRIA';

    public const ENTREGA_TERCEIROS = 'TERCEIROS';

    /** Cotação SuperFrete (default histórico). */
    public const FRETE_SUPERFRETE = 'SUPERFRETE';

    /** Valor + transportador informados no ERP (sem cotação/etiqueta). */
    public const FRETE_MANUAL = 'MANUAL';

    /** Job de etiqueta SuperFrete (BL-041) — espelha o padrão DF-e. */
    public const ETIQUETA_JOB_QUEUED = 'QUEUED';

    public const ETIQUETA_JOB_RUNNING = 'RUNNING';

    public const ETIQUETA_JOB_ERRO = 'ERRO';

    /** Status SuperFrete em que a etiqueta já pode ser (re)impressa. */
    public const ETIQUETA_STATUSES_PAGOS = ['released', 'posted', 'delivered', 'paid'];

    /** @var list<string> */
    public const TIPOS_ENTREGA = [
        self::ENTREGA_RETIRAR,
        self::ENTREGA_PROPRIA,
        self::ENTREGA_TERCEIROS,
    ];

    /** @var list<string> */
    public const FRETE_ORIGENS = [
        self::FRETE_SUPERFRETE,
        self::FRETE_MANUAL,
    ];

    protected $fillable = [
        'codigo',
        'parceiro_id',
        'status',
        'total',
        'ajuste',
        'observacao',
        'n_caixas',
        'rolos_por_caixa',
        'especie_volume',
        'tipo_entrega',
        'endereco_entrega_json',
        'frete_valor',
        'frete_origem',
        'frete_servico_id',
        'frete_servico_nome',
        'frete_transportadora',
        'frete_transportador_parceiro_id',
        'frete_transportador_cnpj',
        'frete_prazo_dias',
        'frete_altura',
        'frete_largura',
        'frete_comprimento',
        'frete_peso_kg',
        'frete_cotacao_json',
        'frete_etiqueta_id',
        'frete_etiqueta_status',
        'frete_tracking',
        'frete_etiqueta_job',
        'frete_etiqueta_erro',
        'frete_etiqueta_job_em',
        'frete_etiqueta_print_url',
        'cobranca_status',
        'cobranca_codigo_solicitacao',
        'cobranca_txid',
        'cobranca_valor',
        'cobranca_pix_copia_cola',
        'cobranca_linha_digitavel',
        'cobranca_qr_url',
        'cobranca_emitida_em',
        'cobranca_paga_em',
        'cobranca_payload_json',
        'checkout_frete_token',
        'checkout_frete_opcoes_json',
        'checkout_frete_expira_em',
        'checkout_cobranca_token',
        'checkout_cobranca_expira_em',
        'confirmado_em',
        'confirmado_by',
        'cancelado_em',
        'cancelado_by',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'ajuste' => 'decimal:2',
            'frete_valor' => 'decimal:2',
            'frete_altura' => 'decimal:2',
            'frete_largura' => 'decimal:2',
            'frete_comprimento' => 'decimal:2',
            'frete_peso_kg' => 'decimal:3',
            'frete_cotacao_json' => 'array',
            'endereco_entrega_json' => 'array',
            'cobranca_valor' => 'decimal:2',
            'cobranca_payload_json' => 'array',
            'checkout_frete_opcoes_json' => 'array',
            'n_caixas' => 'integer',
            'rolos_por_caixa' => 'integer',
            'frete_servico_id' => 'integer',
            'frete_prazo_dias' => 'integer',
            'cobranca_emitida_em' => 'datetime',
            'cobranca_paga_em' => 'datetime',
            'checkout_frete_expira_em' => 'datetime',
            'checkout_cobranca_expira_em' => 'datetime',
            'frete_etiqueta_job_em' => 'datetime',
            'confirmado_em' => 'datetime',
            'cancelado_em' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class, 'parceiro_id');
    }

    public function itens(): HasMany
    {
        return $this->hasMany(VendaItem::class)->orderBy('n_item');
    }

    /** Recebimentos do extrato reservados até o faturamento (ADR-023). */
    public function recebimentos(): HasMany
    {
        return $this->hasMany(FinanceiroMovimento::class, 'venda_id')->orderBy('data')->orderBy('id');
    }

    /** Último FAT da venda (lista/status fiscal). */
    public function faturamento(): HasOne
    {
        return $this->hasOne(Faturamento::class)->latestOfMany();
    }

    /**
     * Endereço de entrega alternativo copiado na venda (ADR-024).
     * Null = endereço principal do cliente.
     *
     * @return array<string, mixed>|null
     */
    public function enderecoEntrega(): ?array
    {
        if (($this->tipo_entrega ?? self::ENTREGA_RETIRAR) === self::ENTREGA_RETIRAR) {
            return null;
        }
        $e = $this->endereco_entrega_json;

        return is_array($e) && $e !== [] ? $e : null;
    }

    /** Limite do ajuste comercial: só centavos, para mais ou para menos. */
    public const AJUSTE_LIMITE = '0.99';

    public function ajusteValor(): string
    {
        return number_format((float) ($this->ajuste ?? 0), 2, '.', '');
    }

    /**
     * Total = itens + frete de terceiros + ajuste de centavos.
     */
    public function totalComAjuste(): string
    {
        $this->loadMissing('itens');
        $itens = '0.00';
        foreach ($this->itens as $item) {
            $itens = bcadd($itens, (string) $item->total, 2);
        }
        $frete = ($this->tipo_entrega ?? self::ENTREGA_RETIRAR) === self::ENTREGA_TERCEIROS
            ? number_format((float) ($this->frete_valor ?? 0), 2, '.', '')
            : '0.00';

        return bcadd(bcadd($itens, $frete, 2), $this->ajusteValor(), 2);
    }

    public function temFreteTerceiros(): bool
    {
        return ($this->tipo_entrega ?? self::ENTREGA_RETIRAR) === self::ENTREGA_TERCEIROS
            && bccomp((string) ($this->frete_valor ?? '0'), '0', 2) > 0;
    }

    /** Origem efetiva do frete (null legado = SuperFrete). */
    public function freteOrigem(): string
    {
        $o = strtoupper(trim((string) ($this->frete_origem ?? '')));

        return $o === self::FRETE_MANUAL ? self::FRETE_MANUAL : self::FRETE_SUPERFRETE;
    }

    public function freteManual(): bool
    {
        return $this->freteOrigem() === self::FRETE_MANUAL;
    }

    /** Etiqueta SuperFrete só com cotação (serviço) — nunca frete manual. */
    public function elegivelEtiquetaSuperFrete(): bool
    {
        return $this->temFreteTerceiros()
            && ! $this->freteManual()
            && (int) ($this->frete_servico_id ?? 0) >= 1;
    }

    /** PDF liberado / pedido pago na SuperFrete — reimpressão segura. */
    public function etiquetaFretePronta(): bool
    {
        return $this->frete_etiqueta_id
            && in_array((string) $this->frete_etiqueta_status, self::ETIQUETA_STATUSES_PAGOS, true);
    }

    /** Job de geração ainda em voo (evita clique duplo / cobrança dupla). */
    public function etiquetaFreteJobEmAndamento(int $ttlMinutos = 10): bool
    {
        $job = (string) ($this->frete_etiqueta_job ?? '');
        if (! in_array($job, [self::ETIQUETA_JOB_QUEUED, self::ETIQUETA_JOB_RUNNING], true)) {
            return false;
        }
        $em = $this->frete_etiqueta_job_em;
        if ($em === null) {
            return true;
        }

        return $em->gt(now()->subMinutes($ttlMinutos));
    }

    public function transportadorParceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class, 'frete_transportador_parceiro_id');
    }
}

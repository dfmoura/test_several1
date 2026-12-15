<?php

namespace App\Models;

use App\Models\Concerns\HasUserStamps;
use App\Support\PadraoDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Faturamento extends Model
{
    use HasUserStamps;
    use SoftDeletes;

    public const STATUS_CONFIRMADO = 'CONFIRMADO';

    public const STATUS_ESTORNADO = 'ESTORNADO';

    public const NF_PENDENTE = 'PENDENTE';

    public const NF_PROCESSANDO = 'PROCESSANDO';

    public const NF_AUTORIZADA = 'AUTORIZADA';

    public const NF_REJEITADA = 'REJEITADA';

    public const NF_CANCELADA = 'CANCELADA';

    /** Focus / SEFAZ modFrete — ADR_NFE_TRANSPORTE_SAIDA. */
    public const MOD_FRETE_CIF = '0';

    public const MOD_FRETE_FOB = '1';

    /** Transporte próprio por conta do destinatário (SEFAZ). */
    public const MOD_FRETE_DEST = '4';

    public const MOD_FRETE_SEM = '9';

    /** @var list<string> */
    public const MOD_FRETES = [
        self::MOD_FRETE_CIF,
        self::MOD_FRETE_FOB,
        self::MOD_FRETE_DEST,
        self::MOD_FRETE_SEM,
    ];

    /** Quantidade na NF-e de PA: rolo ou etiqueta — ADR_PA_EMBALAGEM_BOBINA_CAIXA. */
    public const NFE_QTDE_ROLO = 'ROLO';

    public const NFE_QTDE_ETIQUETA = 'ETIQUETA';

    /** @var list<string> */
    public const NFE_QTDE_MODOS = [
        self::NFE_QTDE_ROLO,
        self::NFE_QTDE_ETIQUETA,
    ];

    protected $table = 'faturamentos';

    protected $fillable = [
        'empresa_id',
        'codigo',
        'pedido_id',
        'orcamento_id',
        'parceiro_id',
        'status',
        'nf_status',
        'valor_bruto',
        'valor_desconto',
        'valor_adiantamento',
        'valor_a_cobrar',
        'condicao_pagamento',
        'forma_pagamento',
        'mod_frete',
        'transportador_id',
        'nfe_qtde_modo',
        'adiantamento_titulo_id',
        'snapshot',
        'observacao',
        'motivo_estorno',
        'faturado_em',
        'faturado_por',
        'estornado_em',
        'estornado_por',
    ];

    protected function casts(): array
    {
        return [
            'valor_bruto' => 'decimal:'.PadraoDecimal::SCALE_MONEY,
            'valor_desconto' => 'decimal:'.PadraoDecimal::SCALE_MONEY,
            'valor_adiantamento' => 'decimal:'.PadraoDecimal::SCALE_MONEY,
            'valor_a_cobrar' => 'decimal:'.PadraoDecimal::SCALE_MONEY,
            'snapshot' => 'array',
            'faturado_em' => 'datetime',
            'estornado_em' => 'datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    public function orcamento(): BelongsTo
    {
        return $this->belongsTo(Orcamento::class);
    }

    public function parceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class);
    }

    public function transportador(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class, 'transportador_id');
    }

    public static function modFreteLabel(?string $mod): ?string
    {
        return match ($mod) {
            self::MOD_FRETE_CIF => 'CIF (emitente)',
            self::MOD_FRETE_FOB => 'FOB (destinatário)',
            self::MOD_FRETE_DEST => 'Transporte próprio do destinatário',
            self::MOD_FRETE_SEM => 'Sem frete',
            default => null,
        };
    }

    public static function nfeQtdeModoLabel(?string $modo): ?string
    {
        return match ($modo) {
            self::NFE_QTDE_ROLO => 'Por rolo (bobina)',
            self::NFE_QTDE_ETIQUETA => 'Por etiqueta (UN)',
            default => null,
        };
    }

    public function adiantamentoTitulo(): BelongsTo
    {
        return $this->belongsTo(Titulo::class, 'adiantamento_titulo_id');
    }

    public function faturadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'faturado_por');
    }

    public function estornadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'estornado_por');
    }

    public function estaVigente(): bool
    {
        return $this->status === self::STATUS_CONFIRMADO;
    }

    public function itens(): HasMany
    {
        return $this->hasMany(FaturamentoItem::class)->orderBy('ordem');
    }

    public function titulos(): HasMany
    {
        return $this->hasMany(Titulo::class)->orderBy('parcela')->orderBy('id');
    }

    public function documentosFiscais(): HasMany
    {
        return $this->hasMany(DocumentoFiscalSaida::class)->orderBy('tipo');
    }

    public function saidasEstoque(): HasMany
    {
        return $this->hasMany(EstoqueMovimento::class)->where('tipo', EstoqueMovimento::TIPO_SAIDA_VENDA);
    }
}

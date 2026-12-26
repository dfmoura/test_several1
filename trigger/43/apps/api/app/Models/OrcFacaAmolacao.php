<?php

namespace App\Models;

use App\Models\Concerns\HasUserStamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrcFacaAmolacao extends Model
{
    use HasUserStamps;

    public const SITUACAO_ENVIADA = 'ENVIADA';

    public const SITUACAO_RETORNADA = 'RETORNADA';

    public const SITUACAO_CANCELADA = 'CANCELADA';

    public const REMESSA_AUTORIZADO = 'AUTORIZADO';

    public const REMESSA_CANCELADO = 'CANCELADO';

    public const REMESSA_EMITINDO = 'EMITINDO';

    /** @var list<string> */
    public const SITUACOES = [
        self::SITUACAO_ENVIADA,
        self::SITUACAO_RETORNADA,
        self::SITUACAO_CANCELADA,
    ];

    protected $table = 'orc_faca_amolacoes';

    protected $fillable = [
        'empresa_id',
        'codigo',
        'prestador',
        'parceiro_id',
        'os_prestador',
        'remessa_nf_numero',
        'remessa_emitida_em',
        'remessa_chave',
        'remessa_protocolo',
        'remessa_serie',
        'remessa_status',
        'remessa_autorizada_em',
        'remessa_cancelada_em',
        'remessa_cancel_protocolo',
        'remessa_cancel_justificativa',
        'remessa_xml_path',
        'remessa_ncm',
        'remessa_valor',
        'enviado_em',
        'previsao_retorno',
        'retornado_em',
        'situacao',
        'nfse_tomada_id',
        'dfe_documento_id',
        'obs',
    ];

    protected function casts(): array
    {
        return [
            'enviado_em' => 'date',
            'previsao_retorno' => 'date',
            'retornado_em' => 'date',
            'remessa_emitida_em' => 'date',
            'remessa_serie' => 'integer',
            'remessa_valor' => 'decimal:2',
            'remessa_autorizada_em' => 'datetime',
            'remessa_cancelada_em' => 'datetime',
        ];
    }

    public function remessaAutorizada(): bool
    {
        return $this->remessa_status === self::REMESSA_AUTORIZADO && filled($this->remessa_chave);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function itens(): HasMany
    {
        return $this->hasMany(OrcFacaAmolacaoItem::class, 'amolacao_id');
    }

    public function nfseTomada(): BelongsTo
    {
        return $this->belongsTo(NfseTomada::class, 'nfse_tomada_id');
    }

    public function dfeDocumento(): BelongsTo
    {
        return $this->belongsTo(DfeDocumento::class, 'dfe_documento_id');
    }

    public function parceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class, 'parceiro_id');
    }
}

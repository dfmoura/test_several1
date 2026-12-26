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
        'os_prestador',
        'remessa_nf_numero',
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
        ];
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
}

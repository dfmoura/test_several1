<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NfseTomada extends Model
{
    protected $table = 'nfse_tomadas';

    protected $fillable = [
        'codigo',
        'chave',
        'numero',
        'emitido_em',
        'prestador_documento',
        'prestador_nome',
        'valor_total',
        'status',
        'xml_path',
        'parceiro_id',
        'natureza_id',
        'uploaded_by',
        'vinculado_em',
    ];

    protected function casts(): array
    {
        return [
            'emitido_em' => 'date',
            'valor_total' => 'decimal:2',
            'vinculado_em' => 'datetime',
        ];
    }

    public function parceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class);
    }

    public function natureza(): BelongsTo
    {
        return $this->belongsTo(FinanceiroNatureza::class, 'natureza_id');
    }

    public function titulos(): HasMany
    {
        return $this->hasMany(Titulo::class, 'nfse_tomada_id');
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Faturamento extends Model
{
    protected $fillable = [
        'codigo',
        'venda_id',
        'parceiro_id',
        'status',
        'total',
        'parcelas',
        'dias_primeira',
        'natureza_gerencial',
        'confirmado_em',
        'confirmado_by',
        'estornado_em',
        'estornado_by',
        'motivo_estorno',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'parcelas' => 'integer',
            'dias_primeira' => 'integer',
            'confirmado_em' => 'datetime',
            'estornado_em' => 'datetime',
        ];
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class, 'parceiro_id');
    }

    public function titulos(): HasMany
    {
        return $this->hasMany(Titulo::class)->orderBy('parcela');
    }

    public function dfs(): HasOne
    {
        return $this->hasOne(DocumentoFiscalSaida::class);
    }
}

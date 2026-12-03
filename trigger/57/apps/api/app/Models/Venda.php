<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Venda extends Model
{
    protected $fillable = [
        'codigo',
        'parceiro_id',
        'status',
        'total',
        'observacao',
        'n_caixas',
        'rolos_por_caixa',
        'especie_volume',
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
            'n_caixas' => 'integer',
            'rolos_por_caixa' => 'integer',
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
}

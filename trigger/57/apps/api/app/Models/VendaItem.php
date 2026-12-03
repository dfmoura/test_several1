<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class VendaItem extends Model
{
    protected $table = 'venda_itens';

    protected $fillable = [
        'venda_id',
        'n_item',
        'produto_id',
        'qtde',
        'preco_unitario',
        'total',
    ];

    protected function casts(): array
    {
        return [
            'n_item' => 'integer',
            'qtde' => 'decimal:6',
            'preco_unitario' => 'decimal:6',
            'total' => 'decimal:2',
        ];
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class);
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    public function volumesVinculo(): HasMany
    {
        return $this->hasMany(VendaItemVolume::class, 'venda_item_id');
    }
}

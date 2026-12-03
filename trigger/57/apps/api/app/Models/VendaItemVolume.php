<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class VendaItemVolume extends Model
{
    protected $table = 'venda_item_volumes';

    protected $fillable = [
        'venda_item_id',
        'estoque_volume_id',
        'qtde',
    ];

    protected function casts(): array
    {
        return [
            'qtde' => 'decimal:6',
        ];
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(VendaItem::class, 'venda_item_id');
    }

    public function volume(): BelongsTo
    {
        return $this->belongsTo(EstoqueVolume::class, 'estoque_volume_id');
    }
}

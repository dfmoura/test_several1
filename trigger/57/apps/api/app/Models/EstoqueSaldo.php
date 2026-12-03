<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EstoqueSaldo extends Model
{
    protected $table = 'estoque_saldos';

    protected $fillable = [
        'produto_id',
        'qtde',
        'custo_medio',
    ];

    protected function casts(): array
    {
        return [
            'qtde' => 'decimal:6',
            'custo_medio' => 'decimal:6',
        ];
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }
}

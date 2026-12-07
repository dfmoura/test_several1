<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EstoqueVolume extends Model
{
    protected $table = 'estoque_volumes';

    protected $fillable = [
        'codigo',
        'produto_id',
        'modelo_id',
        'qtde',
        'status',
        'documento_entrada_id',
        'n_item',
        'estoque_movimento_id',
        'observacao',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'qtde' => 'decimal:6',
            'n_item' => 'integer',
        ];
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    public function modelo(): BelongsTo
    {
        return $this->belongsTo(Modelo::class);
    }

    public function documentoEntrada(): BelongsTo
    {
        return $this->belongsTo(DocumentoEntrada::class);
    }

    public function movimento(): BelongsTo
    {
        return $this->belongsTo(EstoqueMovimento::class, 'estoque_movimento_id');
    }
}

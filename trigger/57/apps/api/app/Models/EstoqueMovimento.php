<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EstoqueMovimento extends Model
{
    protected $table = 'estoque_movimentos';

    protected $fillable = [
        'codigo',
        'tipo',
        'produto_id',
        'qtde',
        'custo_unitario',
        'documento_entrada_id',
        'documento_fiscal_saida_id',
        'n_item',
        'observacao',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'qtde' => 'decimal:6',
            'custo_unitario' => 'decimal:6',
            'n_item' => 'integer',
        ];
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    public function documentoEntrada(): BelongsTo
    {
        return $this->belongsTo(DocumentoEntrada::class);
    }
}

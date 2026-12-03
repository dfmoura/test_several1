<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProdutoFornecedorCodigo extends Model
{
    protected $table = 'produto_fornecedor_codigos';

    protected $fillable = [
        'parceiro_id',
        'produto_id',
        'c_prod',
    ];

    public function parceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class);
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }
}

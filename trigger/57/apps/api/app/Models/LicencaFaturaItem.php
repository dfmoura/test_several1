<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LicencaFaturaItem extends Model
{
    protected $table = 'licenca_fatura_itens';

    protected $fillable = [
        'licenca_fatura_id',
        'tipo',
        'descricao',
        'valor',
        'ordem',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
        ];
    }

    public function fatura(): BelongsTo
    {
        return $this->belongsTo(LicencaFatura::class, 'licenca_fatura_id');
    }
}

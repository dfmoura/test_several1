<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LicencaVerba extends Model
{
    protected $table = 'licenca_verbas';

    protected $fillable = [
        'descricao',
        'valor',
        'pendente',
        'incluida_em_fatura_id',
        'criado_por_user_id',
    ];

    protected function casts(): array
    {
        return [
            'valor' => 'decimal:2',
            'pendente' => 'boolean',
        ];
    }

    public function fatura(): BelongsTo
    {
        return $this->belongsTo(LicencaFatura::class, 'incluida_em_fatura_id');
    }
}

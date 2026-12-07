<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Titulo extends Model
{
    public const BAIXA_PRE_RECEBIMENTO = 'PRE_RECEBIMENTO';

    public const BAIXA_MANUAL = 'MANUAL';

    protected $fillable = [
        'codigo',
        'faturamento_id',
        'parceiro_id',
        'origem',
        'parcela',
        'parcelas_total',
        'valor',
        'vencimento',
        'status',
        'baixado_em',
        'baixa_origem',
    ];

    protected function casts(): array
    {
        return [
            'parcela' => 'integer',
            'parcelas_total' => 'integer',
            'valor' => 'decimal:2',
            'vencimento' => 'date',
            'baixado_em' => 'datetime',
        ];
    }

    public function faturamento(): BelongsTo
    {
        return $this->belongsTo(Faturamento::class);
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class, 'parceiro_id');
    }
}

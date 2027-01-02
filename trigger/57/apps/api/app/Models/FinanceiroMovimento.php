<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroMovimento extends Model
{
    protected $table = 'financeiro_movimentos';

    protected $fillable = [
        'conta_id',
        'data',
        'valor',
        'descricao',
        'fitid',
        'origem',
        'status',
        'natureza_id',
        'venda_id',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'date',
            'valor' => 'decimal:2',
        ];
    }

    public function conta(): BelongsTo
    {
        return $this->belongsTo(FinanceiroConta::class, 'conta_id');
    }

    public function natureza(): BelongsTo
    {
        return $this->belongsTo(FinanceiroNatureza::class, 'natureza_id');
    }

    public function venda(): BelongsTo
    {
        return $this->belongsTo(Venda::class);
    }

    public function conciliacoes(): HasMany
    {
        return $this->hasMany(FinanceiroConciliacao::class, 'movimento_id');
    }
}

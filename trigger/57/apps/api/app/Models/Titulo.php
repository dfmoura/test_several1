<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Titulo extends Model
{
    public const BAIXA_PRE_RECEBIMENTO = 'PRE_RECEBIMENTO';

    public const BAIXA_MANUAL = 'MANUAL';

    public const BAIXA_CONCILIACAO = 'CONCILIACAO';

    protected $fillable = [
        'codigo',
        'tipo',
        'faturamento_id',
        'documento_entrada_id',
        'nfse_tomada_id',
        'parceiro_id',
        'natureza_id',
        'origem',
        'descricao',
        'parcela',
        'parcelas_total',
        'valor',
        'saldo',
        'vencimento',
        'status',
        'baixado_em',
        'baixa_origem',
        'baixa_forma',
    ];

    protected function casts(): array
    {
        return [
            'parcela' => 'integer',
            'parcelas_total' => 'integer',
            'valor' => 'decimal:2',
            'saldo' => 'decimal:2',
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

    public function natureza(): BelongsTo
    {
        return $this->belongsTo(FinanceiroNatureza::class, 'natureza_id');
    }

    public function documentoEntrada(): BelongsTo
    {
        return $this->belongsTo(DocumentoEntrada::class, 'documento_entrada_id');
    }

    public function nfseTomada(): BelongsTo
    {
        return $this->belongsTo(NfseTomada::class, 'nfse_tomada_id');
    }

    public function conciliacoes(): HasMany
    {
        return $this->hasMany(FinanceiroConciliacao::class, 'titulo_id');
    }
}

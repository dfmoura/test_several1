<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoFiscalSaida extends Model
{
    protected $table = 'documentos_fiscais_saida';

    protected $fillable = [
        'codigo',
        'faturamento_id',
        'tipo',
        'status',
        'ambiente',
        'chave_acesso',
        'numero',
        'serie',
        'payload_preview',
        'autorizado_em',
    ];

    protected function casts(): array
    {
        return [
            'numero' => 'integer',
            'serie' => 'integer',
            'payload_preview' => 'array',
            'autorizado_em' => 'datetime',
        ];
    }

    public function faturamento(): BelongsTo
    {
        return $this->belongsTo(Faturamento::class);
    }
}

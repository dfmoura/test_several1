<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentoEntrada extends Model
{
    protected $table = 'documentos_entrada';

    protected $fillable = [
        'codigo',
        'tipo',
        'chave',
        'status',
        'origem',
        'nsu',
        'schema_dfe',
        'numero',
        'serie',
        'emitido_em',
        'emitente_cnpj',
        'emitente_nome',
        'destinatario_cnpj',
        'valor_total',
        'xml_path',
        'preview',
        'warnings',
        'uploaded_by',
        'parceiro_id',
        'confirmado_em',
        'confirmado_by',
    ];


    protected function casts(): array
    {
        return [
            'emitido_em' => 'datetime',
            'confirmado_em' => 'datetime',
            'valor_total' => 'decimal:2',
            'preview' => 'array',
            'warnings' => 'array',
            'nsu' => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

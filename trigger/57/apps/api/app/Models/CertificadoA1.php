<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CertificadoA1 extends Model
{
    protected $table = 'certificados_a1';

    protected $hidden = [
        'pfx_cipher',
        'senha_cipher',
    ];

    protected $fillable = [
        'pfx_cipher',
        'senha_cipher',
        'arquivo_nome',
        'tamanho_bytes',
        'subject_cn',
        'issuer_cn',
        'serial',
        'fingerprint_sha256',
        'cnpj_certificado',
        'valido_de',
        'valido_ate',
        'tem_cadeia',
        'uploaded_by',
        'uploaded_at',
    ];

    protected function casts(): array
    {
        return [
            'valido_de' => 'datetime',
            'valido_ate' => 'datetime',
            'uploaded_at' => 'datetime',
            'tem_cadeia' => 'boolean',
            'tamanho_bytes' => 'integer',
        ];
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }
}

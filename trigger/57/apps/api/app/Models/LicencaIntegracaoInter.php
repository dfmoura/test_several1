<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicencaIntegracaoInter extends Model
{
    protected $table = 'licenca_integracao_inter';

    protected $fillable = [
        'conta_corrente',
        'client_id_cipher',
        'client_secret_cipher',
        'cert_pem_cipher',
        'key_pem_cipher',
        'ambiente',
        'webhook_secret_cipher',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
        ];
    }
}

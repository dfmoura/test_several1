<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicencaEstado extends Model
{
    protected $table = 'licenca_estados';

    protected $fillable = [
        'primeiro_login_em',
        'ciclo_inicio',
        'ciclo_fim',
    ];

    protected function casts(): array
    {
        return [
            'primeiro_login_em' => 'datetime',
            'ciclo_inicio' => 'date',
            'ciclo_fim' => 'date',
        ];
    }
}

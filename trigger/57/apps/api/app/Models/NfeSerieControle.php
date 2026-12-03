<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class NfeSerieControle extends Model
{
    protected $table = 'nfe_series_controle';

    protected $fillable = [
        'serie',
        'ultimo_numero',
    ];

    protected function casts(): array
    {
        return [
            'serie' => 'integer',
            'ultimo_numero' => 'integer',
        ];
    }
}

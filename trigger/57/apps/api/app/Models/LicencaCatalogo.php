<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LicencaCatalogo extends Model
{
    protected $table = 'licenca_catalogos';

    protected $fillable = [
        'valor_mensalidade',
        'valor_implantacao',
        'ciclo',
        'descricao_mensalidade',
        'descricao_implantacao',
        'implantacao_cobrada',
        'atualizado_por_user_id',
    ];

    protected function casts(): array
    {
        return [
            'valor_mensalidade' => 'decimal:2',
            'valor_implantacao' => 'decimal:2',
            'implantacao_cobrada' => 'boolean',
        ];
    }
}

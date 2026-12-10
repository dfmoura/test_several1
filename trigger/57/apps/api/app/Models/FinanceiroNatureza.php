<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FinanceiroNatureza extends Model
{
    protected $table = 'financeiro_naturezas';

    protected $fillable = ['codigo', 'nome', 'grupo', 'ativo', 'sistema'];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
            'sistema' => 'boolean',
        ];
    }
}

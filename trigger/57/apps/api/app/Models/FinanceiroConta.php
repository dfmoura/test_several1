<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FinanceiroConta extends Model
{
    protected $table = 'financeiro_contas';

    protected $fillable = ['nome', 'banco', 'origem', 'agencia', 'numero', 'ativo'];

    protected function casts(): array
    {
        return ['ativo' => 'boolean'];
    }

    public function movimentos(): HasMany
    {
        return $this->hasMany(FinanceiroMovimento::class, 'conta_id');
    }
}

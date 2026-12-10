<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceiroConciliacao extends Model
{
    protected $table = 'financeiro_conciliacoes';

    protected $fillable = ['movimento_id', 'titulo_id', 'valor'];

    protected function casts(): array
    {
        return ['valor' => 'decimal:2'];
    }

    public function titulo(): BelongsTo
    {
        return $this->belongsTo(Titulo::class);
    }

    public function movimento(): BelongsTo
    {
        return $this->belongsTo(FinanceiroMovimento::class, 'movimento_id');
    }
}

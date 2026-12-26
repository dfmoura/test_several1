<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrcFacaAmolacaoItem extends Model
{
    protected $table = 'orc_faca_amolacao_itens';

    protected $fillable = [
        'empresa_id',
        'amolacao_id',
        'mapa_faca_id',
    ];

    public function amolacao(): BelongsTo
    {
        return $this->belongsTo(OrcFacaAmolacao::class, 'amolacao_id');
    }

    public function faca(): BelongsTo
    {
        return $this->belongsTo(OrcMapaFaca::class, 'mapa_faca_id');
    }
}

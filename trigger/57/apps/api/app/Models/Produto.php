<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class Produto extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'codigo',
        'descricao',
        'modelo_id',
        'ncm',
        'cest',
        'unidade_comercial',
        'unidade_interna',
        'fator_conversao',
        'origem',
        'gtin',
        'cfop_saida_padrao',
        'csosn',
        'cst_icms',
        'cst_pis',
        'cst_cofins',
        'aliquota_icms',
        'aliquota_pis',
        'aliquota_cofins',
        'cst_cbs',
        'cclass_trib',
        'aliquota_cbs',
        'estoqueavel',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'fator_conversao' => 'decimal:6',
            'origem' => 'integer',
            'aliquota_icms' => 'decimal:4',
            'aliquota_pis' => 'decimal:4',
            'aliquota_cofins' => 'decimal:4',
            'aliquota_cbs' => 'decimal:4',
            'estoqueavel' => 'boolean',
            'ativo' => 'boolean',
        ];
    }

    public function modelo(): BelongsTo
    {
        return $this->belongsTo(Modelo::class);
    }

    public function saldo(): HasOne
    {
        return $this->hasOne(EstoqueSaldo::class);
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Parceiro extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'codigo',
        'papel',
        'documento',
        'nome',
        'nome_fantasia',
        'ie',
        'ind_ie_dest',
        'finalidade',
        'consumidor_final',
        'im',
        'suframa',
        'regime',
        'cnae',
        'cnae_descricao',
        'cnaes_secundarios',
        'email',
        'email_xml',
        'telefone',
        'cep',
        'logradouro',
        'numero',
        'complemento',
        'bairro',
        'municipio',
        'municipio_ibge',
        'uf',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
            'ind_ie_dest' => 'integer',
            'consumidor_final' => 'boolean',
            'cnaes_secundarios' => 'array',
        ];
    }

    public function enderecosEntrega(): HasMany
    {
        return $this->hasMany(ParceiroEnderecoEntrega::class)->orderBy('id');
    }
}


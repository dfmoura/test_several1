<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Empresa extends Model
{
    protected $fillable = [
        'codigo',
        'cnpj',
        'razao_social',
        'nome_fantasia',
        'crt',
        'ie',
        'im',
        'cnae',
        'cnae_descricao',
        'cnaes_secundarios',
        'suframa',
        'email',
        'telefone',
        'cep',
        'logradouro',
        'numero',
        'complemento',
        'bairro',
        'municipio',
        'municipio_ibge',
        'uf',
        'serie_nfe_default',
        'ativa',
    ];

    protected function casts(): array
    {
        return [
            'crt' => 'integer',
            'serie_nfe_default' => 'integer',
            'ativa' => 'boolean',
            'cnaes_secundarios' => 'array',
        ];
    }
}

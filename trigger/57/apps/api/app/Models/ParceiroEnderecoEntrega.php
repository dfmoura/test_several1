<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Endereço de entrega alternativo do cliente (ADR-024). */
class ParceiroEnderecoEntrega extends Model
{
    public const CAMPOS = [
        'apelido',
        'recebedor',
        'telefone',
        'cep',
        'logradouro',
        'numero',
        'complemento',
        'bairro',
        'municipio',
        'municipio_ibge',
        'uf',
    ];

    protected $table = 'parceiro_enderecos_entrega';

    protected $fillable = [
        'parceiro_id',
        'apelido',
        'recebedor',
        'telefone',
        'cep',
        'logradouro',
        'numero',
        'complemento',
        'bairro',
        'municipio',
        'municipio_ibge',
        'uf',
        'preferido',
    ];

    protected function casts(): array
    {
        return ['preferido' => 'boolean'];
    }

    public function parceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class);
    }

    /** @return array<string, mixed> */
    public function toOut(): array
    {
        return ['id' => $this->id, ...$this->only(self::CAMPOS), 'preferido' => (bool) $this->preferido];
    }

    /** @return array<string, mixed> */
    public function snapshot(): array
    {
        return ['id' => $this->id, ...$this->only(self::CAMPOS)];
    }
}

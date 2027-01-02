<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Demanda do backlog da instalação (ADR-031).
 * Início = iniciado_em; fim = concluido_em; tempo = diferença.
 */
class BacklogItem extends Model
{
    protected $table = 'backlog_itens';

    protected $fillable = [
        'codigo',
        'demanda',
        'iniciado_em',
        'concluido_em',
        'observacao_conclusao',
    ];

    protected function casts(): array
    {
        return [
            'iniciado_em' => 'datetime',
            'concluido_em' => 'datetime',
        ];
    }

    public function isConcluido(): bool
    {
        return $this->concluido_em !== null;
    }
}

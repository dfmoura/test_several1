<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegracaoCredencial extends Model
{
    public const PROVEDOR_SUPERFRETE = 'SUPERFRETE';

    public const PROVEDOR_INTER = 'INTER_COBRANCA';

    protected $table = 'integracao_credenciais';

    protected $fillable = [
        'provedor',
        'driver',
        'implantado',
        'payload_cipher',
        'meta',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'implantado' => 'boolean',
            'meta' => 'array',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}

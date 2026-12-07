<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LicencaFatura extends Model
{
    public const STATUS_ABERTA = 'ABERTA';

    public const STATUS_PAGA = 'PAGA';

    public const STATUS_CANCELADA = 'CANCELADA';

    protected $table = 'licenca_faturas';

    protected $fillable = [
        'codigo',
        'competencia',
        'vencimento',
        'status',
        'total',
        'inclui_implantacao',
        'inter_codigo_solicitacao',
        'inter_txid',
        'pix_copia_cola',
        'linha_digitavel',
        'qr_url',
        'pix_qr_base64',
        'emitida_em',
        'paga_em',
        'payload_json',
        'criado_por_user_id',
    ];

    protected function casts(): array
    {
        return [
            'vencimento' => 'date',
            'total' => 'decimal:2',
            'inclui_implantacao' => 'boolean',
            'emitida_em' => 'datetime',
            'paga_em' => 'datetime',
            'payload_json' => 'array',
        ];
    }

    public function itens(): HasMany
    {
        return $this->hasMany(LicencaFaturaItem::class, 'licenca_fatura_id')->orderBy('ordem');
    }

    public function vencida(?\DateTimeInterface $hoje = null): bool
    {
        if ($this->status !== self::STATUS_ABERTA) {
            return false;
        }

        $ref = $hoje ? \Illuminate\Support\Carbon::instance($hoje)->startOfDay() : now()->startOfDay();

        return $this->vencimento->lt($ref);
    }
}

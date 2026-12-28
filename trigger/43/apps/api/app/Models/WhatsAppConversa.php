<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WhatsAppConversa extends Model
{
    use BelongsToEmpresa;

    protected $table = 'whatsapp_conversas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'estado' => 'array',
            'pausado_ate' => 'datetime',
            'ultima_mensagem_em' => 'datetime',
        ];
    }

    public function pausada(): bool
    {
        return $this->pausado_ate !== null && $this->pausado_ate->isFuture();
    }

    public function pausar(string $motivo): void
    {
        $horas = max(1, (int) config('erp.whatsapp_atendimento.pausa_horas', 12));
        $this->pausado_ate = now()->addHours($horas);
        $this->pausa_motivo = $motivo;
        $this->save();
    }

    public function retomar(): void
    {
        $this->pausado_ate = null;
        $this->pausa_motivo = null;
        $this->sessao = (string) \Illuminate\Support\Str::uuid();
        $this->passo = 'inicio';
        $this->estado = [];
        $this->parceiro_id = null;
        $this->save();
    }

    public function parceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class);
    }

    public function mensagens(): HasMany
    {
        return $this->hasMany(WhatsAppMensagem::class, 'conversa_id');
    }
}

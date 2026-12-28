<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WhatsAppMensagem extends Model
{
    use BelongsToEmpresa;

    public const AUTOR_CLIENTE = 'cliente';

    public const AUTOR_ATENDIMENTO = 'atendimento';

    public const AUTOR_EQUIPE = 'equipe';

    protected $table = 'whatsapp_mensagens';

    protected $guarded = ['id'];

    public function conversa(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConversa::class, 'conversa_id');
    }
}

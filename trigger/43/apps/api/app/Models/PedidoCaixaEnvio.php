<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PedidoCaixaEnvio extends Model
{
    public const ORIGEM_REVENDA = 'REVENDA';

    public const ORIGEM_MISTO = 'MISTO';

    protected $table = 'pedido_caixas_envio';

    protected $fillable = [
        'empresa_id',
        'pedido_id',
        'pedido_item_id',
        'caixa_produto_id',
        'sequencia',
        'codigo',
        'origem',
        'qtde',
        'unidade',
        'conteudo',
        'qr_token',
    ];

    protected function casts(): array
    {
        return [
            'sequencia' => 'integer',
            'qtde' => 'decimal:4',
            'conteudo' => 'array',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    public function pedidoItem(): BelongsTo
    {
        return $this->belongsTo(PedidoItem::class, 'pedido_item_id');
    }

    public function caixaProduto(): BelongsTo
    {
        return $this->belongsTo(Produto::class, 'caixa_produto_id');
    }

    public function ensureQrToken(): string
    {
        if (is_string($this->qr_token) && $this->qr_token !== '') {
            return $this->qr_token;
        }

        $this->qr_token = bin2hex(random_bytes(16));
        $this->save();

        return $this->qr_token;
    }

    public function qrPayload(): string
    {
        return 'CX:'.$this->empresa_id.':'.$this->id.':'.$this->ensureQrToken();
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PreOrcamento extends Model
{
    use BelongsToEmpresa;

    public const STATUS_ABERTO = 'ABERTO';

    public const STATUS_EM_ATENDIMENTO = 'EM_ATENDIMENTO';

    public const STATUS_CONVERTIDO = 'CONVERTIDO';

    public const STATUS_CANCELADO = 'CANCELADO';

    /** @var list<string> */
    public const STATUSES = [
        self::STATUS_ABERTO,
        self::STATUS_EM_ATENDIMENTO,
        self::STATUS_CONVERTIDO,
        self::STATUS_CANCELADO,
    ];

    protected $fillable = [
        'empresa_id',
        'codigo',
        'parceiro_id',
        'orcamento_id',
        'status',
        'origem',
        'conversa_ref',
        'whatsapp',
        'contato_nome',
        'uso_etiqueta',
        'tamanho_texto',
        'largura_mm',
        'altura_mm',
        'quantidade',
        'quantidade_unidade',
        'quantidade_texto',
        'material',
        'cores',
        'acabamento',
        'acabamento_texto',
        'itens',
        'quantidade_rolos',
        'etiq_por_rolo',
        'arte_path',
        'arte_mime',
        'arte_nome',
        'arte_link',
        'texto_original',
        'pendencias',
        'cadastro_snapshot',
        'conversa_snapshot',
        'assumido_em',
        'assumido_por',
    ];

    protected function casts(): array
    {
        return [
            'largura_mm' => 'decimal:2',
            'altura_mm' => 'decimal:2',
            'quantidade' => 'integer',
            'cores' => 'integer',
            'acabamento' => 'boolean',
            'itens' => 'array',
            'quantidade_rolos' => 'integer',
            'etiq_por_rolo' => 'integer',
            'pendencias' => 'array',
            'cadastro_snapshot' => 'array',
            'conversa_snapshot' => 'array',
            'assumido_em' => 'datetime',
        ];
    }

    public function parceiro(): BelongsTo
    {
        return $this->belongsTo(Parceiro::class);
    }

    public function orcamento(): BelongsTo
    {
        return $this->belongsTo(Orcamento::class);
    }
}

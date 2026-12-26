<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEmpresa;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Operação fiscal de saída (OFIS-) — ADR_PERFIL_FISCAL_OPERACAO.
 * Não confundir com naturezas_gerenciais (NAT) nem produto_grupos.natureza.
 */
class OperacaoFiscal extends Model
{
    use BelongsToEmpresa;
    use SoftDeletes;

    public const FINALIDADE_VENDA_PA = 'VENDA_PA';

    public const FINALIDADE_VENDA_REV = 'VENDA_REV';

    public const FINALIDADE_REMESSA_CONSERTO = 'REMESSA_CONSERTO';

    /** @var list<string> */
    public const FINALIDADES = [
        self::FINALIDADE_VENDA_PA,
        self::FINALIDADE_VENDA_REV,
        self::FINALIDADE_REMESSA_CONSERTO,
    ];

    /** Finalidades da NF-e de venda — go-live e checklist do FAT. */
    public const FINALIDADES_VENDA = [
        self::FINALIDADE_VENDA_PA,
        self::FINALIDADE_VENDA_REV,
    ];

    protected $table = 'operacoes_fiscais';

    protected $fillable = [
        'empresa_id',
        'codigo',
        'nome',
        'finalidade',
        'nat_op',
        'cfop_interno',
        'cfop_interestadual',
        'ativo',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function perfis(): HasMany
    {
        return $this->hasMany(PerfilFiscal::class, 'operacao_fiscal_id');
    }
}

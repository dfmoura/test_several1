<?php

namespace App\Models;

use App\Models\Concerns\BelongsToEmpresa;
use App\Support\PadraoDecimal;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Perfil fiscal por EMP + operação + vigência — ADR_PERFIL_FISCAL_OPERACAO.
 * Resolução: NCM exceção > grupo tributário > default operação > FiscalSaidaDefaults.
 */
class PerfilFiscal extends Model
{
    use BelongsToEmpresa;

    protected $table = 'perfis_fiscais';

    protected $fillable = [
        'empresa_id',
        'operacao_fiscal_id',
        'vigencia_inicio',
        'vigencia_fim',
        'ativo',
        'aplica_crt',
        'csosn',
        'cst_icms',
        'p_icms',
        'mod_bc',
        'cst_pis',
        'p_pis',
        'cst_cofins',
        'p_cofins',
        'cst_ipi',
        'c_enq',
        'p_ipi',
        'base_legal_icms',
        'grupo_tributario',
        'ncm',
    ];

    protected function casts(): array
    {
        return [
            'vigencia_inicio' => 'date',
            'vigencia_fim' => 'date',
            'ativo' => 'boolean',
            'aplica_crt' => 'array',
            'p_icms' => 'decimal:'.PadraoDecimal::SCALE_PERCENT,
            'p_pis' => 'decimal:'.PadraoDecimal::SCALE_PERCENT,
            'p_cofins' => 'decimal:'.PadraoDecimal::SCALE_PERCENT,
            'p_ipi' => 'decimal:'.PadraoDecimal::SCALE_PERCENT,
            'mod_bc' => 'integer',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function operacao(): BelongsTo
    {
        return $this->belongsTo(OperacaoFiscal::class, 'operacao_fiscal_id');
    }

    public function aplicaCrt(int $crt): bool
    {
        $lista = $this->aplica_crt;
        if (! is_array($lista)) {
            return false;
        }

        return in_array($crt, array_map('intval', $lista), true);
    }

    public function ehDefaultOperacao(): bool
    {
        $ncm = preg_replace('/\D/', '', (string) ($this->ncm ?? '')) ?: '';
        $grupo = trim((string) ($this->grupo_tributario ?? ''));

        return $ncm === '' && $grupo === '';
    }
}

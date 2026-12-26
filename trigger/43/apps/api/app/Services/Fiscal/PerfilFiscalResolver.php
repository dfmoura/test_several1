<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\OperacaoFiscal;
use App\Models\PerfilFiscal;
use App\Models\Produto;
use App\Services\Cadastros\EmpresaFiscalRules;
use App\Support\PadraoDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Resolve CFOP/CST/CSOSN/alíquotas de saída — ADR_PERFIL_FISCAL_OPERACAO Fase 1.
 * Ordem: NCM exceção > grupo tributário > default operação > FiscalSaidaDefaults.
 */
class PerfilFiscalResolver
{
    /**
     * Só CRT 3 (regime normal) exige perfil CST completo.
     * CRT 1/2/4 usam CSOSN canônico — sem inventar alíquota.
     */
    public function exigePerfilConfigurado(Empresa $empresa): bool
    {
        return EmpresaFiscalRules::isCrtRegimeNormal((int) ($empresa->crt ?? 0));
    }

    /**
     * @return array{
     *   fonte: 'perfil'|'defaults',
     *   operacao_codigo: ?string,
     *   nat_op: string,
     *   cfop: string,
     *   csosn: ?string,
     *   cst_icms: ?string,
     *   p_icms: string,
     *   mod_bc: int,
     *   cst_pis: string,
     *   p_pis: string,
     *   cst_cofins: string,
     *   p_cofins: string,
     *   cst_ipi: ?string,
     *   c_enq: ?string,
     *   p_ipi: string,
     *   base_legal_icms: ?string,
     * }
     */
    public function paraItem(
        Empresa $empresa,
        ?string $familiaFiscal,
        ?Produto $produto,
        string $ufEmitente,
        string $ufDestino,
        ?CarbonInterface $em = null,
    ): array {
        $crt = (int) ($empresa->crt ?? 1);
        $em = $em ?? Carbon::today();
        $finalidade = FiscalSaidaDefaults::isRevenda($familiaFiscal)
            ? OperacaoFiscal::FINALIDADE_VENDA_REV
            : OperacaoFiscal::FINALIDADE_VENDA_PA;

        $op = $this->operacaoAtiva($empresa, $finalidade);
        $ncm = preg_replace('/\D/', '', (string) ($produto?->ncm ?? '')) ?: '';
        $ncm = strlen($ncm) === 8 ? $ncm : null;
        $grupo = trim((string) ($produto?->grupo_tributario ?? '')) ?: null;

        $perfil = null;
        if ($op !== null) {
            $perfil = $this->escolherPerfil(
                $this->candidatos($empresa, $op, $crt, $em),
                $ncm,
                $grupo,
            );
        }

        $interno = strtoupper(trim($ufEmitente)) === strtoupper(trim($ufDestino));
        $cfopSku = $produto?->cfop_saida_padrao;

        if ($perfil !== null && $op !== null) {
            $cfopOp = $interno ? $op->cfop_interno : $op->cfop_interestadual;
            $cfop = FiscalSaidaDefaults::cfopSaida($familiaFiscal, $ufEmitente, $ufDestino, $cfopSku ?: $cfopOp, $crt);

            return [
                'fonte' => 'perfil',
                'operacao_codigo' => $op->codigo,
                'nat_op' => (string) $op->nat_op,
                'cfop' => $cfop,
                'csosn' => $this->digitsOrNull($perfil->csosn, 3, 4),
                'cst_icms' => $this->digitsOrNull($perfil->cst_icms, 2, 3),
                'p_icms' => $this->pct($perfil->p_icms),
                'mod_bc' => (int) ($perfil->mod_bc ?? 3),
                'cst_pis' => $this->digitsOrNull($perfil->cst_pis, 2, 2) ?: FiscalSaidaDefaults::CST_PIS,
                'p_pis' => $this->pct($perfil->p_pis),
                'cst_cofins' => $this->digitsOrNull($perfil->cst_cofins, 2, 2) ?: FiscalSaidaDefaults::CST_COFINS,
                'p_cofins' => $this->pct($perfil->p_cofins),
                'cst_ipi' => $this->digitsOrNull($perfil->cst_ipi, 2, 2),
                'c_enq' => $this->digitsOrNull($perfil->c_enq, 3, 3),
                'p_ipi' => $this->pct($perfil->p_ipi),
                'base_legal_icms' => $this->textoOuNull($perfil->base_legal_icms),
            ];
        }

        return [
            'fonte' => 'defaults',
            'operacao_codigo' => null,
            'nat_op' => FiscalSaidaDefaults::natureza($familiaFiscal),
            'cfop' => FiscalSaidaDefaults::cfopSaida($familiaFiscal, $ufEmitente, $ufDestino, $cfopSku, $crt),
            'csosn' => $produto?->csosn ?: FiscalSaidaDefaults::CSOSN_SIMPLES,
            'cst_icms' => $this->digitsOrNull($produto?->cst_icms, 2, 3),
            'p_icms' => '0.0000',
            'mod_bc' => 3,
            'cst_pis' => $produto?->cst_pis ?: FiscalSaidaDefaults::CST_PIS,
            'p_pis' => '0.0000',
            'cst_cofins' => $produto?->cst_cofins ?: FiscalSaidaDefaults::CST_COFINS,
            'p_cofins' => '0.0000',
            'cst_ipi' => null,
            'c_enq' => null,
            'p_ipi' => '0.0000',
            'base_legal_icms' => null,
        ];
    }

    /**
     * Gate do emitente: VENDA_PA completa (produção). REV é checado no checklist por item.
     */
    public function perfilEmitenteCompleto(Empresa $empresa, ?CarbonInterface $em = null): bool
    {
        if (! $this->exigePerfilConfigurado($empresa)) {
            return true;
        }

        return $this->perfilFinalidadeCompleto($empresa, OperacaoFiscal::FINALIDADE_VENDA_PA, $em);
    }

    /**
     * Regime normal: CST ICMS + PIS/COFINS; IPI só em VENDA_PA; base legal se CST isento.
     */
    public function perfilFinalidadeCompleto(
        Empresa $empresa,
        string $finalidade,
        ?CarbonInterface $em = null,
    ): bool {
        if (! $this->exigePerfilConfigurado($empresa)) {
            return true;
        }

        if (! in_array($finalidade, OperacaoFiscal::FINALIDADES, true)) {
            return false;
        }

        $crt = (int) ($empresa->crt ?? 0);
        $em = $em ?? Carbon::today();
        $op = $this->operacaoAtiva($empresa, $finalidade);
        if ($op === null) {
            return false;
        }

        $perfil = $this->escolherPerfil(
            $this->candidatos($empresa, $op, $crt, $em),
            null,
            null,
        );

        if ($perfil === null || ! $perfil->ehDefaultOperacao()) {
            return false;
        }

        $cst = preg_replace('/\D/', '', (string) ($perfil->cst_icms ?? '')) ?: '';
        if (strlen($cst) !== 2 && strlen($cst) !== 3) {
            return false;
        }
        $cst2 = str_pad(substr($cst, -2), 2, '0', STR_PAD_LEFT);

        $cstPis = preg_replace('/\D/', '', (string) ($perfil->cst_pis ?? '')) ?: '';
        $cstCofins = preg_replace('/\D/', '', (string) ($perfil->cst_cofins ?? '')) ?: '';
        if (strlen($cstPis) !== 2 || strlen($cstCofins) !== 2) {
            return false;
        }

        if (in_array($cst2, ['40', '41', '50'], true)) {
            if ($this->textoOuNull($perfil->base_legal_icms) === null) {
                return false;
            }
        }

        if (in_array($finalidade, [
            OperacaoFiscal::FINALIDADE_VENDA_PA,
            OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO,
        ], true)) {
            $cstIpi = preg_replace('/\D/', '', (string) ($perfil->cst_ipi ?? '')) ?: '';
            $cEnq = preg_replace('/\D/', '', (string) ($perfil->c_enq ?? '')) ?: '';
            if (strlen($cstIpi) !== 2 || strlen($cEnq) !== 3) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tributação da remessa de conserto. Sem fallback de venda e sem inventar CST/CSOSN.
     *
     * @return array<string, mixed>|null
     */
    public function paraRemessa(Empresa $empresa, string $ufEmitente, string $ufDestino, ?CarbonInterface $em = null): ?array
    {
        $em = $em ?? Carbon::today();
        $crt = (int) ($empresa->crt ?? 1);
        $op = $this->operacaoAtiva($empresa, OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO);
        if ($op === null) {
            return null;
        }

        $perfil = $this->escolherPerfil($this->candidatos($empresa, $op, $crt, $em), null, null);
        if ($perfil === null) {
            return null;
        }

        $interno = strtoupper(trim($ufEmitente)) === strtoupper(trim($ufDestino));
        $ncm = preg_replace('/\D/', '', (string) ($perfil->ncm ?? '')) ?: '';

        return [
            'fonte' => 'perfil',
            'operacao_codigo' => $op->codigo,
            'nat_op' => (string) $op->nat_op,
            'cfop' => $interno ? (string) $op->cfop_interno : (string) $op->cfop_interestadual,
            'csosn' => $this->digitsOrNull($perfil->csosn, 3, 4),
            'cst_icms' => $this->digitsOrNull($perfil->cst_icms, 2, 3),
            'p_icms' => $this->pct($perfil->p_icms),
            'mod_bc' => (int) ($perfil->mod_bc ?? 3),
            'cst_pis' => $this->digitsOrNull($perfil->cst_pis, 2, 2),
            'p_pis' => $this->pct($perfil->p_pis),
            'cst_cofins' => $this->digitsOrNull($perfil->cst_cofins, 2, 2),
            'p_cofins' => $this->pct($perfil->p_cofins),
            'cst_ipi' => $this->digitsOrNull($perfil->cst_ipi, 2, 2),
            'c_enq' => $this->digitsOrNull($perfil->c_enq, 3, 3),
            'p_ipi' => $this->pct($perfil->p_ipi),
            'base_legal_icms' => $this->textoOuNull($perfil->base_legal_icms),
            'ncm' => strlen($ncm) === 8 ? $ncm : null,
        ];
    }

    private function textoOuNull(mixed $value): ?string
    {
        $t = trim((string) ($value ?? ''));

        return $t !== '' ? mb_substr($t, 0, 500) : null;
    }

    private function operacaoAtiva(Empresa $empresa, string $finalidade): ?OperacaoFiscal
    {
        return OperacaoFiscal::query()
            ->where('empresa_id', $empresa->id)
            ->where('finalidade', $finalidade)
            ->where('ativo', true)
            ->orderBy('id')
            ->first();
    }

    /**
     * @return list<PerfilFiscal>
     */
    private function candidatos(Empresa $empresa, OperacaoFiscal $op, int $crt, CarbonInterface $em): array
    {
        $dia = $em->toDateString();

        return PerfilFiscal::query()
            ->where('empresa_id', $empresa->id)
            ->where('operacao_fiscal_id', $op->id)
            ->where('ativo', true)
            ->whereDate('vigencia_inicio', '<=', $dia)
            ->where(function ($q) use ($dia) {
                $q->whereNull('vigencia_fim')->orWhereDate('vigencia_fim', '>=', $dia);
            })
            ->orderByDesc('id')
            ->get()
            ->filter(fn (PerfilFiscal $p) => $p->aplicaCrt($crt))
            ->values()
            ->all();
    }

    /**
     * @param  list<PerfilFiscal>  $candidatos
     */
    private function escolherPerfil(array $candidatos, ?string $ncm, ?string $grupo): ?PerfilFiscal
    {
        if ($candidatos === []) {
            return null;
        }

        if ($ncm !== null) {
            foreach ($candidatos as $p) {
                $pn = preg_replace('/\D/', '', (string) ($p->ncm ?? '')) ?: '';
                if ($pn === $ncm) {
                    return $p;
                }
            }
        }

        if ($grupo !== null) {
            foreach ($candidatos as $p) {
                $pn = preg_replace('/\D/', '', (string) ($p->ncm ?? '')) ?: '';
                if ($pn !== '') {
                    continue;
                }
                if (trim((string) ($p->grupo_tributario ?? '')) === $grupo) {
                    return $p;
                }
            }
        }

        foreach ($candidatos as $p) {
            if ($p->ehDefaultOperacao()) {
                return $p;
            }
        }

        return null;
    }

    private function digitsOrNull(mixed $value, int $min, int $max): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($value ?? '')) ?: '';
        if ($d === '' || strlen($d) < $min || strlen($d) > $max) {
            return null;
        }

        return $d;
    }

    private function pct(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '0.0000';
        }

        return PadraoDecimal::roundHalfUp((string) $value, PadraoDecimal::SCALE_PERCENT);
    }
}

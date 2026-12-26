<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\OperacaoFiscal;
use App\Models\PerfilFiscal;
use App\Services\Cadastros\EmpresaFiscalRules;
use App\Support\PadraoDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * CRUD / diagnóstico de perfil fiscal — ADR_PERFIL_FISCAL_OPERACAO Fase 1.
 */
class PerfilFiscalService
{
    public function __construct(
        private readonly PerfilFiscalSeedService $seed,
        private readonly PerfilFiscalResolver $resolver,
        private readonly AptidaoFiscalGoLiveService $aptidaoGoLive,
    ) {}

    /**
     * @return array{
     *   operacoes: list<array<string, mixed>>,
     *   perfis: list<array<string, mixed>>,
     *   diagnostico: array<string, mixed>,
     *   aptidao_go_live: array<string, mixed>
     * }
     */
    public function painel(Empresa $empresa): array
    {
        $this->seed->ensureCanonicos($empresa);

        $ops = OperacaoFiscal::query()
            ->where('empresa_id', $empresa->id)
            ->orderBy('finalidade')
            ->orderBy('id')
            ->get()
            ->map(fn (OperacaoFiscal $o) => $this->operacaoOut($o))
            ->all();

        $perfis = PerfilFiscal::query()
            ->with('operacao')
            ->where('empresa_id', $empresa->id)
            ->orderByDesc('vigencia_inicio')
            ->orderByDesc('id')
            ->get()
            ->map(fn (PerfilFiscal $p) => $this->perfilOut($p))
            ->all();

        return [
            'operacoes' => $ops,
            'perfis' => $perfis,
            'diagnostico' => $this->diagnostico($empresa),
            'aptidao_go_live' => $this->aptidaoGoLive->paraEmpresa($empresa),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function diagnostico(Empresa $empresa): array
    {
        $exige = $this->resolver->exigePerfilConfigurado($empresa);
        $completoPa = $this->resolver->perfilFinalidadeCompleto(
            $empresa,
            OperacaoFiscal::FINALIDADE_VENDA_PA,
        );
        $completoRev = $this->resolver->perfilFinalidadeCompleto(
            $empresa,
            OperacaoFiscal::FINALIDADE_VENDA_REV,
        );
        $completo = $completoPa;

        return [
            'crt' => (int) ($empresa->crt ?? 0),
            'regime' => $empresa->regime,
            'exige_perfil' => $exige,
            'perfil_completo' => $completo,
            'completo_venda_pa' => $completoPa,
            'completo_venda_rev' => $completoRev,
            'apto_emissao_regime' => ! $exige || $completo,
            'mensagem' => $this->mensagemDiagnostico(
                $exige,
                $completoPa,
                $completoRev,
                (int) ($empresa->crt ?? 0),
            ),
        ];
    }

    /**
     * Ativa/atualiza o perfil default de regime normal (CRT 3) para uma finalidade.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function upsertRegimeNormal(Empresa $empresa, array $data): array
    {
        $this->seed->ensureCanonicos($empresa);

        if (! EmpresaFiscalRules::isCrtRegimeNormal((int) ($empresa->crt ?? 0))) {
            throw ValidationException::withMessages([
                'finalidade' => 'Perfil CST de regime normal só se aplica a CRT 3. No Simples, a remessa usa CSOSN próprio.',
            ]);
        }

        $finalidade = (string) ($data['finalidade'] ?? OperacaoFiscal::FINALIDADE_VENDA_PA);
        if (! in_array($finalidade, OperacaoFiscal::FINALIDADES, true)) {
            throw ValidationException::withMessages([
                'finalidade' => 'Finalidade inválida (VENDA_PA, VENDA_REV ou REMESSA_CONSERTO).',
            ]);
        }

        $cst = preg_replace('/\D/', '', (string) ($data['cst_icms'] ?? '')) ?: '';
        if (strlen($cst) < 2 || strlen($cst) > 3) {
            throw ValidationException::withMessages([
                'cst_icms' => 'CST ICMS obrigatório (2 ou 3 dígitos) para regime normal.',
            ]);
        }

        $pIcms = array_key_exists('p_icms', $data) && $data['p_icms'] !== null && $data['p_icms'] !== ''
            ? PadraoDecimal::roundHalfUp((string) $data['p_icms'], PadraoDecimal::SCALE_PERCENT)
            : '0.0000';

        if (in_array($cst, ['00', '10', '20'], true) && bccomp($pIcms, '0', PadraoDecimal::SCALE_PERCENT) <= 0) {
            throw ValidationException::withMessages([
                'p_icms' => 'Alíquota ICMS obrigatória para CST '.$cst.'.',
            ]);
        }

        $cst2 = str_pad(substr($cst, -2), 2, '0', STR_PAD_LEFT);
        if (in_array($cst2, ['40', '41', '50'], true) && $this->baseLegalOuNull($data['base_legal_icms'] ?? null) === null) {
            throw ValidationException::withMessages([
                'base_legal_icms' => 'CST '.$cst2.' exige dispositivo legal (base legal) no perfil.',
            ]);
        }

        $cstIpi = $this->cst2OuNull($data['cst_ipi'] ?? null);
        $cEnq = $this->cEnqOuNull($data['c_enq'] ?? null);
        if ($finalidade === OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO) {
            $cstPis = preg_replace('/\D/', '', (string) ($data['cst_pis'] ?? '')) ?: '';
            $cstCofins = preg_replace('/\D/', '', (string) ($data['cst_cofins'] ?? '')) ?: '';
            if (strlen($cstPis) !== 2 || strlen($cstCofins) !== 2) {
                throw ValidationException::withMessages([
                    'cst_pis' => 'Remessa exige CST PIS/COFINS do parecer do contador. O ERP não copia o da venda.',
                ]);
            }
        }
        if (in_array($finalidade, [
            OperacaoFiscal::FINALIDADE_VENDA_PA,
            OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO,
        ], true)) {
            if ($cstIpi === null) {
                throw ValidationException::withMessages([
                    'cst_ipi' => 'Informe o CST IPI (2 dígitos). Para saída sem IPI use 53.',
                ]);
            }
            if ($cEnq === null) {
                throw ValidationException::withMessages([
                    'c_enq' => 'Informe o cEnq IPI (3 dígitos). Use 999 (Outros) só se o contador confirmar.',
                ]);
            }
        }

        $op = OperacaoFiscal::query()
            ->where('empresa_id', $empresa->id)
            ->where('finalidade', $finalidade)
            ->where('ativo', true)
            ->first();

        if ($op === null) {
            throw ValidationException::withMessages([
                'finalidade' => 'Operação fiscal canônica ausente — execute o seed.',
            ]);
        }

        if (isset($data['cfop_interno']) || isset($data['cfop_interestadual']) || isset($data['nat_op'])) {
            $op->fill([
                'cfop_interno' => isset($data['cfop_interno'])
                    ? (preg_replace('/\D/', '', (string) $data['cfop_interno']) ?: $op->cfop_interno)
                    : $op->cfop_interno,
                'cfop_interestadual' => isset($data['cfop_interestadual'])
                    ? (preg_replace('/\D/', '', (string) $data['cfop_interestadual']) ?: $op->cfop_interestadual)
                    : $op->cfop_interestadual,
                'nat_op' => isset($data['nat_op'])
                    ? mb_substr(trim((string) $data['nat_op']), 0, 60)
                    : $op->nat_op,
            ])->save();
        }

        $perfil = DB::transaction(function () use ($empresa, $op, $data, $cst, $pIcms) {
            $hoje = now()->toDateString();
            $aberto = PerfilFiscal::query()
                ->where('empresa_id', $empresa->id)
                ->where('operacao_fiscal_id', $op->id)
                ->whereNull('ncm')
                ->where(function ($q) {
                    $q->whereNull('grupo_tributario')->orWhere('grupo_tributario', '');
                })
                ->whereNull('vigencia_fim')
                ->get()
                ->first(fn (PerfilFiscal $p) => $p->aplicaCrt(3));

            if ($aberto) {
                $aberto->update([
                    'vigencia_fim' => $hoje,
                    'ativo' => false,
                ]);
            }

            return PerfilFiscal::query()->create([
                'empresa_id' => $empresa->id,
                'operacao_fiscal_id' => $op->id,
                'vigencia_inicio' => $data['vigencia_inicio'] ?? $hoje,
                'vigencia_fim' => null,
                'ativo' => array_key_exists('ativo', $data) ? (bool) $data['ativo'] : true,
                'aplica_crt' => [3],
                'csosn' => null,
                'cst_icms' => $cst,
                'p_icms' => $pIcms,
                'mod_bc' => isset($data['mod_bc']) ? (int) $data['mod_bc'] : 3,
                'cst_pis' => $this->cst2($data['cst_pis'] ?? ($op->finalidade === OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO ? '' : FiscalSaidaDefaults::CST_PIS)),
                'p_pis' => isset($data['p_pis'])
                    ? PadraoDecimal::roundHalfUp((string) $data['p_pis'], PadraoDecimal::SCALE_PERCENT)
                    : '0.0000',
                'cst_cofins' => $this->cst2($data['cst_cofins'] ?? ($op->finalidade === OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO ? '' : FiscalSaidaDefaults::CST_COFINS)),
                'p_cofins' => isset($data['p_cofins'])
                    ? PadraoDecimal::roundHalfUp((string) $data['p_cofins'], PadraoDecimal::SCALE_PERCENT)
                    : '0.0000',
                'cst_ipi' => $this->cst2OuNull($data['cst_ipi'] ?? null),
                'c_enq' => $this->cEnqOuNull($data['c_enq'] ?? null),
                'p_ipi' => isset($data['p_ipi']) && $data['p_ipi'] !== '' && $data['p_ipi'] !== null
                    ? PadraoDecimal::roundHalfUp((string) $data['p_ipi'], PadraoDecimal::SCALE_PERCENT)
                    : null,
                'base_legal_icms' => $this->baseLegalOuNull($data['base_legal_icms'] ?? null),
                'grupo_tributario' => null,
                'ncm' => null,
            ]);
        });

        $perfil->load('operacao');

        return [
            'perfil' => $this->perfilOut($perfil),
            'diagnostico' => $this->diagnostico($empresa->fresh()),
        ];
    }

    /**
     * CSOSN da remessa no Simples. Sem copiar o 102 da venda.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function upsertRemessaSimples(Empresa $empresa, array $data): array
    {
        $this->seed->ensureCanonicos($empresa);

        if (! EmpresaFiscalRules::isCrtSimples((int) ($empresa->crt ?? 0))) {
            throw ValidationException::withMessages([
                'csosn' => 'CSOSN da remessa vale para Simples/MEI. Regime normal usa o assistente CST.',
            ]);
        }

        $csosn = preg_replace('/\D/', '', (string) ($data['csosn'] ?? '')) ?: '';
        if (strlen($csosn) !== 3) {
            throw ValidationException::withMessages([
                'csosn' => 'Informe o CSOSN de 3 dígitos da remessa conforme o parecer do contador. O ERP não copia o CSOSN da venda.',
            ]);
        }

        $op = OperacaoFiscal::query()
            ->where('empresa_id', $empresa->id)
            ->where('finalidade', OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO)
            ->where('ativo', true)
            ->first();
        if ($op === null) {
            throw ValidationException::withMessages([
                'csosn' => 'Operação fiscal canônica da remessa ausente — execute o seed.',
            ]);
        }

        $perfil = DB::transaction(function () use ($empresa, $op, $csosn) {
            $hoje = now()->toDateString();
            $crts = [1, 2, 4];
            $aberto = PerfilFiscal::query()
                ->where('empresa_id', $empresa->id)
                ->where('operacao_fiscal_id', $op->id)
                ->whereNull('ncm')
                ->where(function ($q) {
                    $q->whereNull('grupo_tributario')->orWhere('grupo_tributario', '');
                })
                ->whereNull('vigencia_fim')
                ->get()
                ->first(fn (PerfilFiscal $p) => $p->aplicaCrt(1) || $p->aplicaCrt(2) || $p->aplicaCrt(4));

            if ($aberto) {
                $aberto->update([
                    'vigencia_fim' => $hoje,
                    'ativo' => false,
                ]);
            }

            return PerfilFiscal::query()->create([
                'empresa_id' => $empresa->id,
                'operacao_fiscal_id' => $op->id,
                'vigencia_inicio' => $hoje,
                'vigencia_fim' => null,
                'ativo' => true,
                'aplica_crt' => $crts,
                'csosn' => $csosn,
                'cst_icms' => null,
                'p_icms' => null,
                'mod_bc' => null,
                'cst_pis' => FiscalSaidaDefaults::CST_PIS,
                'p_pis' => '0.0000',
                'cst_cofins' => FiscalSaidaDefaults::CST_COFINS,
                'p_cofins' => '0.0000',
                'grupo_tributario' => null,
                'ncm' => null,
            ]);
        });

        $perfil->load('operacao');

        return [
            'perfil' => $this->perfilOut($perfil),
            'diagnostico' => $this->diagnostico($empresa->fresh()),
        ];
    }

    /**
     * @return array{operacoes_criadas: int, perfis_criados: int, diagnostico: array<string, mixed>}
     */
    public function seedCanonicos(Empresa $empresa): array
    {
        $result = $this->seed->ensureCanonicos($empresa);

        return [
            ...$result,
            'diagnostico' => $this->diagnostico($empresa),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function operacaoOut(OperacaoFiscal $o): array
    {
        return [
            'id' => $o->id,
            'codigo' => $o->codigo,
            'nome' => $o->nome,
            'finalidade' => $o->finalidade,
            'nat_op' => $o->nat_op,
            'cfop_interno' => $o->cfop_interno,
            'cfop_interestadual' => $o->cfop_interestadual,
            'ativo' => (bool) $o->ativo,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function perfilOut(PerfilFiscal $p): array
    {
        return [
            'id' => $p->id,
            'operacao_fiscal_id' => $p->operacao_fiscal_id,
            'operacao_codigo' => $p->operacao?->codigo,
            'operacao_finalidade' => $p->operacao?->finalidade,
            'vigencia_inicio' => optional($p->vigencia_inicio)->toDateString(),
            'vigencia_fim' => optional($p->vigencia_fim)->toDateString(),
            'ativo' => (bool) $p->ativo,
            'aplica_crt' => $p->aplica_crt,
            'csosn' => $p->csosn,
            'cst_icms' => $p->cst_icms,
            'p_icms' => $p->p_icms !== null ? (string) $p->p_icms : null,
            'mod_bc' => $p->mod_bc,
            'cst_pis' => $p->cst_pis,
            'p_pis' => $p->p_pis !== null ? (string) $p->p_pis : null,
            'cst_cofins' => $p->cst_cofins,
            'p_cofins' => $p->p_cofins !== null ? (string) $p->p_cofins : null,
            'cst_ipi' => $p->cst_ipi,
            'c_enq' => $p->c_enq,
            'p_ipi' => $p->p_ipi !== null ? (string) $p->p_ipi : null,
            'base_legal_icms' => $p->base_legal_icms,
            'grupo_tributario' => $p->grupo_tributario,
            'ncm' => $p->ncm,
            'eh_default' => $p->ehDefaultOperacao(),
        ];
    }

    private function mensagemDiagnostico(bool $exige, bool $completoPa, bool $completoRev, int $crt): string
    {
        if (! $exige) {
            return 'Simples Nacional (CRT 1/2) ou MEI (CRT 4): venda usa CSOSN 102 canônico. Remessa de conserto exige CSOSN próprio — o ERP não copia o da venda.';
        }
        if ($completoPa && $completoRev) {
            return 'Perfil fiscal de regime normal ativo para VENDA_PA e VENDA_REV (CRT '.$crt.').';
        }
        if ($completoPa) {
            return 'VENDA_PA apta (CRT '.$crt.'). Configure VENDA_REV no assistente antes de faturar revenda.';
        }

        return 'Regime normal (CRT '.$crt.') exige perfil com CST ICMS, PIS/COFINS, IPI (VENDA_PA) e base legal se CST 40/41/50 — Empresas → Perfil fiscal.';
    }

    private function cst2(mixed $value): string
    {
        $d = preg_replace('/\D/', '', (string) ($value ?? '')) ?: '';

        return strlen($d) === 2 ? $d : FiscalSaidaDefaults::CST_PIS;
    }

    private function cst2OuNull(mixed $value): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($value ?? '')) ?: '';

        return strlen($d) === 2 ? $d : null;
    }

    private function cEnqOuNull(mixed $value): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($value ?? '')) ?: '';

        return strlen($d) === 3 ? $d : null;
    }

    private function baseLegalOuNull(mixed $value): ?string
    {
        $t = trim((string) ($value ?? ''));

        return $t !== '' ? mb_substr($t, 0, 500) : null;
    }
}

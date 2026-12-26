<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\OperacaoFiscal;
use App\Models\PerfilFiscal;
use App\Services\Codigo\CodigoGenerator;
use Illuminate\Support\Facades\DB;

/**
 * Seed canônico Fase 1 — ADR_PERFIL_FISCAL_OPERACAO.
 * Simples (CRT 1/4) = comportamento atual de FiscalSaidaDefaults.
 * Lucro Real / CRT 3: operações existem; perfil de regime normal fica inativo até o contador configurar.
 */
class PerfilFiscalSeedService
{
    public function __construct(private readonly CodigoGenerator $codigos) {}

    /**
     * @return array{operacoes_criadas: int, perfis_criados: int}
     */
    public function ensureCanonicos(Empresa $empresa): array
    {
        return DB::transaction(function () use ($empresa) {
            $ops = 0;
            $perfis = 0;

            $pa = $this->ensureOperacao($empresa, OperacaoFiscal::FINALIDADE_VENDA_PA, [
                'nome' => 'Venda de produção do estabelecimento',
                'nat_op' => FiscalSaidaDefaults::NATUREZA_PA,
                'cfop_interno' => FiscalSaidaDefaults::CFOP_PA_INTERNO,
                'cfop_interestadual' => FiscalSaidaDefaults::CFOP_PA_INTERESTADUAL,
            ], $ops);

            $rev = $this->ensureOperacao($empresa, OperacaoFiscal::FINALIDADE_VENDA_REV, [
                'nome' => 'Venda de mercadoria de terceiros',
                'nat_op' => FiscalSaidaDefaults::NATUREZA_REV,
                'cfop_interno' => FiscalSaidaDefaults::CFOP_REV_INTERNO,
                'cfop_interestadual' => FiscalSaidaDefaults::CFOP_REV_INTERESTADUAL,
            ], $ops);

            $this->ensureOperacao($empresa, OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO, [
                'nome' => 'Remessa para conserto ou reparo',
                'nat_op' => 'Remessa para conserto ou reparo',
                'cfop_interno' => '5915',
                'cfop_interestadual' => '6915',
            ], $ops);

            $perfis += $this->ensurePerfilSimplesDefault($empresa, $pa);
            $perfis += $this->ensurePerfilSimplesDefault($empresa, $rev);

            return [
                'operacoes_criadas' => $ops,
                'perfis_criados' => $perfis,
            ];
        });
    }

    /**
     * @param  array{nome: string, nat_op: string, cfop_interno: string, cfop_interestadual: string}  $dados
     */
    private function ensureOperacao(Empresa $empresa, string $finalidade, array $dados, int &$criadas): OperacaoFiscal
    {
        $existente = OperacaoFiscal::query()
            ->where('empresa_id', $empresa->id)
            ->where('finalidade', $finalidade)
            ->first();

        if ($existente) {
            return $existente;
        }

        $criadas++;

        return OperacaoFiscal::query()->create([
            'empresa_id' => $empresa->id,
            'codigo' => $this->codigos->nextCode($empresa->id, 'OFIS'),
            'nome' => $dados['nome'],
            'finalidade' => $finalidade,
            'nat_op' => $dados['nat_op'],
            'cfop_interno' => $dados['cfop_interno'],
            'cfop_interestadual' => $dados['cfop_interestadual'],
            'ativo' => true,
        ]);
    }

    private function ensurePerfilSimplesDefault(Empresa $empresa, OperacaoFiscal $op): int
    {
        $crtsSimples = [1, 2, 4];

        $existe = PerfilFiscal::query()
            ->where('empresa_id', $empresa->id)
            ->where('operacao_fiscal_id', $op->id)
            ->whereNull('ncm')
            ->where(function ($q) {
                $q->whereNull('grupo_tributario')->orWhere('grupo_tributario', '');
            })
            ->get()
            ->first(fn (PerfilFiscal $p) => $p->aplicaCrt(1) || $p->aplicaCrt(2) || $p->aplicaCrt(4));

        if ($existe) {
            $atual = array_map('intval', is_array($existe->aplica_crt) ? $existe->aplica_crt : []);
            $faltam = array_values(array_diff($crtsSimples, $atual));
            if ($faltam !== []) {
                $existe->update([
                    'aplica_crt' => array_values(array_unique(array_merge($atual, $crtsSimples))),
                ]);
            }

            return 0;
        }

        PerfilFiscal::query()->create([
            'empresa_id' => $empresa->id,
            'operacao_fiscal_id' => $op->id,
            'vigencia_inicio' => now()->toDateString(),
            'vigencia_fim' => null,
            'ativo' => true,
            'aplica_crt' => $crtsSimples,
            'csosn' => FiscalSaidaDefaults::CSOSN_SIMPLES,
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

        return 1;
    }
}

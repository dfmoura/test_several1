<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\OperacaoFiscal;
use App\Services\Cadastros\EmpresaFiscalRules;
use App\Services\Fiscal\Sefaz\NfeAutorizacaoService;

/**
 * Checklist de aptidão go-live (Onda A) — consolida o que já existe.
 * Não inventa alíquota; não abre ST/Difal. ADR_PERFIL_FISCAL_OPERACAO Fase 1d.
 */
final class AptidaoFiscalGoLiveService
{
    public function __construct(
        private readonly PerfilFiscalResolver $perfil,
        private readonly PerfilFiscalSeedService $seed,
        private readonly NfeAutorizacaoService $nfeSefaz,
    ) {}

    /**
     * @return array{
     *   apto: bool,
     *   itens: list<array{id: string, ok: bool, obrigatorio: bool, titulo: string, detalhe: string}>,
     *   pendencias: list<string>,
     *   avisos: list<string>
     * }
     */
    public function paraEmpresa(Empresa $empresa): array
    {
        $this->seed->ensureCanonicos($empresa);

        $empEval = EmpresaFiscalRules::evaluate($empresa->attributesToFiscalArray());
        $exigePerfil = $this->perfil->exigePerfilConfigurado($empresa);
        $paOk = $this->perfil->perfilFinalidadeCompleto($empresa, OperacaoFiscal::FINALIDADE_VENDA_PA);
        $revOk = $this->perfil->perfilFinalidadeCompleto($empresa, OperacaoFiscal::FINALIDADE_VENDA_REV);
        $a1Ok = $this->nfeSefaz->a1Apto($empresa);
        $driver = strtolower((string) config('erp.nfe.driver', 'sefaz'));
        $fake = $driver === 'fake';
        $sefazOk = $fake || ($this->nfeSefaz->sefazDisponivel() && $a1Ok);

        $itens = [];

        $itens[] = $this->item(
            'emp_cadastro',
            (bool) $empEval['completo'],
            true,
            'Cadastro fiscal do emitente',
            $empEval['completo']
                ? 'CNPJ, IE, regime/CRT, CNAE e endereço OK.'
                : 'Pendente: '.implode('; ', $empEval['pendencias'] ?: ['completar ficha da EMP']),
        );

        $itens[] = $this->item(
            'emp_emissao_nfe',
            (bool) $empEval['apto_emissao_nfe'],
            true,
            'Emitente apto à NF-e',
            $empEval['apto_emissao_nfe']
                ? 'IE/status e venda ativa liberam emissão.'
                : 'Pendente: '.implode('; ', $empEval['pendencias_emissao'] ?: ['revisar IE e situação da EMP']),
        );

        if ($exigePerfil) {
            $itens[] = $this->item(
                'perfil_venda_pa',
                $paOk,
                true,
                'Perfil fiscal VENDA_PA (regime normal)',
                $paOk
                    ? 'CST/PIS/COFINS/IPI do perfil ativos.'
                    : 'Configure em Empresas → Perfil fiscal (parecer do contador).',
            );
            $itens[] = $this->item(
                'perfil_venda_rev',
                $revOk,
                false,
                'Perfil fiscal VENDA_REV',
                $revOk
                    ? 'Perfil de revenda ativo.'
                    : 'Opcional até faturar item REV — checklist bloqueia só com revenda no FAT.',
            );
        } else {
            $itens[] = $this->item(
                'perfil_simples',
                true,
                true,
                'Regime Simples/MEI (CSOSN)',
                'CRT '.((int) ($empresa->crt ?? 0)).' usa perfil canônico CSOSN 102 — sem alíquota inventada.',
            );
        }

        $itens[] = $this->item(
            'certificado_a1',
            $a1Ok || $fake,
            true,
            'Certificado A1',
            $fake
                ? 'NFE_DRIVER=fake (lab) — A1 dispensado neste ambiente.'
                : ($a1Ok
                    ? 'A1 apto no cofre da EMP.'
                    : 'Cadastre o A1 em Empresas → Certificado A1.'),
        );

        $itens[] = $this->item(
            'canal_nfe',
            $sefazOk,
            true,
            'Canal de emissão NF-e',
            $fake
                ? 'Driver fake ativo (autorização de teste).'
                : ($sefazOk
                    ? 'SEFAZ disponível com A1.'
                    : 'Ambiente SEFAZ indisponível ou A1 inapto.'),
        );

        $itens[] = $this->item(
            'compra_xml',
            true,
            false,
            'Compra: preferir XML na entrada',
            'Receber OC com XML (upload ou Caixa DF-e) para nascer o espelho fiscal. Sem XML o estoque/TIT seguem, mas o livro fica incompleto.',
        );

        $pendencias = [];
        $avisos = [];
        foreach ($itens as $item) {
            if ($item['ok']) {
                continue;
            }
            $linha = $item['titulo'].' — '.$item['detalhe'];
            if ($item['obrigatorio']) {
                $pendencias[] = $linha;
            } else {
                $avisos[] = $linha;
            }
        }

        $apto = $pendencias === [];

        return [
            'apto' => $apto,
            'itens' => $itens,
            'pendencias' => $pendencias,
            'avisos' => $avisos,
        ];
    }

    /**
     * @return array{id: string, ok: bool, obrigatorio: bool, titulo: string, detalhe: string}
     */
    private function item(string $id, bool $ok, bool $obrigatorio, string $titulo, string $detalhe): array
    {
        return [
            'id' => $id,
            'ok' => $ok,
            'obrigatorio' => $obrigatorio,
            'titulo' => $titulo,
            'detalhe' => $detalhe,
        ];
    }
}

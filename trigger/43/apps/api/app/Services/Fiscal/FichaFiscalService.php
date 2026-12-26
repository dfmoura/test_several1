<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\OperacaoFiscal;
use App\Models\PerfilFiscal;
use App\Models\Produto;
use App\Services\Cadastros\EmpresaCertificadoA1Service;
use App\Services\Cadastros\EmpresaFiscalRules;
use Illuminate\Support\Carbon;

/**
 * Foto só leitura do cadastro e da configuração fiscal da EMP.
 * Fonte da NF-e: PerfilFiscalResolver. Não inventa alíquota.
 * ADR_PERFIL_FISCAL_OPERACAO — posição atual do setup fiscal da EMP.
 */
final class FichaFiscalService
{
    private const NCM_FALTANDO_LIMITE = 40;

    public function __construct(
        private readonly PerfilFiscalService $perfil,
        private readonly PerfilFiscalResolver $resolver,
        private readonly EmpresaCertificadoA1Service $a1,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function paraEmpresa(Empresa $empresa): array
    {
        $painel = $this->perfil->painel($empresa);
        $hoje = Carbon::today();
        $crt = (int) ($empresa->crt ?? 0);
        $uf = strtoupper(trim((string) ($empresa->uf ?? ''))) ?: 'MG';
        $outraUf = $uf === 'SP' ? 'MG' : 'SP';
        $exigePerfil = $this->resolver->exigePerfilConfigurado($empresa);
        $emissao = $this->emissaoResolvida($empresa, $uf, $outraUf);
        $usaFallback = $exigePerfil && collect($emissao)->contains(
            fn (array $linha) => in_array($linha['finalidade'] ?? '', OperacaoFiscal::FINALIDADES_VENDA, true)
                && ($linha['fonte'] ?? '') === 'defaults',
        );

        $perfisVigentes = PerfilFiscal::query()
            ->with('operacao')
            ->where('empresa_id', $empresa->id)
            ->where('ativo', true)
            ->whereDate('vigencia_inicio', '<=', $hoje->toDateString())
            ->where(function ($q) use ($hoje) {
                $q->whereNull('vigencia_fim')->orWhereDate('vigencia_fim', '>=', $hoje->toDateString());
            })
            ->orderBy('operacao_fiscal_id')
            ->orderByDesc('id')
            ->get();

        $perfisEmissao = [];
        $perfisOutros = [];
        foreach ($perfisVigentes as $p) {
            $linha = $this->perfilLinha($p);
            if ($p->aplicaCrt($crt)) {
                $perfisEmissao[] = $linha;
            } else {
                $perfisOutros[] = $linha;
            }
        }

        $ncm = $this->coberturaNcm($empresa);
        $a1 = $this->a1Publico($empresa);
        $driver = strtolower((string) config('erp.nfe.driver', 'sefaz'));
        $fake = $driver === 'fake';
        $aptoGoLive = (bool) ($painel['aptidao_go_live']['apto'] ?? false);
        $aptoRegime = (bool) ($painel['diagnostico']['apto_emissao_regime'] ?? false);
        $ncmVendaOk = $ncm['venda']['pa']['faltando_total'] === 0
            && $ncm['venda']['rev']['faltando_total'] === 0;
        $apto = $aptoGoLive && $aptoRegime && ! $usaFallback && $ncmVendaOk;

        return [
            'gerado_em' => now('America/Sao_Paulo')->toIso8601String(),
            'situacao' => [
                'apto' => $apto,
                'frase' => $this->fraseSituacao($apto, $aptoGoLive, $aptoRegime, $usaFallback, $ncmVendaOk, $crt),
            ],
            'emitente' => $this->emitente($empresa),
            'diagnostico' => $painel['diagnostico'],
            'aptidao_go_live' => $painel['aptidao_go_live'],
            'operacoes' => array_values(array_filter(
                $painel['operacoes'],
                fn (array $op) => (bool) ($op['ativo'] ?? false),
            )),
            'nota_mista' => FiscalSaidaDefaults::NATUREZA_MISTA,
            'emissao' => $emissao,
            'emissao_mista' => $this->emissaoMista($emissao, $exigePerfil),
            'usa_fallback_defaults' => $usaFallback,
            'perfis_emissao' => $perfisEmissao,
            'perfis_outros_enquadramentos' => $perfisOutros,
            'a1' => $a1,
            'canal' => [
                'driver' => $driver,
                'fake' => $fake,
                'rotulo' => $fake
                    ? 'Laboratório (driver fake) — autorização de teste, sem SEFAZ real.'
                    : 'SEFAZ direto com A1 da EMP.',
            ],
            'ibs_cbs' => [
                'ano' => (int) now('America/Sao_Paulo')->format('Y'),
                'p_ibs_uf' => NfeIbsCbs::ALIQUOTA_UF,
                'p_ibs_mun' => NfeIbsCbs::ALIQUOTA_MUN,
                'p_cbs' => NfeIbsCbs::ALIQUOTA_CBS,
                'entra_vnf' => false,
                'nota' => 'Ano-teste 2026 (LC 214): destaque legal na NF-e. Não entra no valor da nota e não é escolha desta EMP.',
            ],
            'ncm' => $ncm,
            'compra' => [
                'xml_soberano' => true,
                'fonte_imposto' => 'XML da NF-e do fornecedor',
                'recalcula' => false,
                'espelho' => 'O espelho fiscal nasce ao receber a OC com XML (upload na OC ou Caixa de NF-e).',
                'sem_xml' => 'Sem XML, estoque e títulos seguem; o livro fiscal da compra fica incompleto.',
                'perfil_venda' => 'O perfil de venda da EMP não altera imposto de entrada.',
                'nota' => 'Posição atual: a compra copia o XML. O ERP não recalcula ICMS, PIS, COFINS nem IPI da entrada.',
            ],
            'limites' => [
                ['item' => 'ICMS-ST, DIFAL e FCP', 'situacao' => 'Não calculados neste setup'],
                ['item' => 'CFOP ou alíquota por UF / destinatário', 'situacao' => 'Sem matriz; só mesma UF e outra UF'],
                ['item' => 'Imposto percentual do orçamento', 'situacao' => 'Valor comercial; desligado da SEFAZ'],
                ['item' => 'SPED e obrigações acessórias', 'situacao' => 'Não gerados por este setup'],
                ['item' => 'IBS/CBS do Simples Nacional', 'situacao' => 'Fora deste recorte'],
                ['item' => 'Recálculo do XML de compra', 'situacao' => 'Não ocorre; o XML permanece soberano'],
                ['item' => 'Amolação de faca', 'situacao' => 'Ciclo no mapa. Remessa 5915/6915 só com perfil REMESSA_CONSERTO. Retorno 5916/6916 e NFS-e ficam nas caixas, sem estoque e sem OC'],
            ],
            'leitura' => 'Na emissão, CFOP, CST/CSOSN e alíquotas saem do perfil da operação. O SKU guarda NCM. Sem perfil de regime normal, o motor só usa fallback de Simples e a emissão CRT 3 permanece bloqueada.',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function emissaoResolvida(Empresa $empresa, string $uf, string $outraUf): array
    {
        $casos = [
            ['finalidade' => OperacaoFiscal::FINALIDADE_VENDA_PA, 'familia' => 'PA', 'destino' => 'mesma_uf', 'uf_destino' => $uf],
            ['finalidade' => OperacaoFiscal::FINALIDADE_VENDA_PA, 'familia' => 'PA', 'destino' => 'outra_uf', 'uf_destino' => $outraUf],
            ['finalidade' => OperacaoFiscal::FINALIDADE_VENDA_REV, 'familia' => 'REV', 'destino' => 'mesma_uf', 'uf_destino' => $uf],
            ['finalidade' => OperacaoFiscal::FINALIDADE_VENDA_REV, 'familia' => 'REV', 'destino' => 'outra_uf', 'uf_destino' => $outraUf],
        ];

        $out = [];
        foreach ($casos as $caso) {
            $trib = $this->resolver->paraItem(
                $empresa,
                $caso['familia'],
                null,
                $uf,
                $caso['uf_destino'],
            );
            $out[] = [
                'finalidade' => $caso['finalidade'],
                'familia' => $caso['familia'],
                'destino' => $caso['destino'],
                'uf_destino' => $caso['uf_destino'],
                'fonte' => $trib['fonte'],
                'operacao_codigo' => $trib['operacao_codigo'],
                'nat_op' => $trib['nat_op'],
                'cfop' => $trib['cfop'],
                'csosn' => $trib['csosn'],
                'cst_icms' => $trib['cst_icms'],
                'p_icms' => $trib['p_icms'],
                'mod_bc' => $trib['mod_bc'],
                'cst_pis' => $trib['cst_pis'],
                'p_pis' => $trib['p_pis'],
                'cst_cofins' => $trib['cst_cofins'],
                'p_cofins' => $trib['p_cofins'],
                'cst_ipi' => $trib['cst_ipi'],
                'c_enq' => $trib['c_enq'],
                'p_ipi' => $trib['p_ipi'],
                'base_legal_icms' => $trib['base_legal_icms'],
            ];
        }

        foreach (
            [
                ['destino' => 'mesma_uf', 'uf_destino' => $uf],
                ['destino' => 'outra_uf', 'uf_destino' => $outraUf],
            ] as $caso
        ) {
            $trib = $this->resolver->paraRemessa($empresa, $uf, $caso['uf_destino']);
            $out[] = [
                'finalidade' => OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO,
                'familia' => 'FACA',
                'destino' => $caso['destino'],
                'uf_destino' => $caso['uf_destino'],
                'fonte' => $trib['fonte'] ?? 'pendente',
                'operacao_codigo' => $trib['operacao_codigo'] ?? null,
                'nat_op' => $trib['nat_op'] ?? 'Remessa para conserto ou reparo',
                'cfop' => $trib['cfop'] ?? ($caso['destino'] === 'mesma_uf' ? '5915' : '6915'),
                'csosn' => $trib['csosn'] ?? null,
                'cst_icms' => $trib['cst_icms'] ?? null,
                'p_icms' => $trib['p_icms'] ?? '0.0000',
                'mod_bc' => $trib['mod_bc'] ?? 3,
                'cst_pis' => $trib['cst_pis'] ?? '',
                'p_pis' => $trib['p_pis'] ?? '0.0000',
                'cst_cofins' => $trib['cst_cofins'] ?? '',
                'p_cofins' => $trib['p_cofins'] ?? '0.0000',
                'cst_ipi' => $trib['cst_ipi'] ?? null,
                'c_enq' => $trib['c_enq'] ?? null,
                'p_ipi' => $trib['p_ipi'] ?? '0.0000',
                'base_legal_icms' => $trib['base_legal_icms'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * Posição atual da venda mista: uma NF-e, CFOP/imposto no item, natOp do conjunto.
     * Usa as mesmas linhas do resolver já expostas em `emissao`.
     *
     * @param  list<array<string, mixed>>  $emissao
     * @return array<string, mixed>
     */
    private function emissaoMista(array $emissao, bool $exigePerfil): array
    {
        $porDestino = [];
        foreach ($emissao as $linha) {
            if (! in_array($linha['finalidade'] ?? '', OperacaoFiscal::FINALIDADES_VENDA, true)) {
                continue;
            }
            $porDestino[$linha['destino']][] = $linha;
        }

        $destinos = [];
        foreach (['mesma_uf', 'outra_uf'] as $destino) {
            $itens = $porDestino[$destino] ?? [];
            $familias = array_map(fn (array $l) => (string) ($l['familia'] ?? ''), $itens);
            $fallback = (string) (($itens[0]['nat_op'] ?? '') ?: '');
            $rev = collect($itens)->first(fn (array $l) => ($l['finalidade'] ?? '') === OperacaoFiscal::FINALIDADE_VENDA_REV);
            $pa = collect($itens)->first(fn (array $l) => ($l['finalidade'] ?? '') === OperacaoFiscal::FINALIDADE_VENDA_PA);
            $revSemPerfil = $exigePerfil && (($rev['fonte'] ?? '') !== 'perfil');
            $paSemPerfil = $exigePerfil && (($pa['fonte'] ?? '') !== 'perfil');

            $destinos[] = [
                'destino' => $destino,
                'uf_destino' => (string) (($itens[0]['uf_destino'] ?? '') ?: ''),
                'nat_op' => FiscalSaidaDefaults::naturezaDoConjunto($familias, $fallback),
                'itens' => $itens,
                'bloqueios' => array_values(array_filter([
                    $paSemPerfil ? 'Perfil VENDA_PA incompleto — CRT 3 não emite.' : null,
                    $revSemPerfil ? 'Perfil VENDA_REV incompleto — item de revenda bloqueia a NF-e mista.' : null,
                ])),
            ];
        }

        return [
            'documento' => 'Uma NF-e',
            'nat_op' => FiscalSaidaDefaults::NATUREZA_MISTA,
            'regra' => 'Pedido com produção e revenda sai em uma NF-e. CFOP e impostos ficam no item, cada um com o perfil da família. A natureza do cabeçalho descreve o conjunto. SKU PA ou REV sem NCM de 8 dígitos bloqueia esse item.',
            'destinos' => $destinos,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function emitente(Empresa $empresa): array
    {
        $eval = EmpresaFiscalRules::evaluate($empresa->attributesToFiscalArray());

        return [
            'id' => $empresa->id,
            'codigo' => $empresa->codigo,
            'razao_social' => $empresa->razao_social,
            'nome_fantasia' => $empresa->nome_fantasia,
            'cnpj' => $empresa->cnpj,
            'ie' => $empresa->ie,
            'ie_status' => $empresa->ie_status,
            'im' => $empresa->im,
            'iest' => $empresa->iest,
            'cnae' => $empresa->cnae,
            'uf' => $empresa->uf,
            'municipio' => $empresa->municipio,
            'regime' => $empresa->regime,
            'crt' => $empresa->crt !== null ? (int) $empresa->crt : null,
            'regime_desde' => optional($empresa->regime_desde)?->toDateString(),
            'venda_ativa' => (bool) $empresa->venda_ativa,
            'situacao' => $empresa->situacao,
            'cadastro_completo' => (bool) ($eval['completo'] ?? false),
            'apto_emissao_nfe' => (bool) ($eval['apto_emissao_nfe'] ?? false),
            'pendencias' => $eval['pendencias'] ?? [],
            'pendencias_emissao' => $eval['pendencias_emissao'] ?? [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function perfilLinha(PerfilFiscal $p): array
    {
        return [
            'id' => $p->id,
            'operacao_codigo' => $p->operacao?->codigo,
            'operacao_finalidade' => $p->operacao?->finalidade,
            'vigencia_inicio' => optional($p->vigencia_inicio)->toDateString(),
            'vigencia_fim' => optional($p->vigencia_fim)->toDateString(),
            'aplica_crt' => $p->aplica_crt,
            'csosn' => $p->csosn,
            'cst_icms' => $p->cst_icms,
            'p_icms' => $p->p_icms !== null ? (string) $p->p_icms : null,
            'cst_pis' => $p->cst_pis,
            'p_pis' => $p->p_pis !== null ? (string) $p->p_pis : null,
            'cst_cofins' => $p->cst_cofins,
            'p_cofins' => $p->p_cofins !== null ? (string) $p->p_cofins : null,
            'cst_ipi' => $p->cst_ipi,
            'c_enq' => $p->c_enq,
            'p_ipi' => $p->p_ipi !== null ? (string) $p->p_ipi : null,
            'base_legal_icms' => $p->base_legal_icms,
            'eh_default' => $p->ehDefaultOperacao(),
            'ncm' => $p->ncm,
            'grupo_tributario' => $p->grupo_tributario,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function coberturaNcm(Empresa $empresa): array
    {
        $grupos = [
            'pa' => ['rotulo' => 'Produção (PA)', 'venda' => true, 'ncm_exigido' => true],
            'rev' => ['rotulo' => 'Revenda (REV)', 'venda' => true, 'ncm_exigido' => true],
            'mp' => ['rotulo' => 'Matéria-prima (MP)', 'venda' => false, 'ncm_exigido' => true],
            'emb' => ['rotulo' => 'Embalagem (EMB)', 'venda' => false, 'ncm_exigido' => true],
            'muc' => ['rotulo' => 'Uso e consumo (MUC)', 'venda' => false, 'ncm_exigido' => true],
            'fac' => ['rotulo' => 'Ferramental (FAC)', 'venda' => false, 'ncm_exigido' => true],
            'svc' => ['rotulo' => 'Serviço (SVC)', 'venda' => false, 'ncm_exigido' => false],
        ];

        $acc = [];
        foreach ($grupos as $key => $meta) {
            $acc[$key] = [
                'rotulo' => $meta['rotulo'],
                'ncm_exigido' => (bool) ($meta['ncm_exigido'] ?? true),
                'ativos' => 0,
                'com_ncm' => 0,
                'faltando_total' => 0,
                'faltando' => [],
            ];
        }

        $produtos = Produto::query()
            ->where('empresa_id', $empresa->id)
            ->where('situacao', 'ATIVO')
            ->orderBy('codigo')
            ->get(['codigo', 'familia', 'ncm']);

        foreach ($produtos as $produto) {
            $grupo = $this->grupoFamilia((string) $produto->familia);
            if ($grupo === null || ! isset($acc[$grupo])) {
                continue;
            }
            $acc[$grupo]['ativos']++;
            $ncm = preg_replace('/\D/', '', (string) ($produto->ncm ?? '')) ?: '';
            if (strlen($ncm) === 8) {
                $acc[$grupo]['com_ncm']++;

                continue;
            }
            if (! $acc[$grupo]['ncm_exigido']) {
                continue;
            }
            $acc[$grupo]['faltando_total']++;
            if (count($acc[$grupo]['faltando']) < self::NCM_FALTANDO_LIMITE) {
                $acc[$grupo]['faltando'][] = (string) $produto->codigo;
            }
        }

        return [
            'venda' => [
                'pa' => $acc['pa'],
                'rev' => $acc['rev'],
                'nota' => 'Famílias PA e REV vão na NF-e de venda. SKU sem NCM de 8 dígitos bloqueia a emissão desse item.',
                'efeito' => 'Bloqueia NF-e de venda',
            ],
            'cadastro' => [
                'mp' => $acc['mp'],
                'emb' => $acc['emb'],
                'muc' => $acc['muc'],
                'fac' => $acc['fac'],
                'svc' => $acc['svc'],
                'nota' => 'MP, EMB, MUC e FAC são cadastro de compra, estoque e ferramental. Falta de NCM aqui não bloqueia a NF-e de venda. Serviço (SVC) segue NFS-e e não exige NCM.',
                'efeito' => 'Não bloqueia NF-e de venda',
            ],
        ];
    }

    private function grupoFamilia(string $familia): ?string
    {
        $f = strtoupper(trim($familia));
        foreach (['REV', 'EMB', 'MUC', 'SVC', 'FAC', 'MP', 'PA'] as $prefixo) {
            if ($f === $prefixo || str_starts_with($f, $prefixo.'-')) {
                return strtolower($prefixo);
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function a1Publico(Empresa $empresa): array
    {
        $status = $this->a1->status($empresa);
        if ($status === null) {
            return [
                'cadastrado' => false,
                'apto_operacao' => false,
                'valido_ate' => null,
                'cnpj_bate_com_empresa' => null,
                'status' => null,
            ];
        }

        return [
            'cadastrado' => (bool) ($status['cadastrado'] ?? false),
            'apto_operacao' => (bool) ($status['apto_operacao'] ?? false),
            'valido_ate' => $status['valido_ate'] ?? null,
            'cnpj_bate_com_empresa' => $status['cnpj_bate_com_empresa'] ?? null,
            'status' => $status['status'] ?? null,
        ];
    }

    private function fraseSituacao(
        bool $apto,
        bool $aptoGoLive,
        bool $aptoRegime,
        bool $usaFallback,
        bool $ncmVendaOk,
        int $crt,
    ): string {
        $partes = [];
        if ($usaFallback || ! $aptoRegime) {
            $partes[] = 'Regime normal ainda sem perfil completo. A emissão CRT 3 permanece bloqueada até o perfil ser gravado.';
        }
        if (! $aptoGoLive) {
            $partes[] = 'Há pendências obrigatórias de aptidão.';
        }
        if (! $ncmVendaOk) {
            $partes[] = 'Há SKU PA/REV sem NCM de 8 dígitos — a NF-e desses itens fica bloqueada.';
        }
        if ($partes !== []) {
            return implode(' ', $partes);
        }
        if ($apto) {
            return 'Setup fiscal apto para o CRT '.$crt.'. A NF-e usa o perfil vigente desta EMP.';
        }

        return 'Conferir cadastro fiscal, perfil e certificado antes de emitir.';
    }
}

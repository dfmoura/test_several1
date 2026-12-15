<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\Produto;
use App\Services\Cadastros\ParceiroFiscalRules;
use App\Services\Fiscal\FiscalSaidaDefaults;
use App\Services\Fiscal\NfeEnderecoSchema;
use App\Services\Fiscal\NfeTextoSchema;
use App\Services\Fiscal\NfeVolumeNumeracao;
use App\Services\Fiscal\NfeIbsCbs;
use App\Services\Fiscal\NfeItemTexto;
use App\Services\Fiscal\FiscalSaidaTransporte;
use App\Services\Fiscal\NfeChaveAcesso;
use App\Services\Fiscal\NfePaQtdeModalidade;
use App\Services\Fiscal\PerfilFiscalResolver;
use App\Services\Producao\PaEmbalagemService;
use App\Support\PadraoDecimal;
use InvalidArgumentException;

/**
 * Monta XML NF-e 4.00 (infNFe) a partir do FAT — sem JSON Focus.
 */
final class NfeXmlBuilder
{
    public function __construct(
        private readonly PaEmbalagemService $embalagem,
        private readonly FiscalSaidaTransporte $transporte,
        private readonly NfePaQtdeModalidade $qtdeModo,
        private readonly PerfilFiscalResolver $perfilFiscal,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $itens
     * @param  array{serie: int, numero: int}  $num
     * @return array{xml: string, chave: string, cnf: string}
     */
    public function montar(
        Empresa $empresa,
        Parceiro $dest,
        Faturamento $fat,
        array $itens,
        array $num,
        int $tpAmb,
    ): array {
        $ufEmp = strtoupper(trim((string) $empresa->uf));
        $ufDest = strtoupper(trim((string) $dest->uf));
        $familia = (string) ($itens[0]['familia_fiscal'] ?? 'PA-ETQ');
        $cnpjEmp = str_pad(preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '0', 14, '0', STR_PAD_LEFT);
        $docDest = preg_replace('/\D/', '', (string) $dest->cnpj_cpf) ?: '';
        $ieDest = (string) (ParceiroFiscalRules::normalizeIe($dest->ie) ?? '');
        $indIe = (int) ($dest->ind_ie_dest ?: ParceiroFiscalRules::deriveIndIeDest($ieDest));
        $itens = \App\Services\Fiscal\ItensFiscaisNfe::aplicarDescontoDocumento(
            $itens,
            PadraoDecimal::roundHalfUp((string) ($fat->valor_desconto ?? '0'), PadraoDecimal::SCALE_MONEY)
        );
        $valorProd = $this->soma($itens);
        $valorDesc = $this->somaDesconto($itens);
        $valor = PadraoDecimal::roundHalfUp(
            bcsub($valorProd, $valorDesc, PadraoDecimal::SCALE_MONEY + 2),
            PadraoDecimal::SCALE_MONEY
        );
        $agoraSp = now()->timezone('America/Sao_Paulo');
        $dhEmi = $agoraSp->format('Y-m-d\TH:i:sP');
        $cNF = str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT);
        $serie = (int) $num['serie'];
        $nnf = (int) $num['numero'];
        $chave = NfeChaveAcesso::montar([
            'uf' => $ufEmp,
            'cnpj' => $cnpjEmp,
            'modelo' => '55',
            'serie' => $serie,
            'numero' => $nnf,
            'tipo_emissao' => 1,
            'codigo_numerico' => (int) $cNF,
            'ano' => (int) $agoraSp->year,
            'mes' => (int) $agoraSp->month,
        ]);

        $fat->loadMissing(['transportador', 'titulos', 'pedido']);
        $pedido = $fat->pedido_id
            ? ($fat->pedido ?? Pedido::query()->find((int) $fat->pedido_id))
            : null;
        $embs = $pedido instanceof Pedido
            ? $this->embalagem->confirmadasDoPedido($empresa, $pedido)
            : collect();
        $volTransp = $pedido instanceof Pedido
            ? $this->embalagem->volumesTransportePedido($empresa, $pedido)
            : null;
        $modoQtde = $this->qtdeModo->efetivo($fat, $empresa, $pedido instanceof Pedido ? $pedido : null);
        $modFrete = $this->modFrete($fat);
        $idDest = $ufEmp === $ufDest ? 1 : 2;
        $cMunFG = preg_replace('/\D/', '', (string) $empresa->ibge) ?: '0000000';
        $tribCabeca = $this->perfilFiscal->paraItem($empresa, $familia, null, $ufEmp, $ufDest);
        $natOp = $this->esc($tribCabeca['nat_op']);

        $dets = '';
        $n = 0;
        $ibsTot = ['vbc' => '0.00', 'vuf' => '0.00', 'vmun' => '0.00', 'vibs' => '0.00', 'vcbs' => '0.00'];
        $vNfTot = '0.00';
        $vIcmsTot = '0.00';
        $vBcIcmsTot = '0.00';
        foreach ($itens as $linha) {
            $n++;
            $aplicado = $this->qtdeModo->aplicarItem($linha, $embs, $modoQtde);
            $linha = $aplicado['linha'];
            $embTexto = $aplicado['inf_ad'];
            $produto = $this->produtoDaLinha($linha);
            $qtde = PadraoDecimal::roundHalfUp((string) $linha['qtde'], PadraoDecimal::SCALE_QTY);
            $bruto = PadraoDecimal::roundHalfUp((string) $linha['valor'], PadraoDecimal::SCALE_MONEY);
            $vDescItem = PadraoDecimal::roundHalfUp(
                (string) ($linha['valor_desconto'] ?? '0'),
                PadraoDecimal::SCALE_MONEY
            );
            // vUnCom derivado de vProd/qCom para passar cStat 629 (q*u ≈ vProd)
            $unit = $this->vUnComCompativel($qtde, $bruto);
            $un = strtoupper(trim((string) ($linha['unidade'] ?: $produto?->unidade_comercial ?: 'UN')));
            $trib = $this->perfilFiscal->paraItem(
                $empresa,
                (string) ($linha['familia_fiscal'] ?? $familia),
                $produto,
                $ufEmp,
                $ufDest,
            );
            $cfop = $trib['cfop'];
            $ncm = $this->ncm($produto);
            $csosn = $trib['csosn'] ?: ($produto?->csosn ?: FiscalSaidaDefaults::CSOSN_SIMPLES);
            $cstPis = $trib['cst_pis'] ?: FiscalSaidaDefaults::CST_PIS;
            $cstCofins = $trib['cst_cofins'] ?: FiscalSaidaDefaults::CST_COFINS;
            $origem = (int) ($produto?->origem ?? 0);
            $cProd = $this->esc($produto?->codigo ?: 'FAT'.$n);
            $xProd = $this->esc(NfeItemTexto::xProd(
                $produto?->descricao_fiscal,
                (string) ($linha['descricao_pedido'] ?? $linha['descricao'] ?? ''),
                $produto?->codigo
            ));
            $infAd = $embTexto ? '<infAdProd>'.$this->esc(mb_substr($embTexto, 0, 500)).'</infAdProd>' : '';
            $cest = preg_replace('/\D/', '', (string) ($produto?->cest ?? '')) ?: '';
            $cestXml = $cest !== '' ? '<CEST>'.$cest.'</CEST>' : '';
            $ean = preg_replace('/\D/', '', (string) ($produto?->gtin ?? '')) ?: '';
            $cEAN = $ean !== '' ? $ean : 'SEM GTIN';
            $vDescXml = bccomp($vDescItem, '0', PadraoDecimal::SCALE_MONEY) > 0
                ? '<vDesc>'.$vDescItem.'</vDesc>'
                : '';

            $baseIbs = PadraoDecimal::roundHalfUp(
                bcsub($bruto, $vDescItem, PadraoDecimal::SCALE_MONEY + 2),
                PadraoDecimal::SCALE_MONEY
            );
            $ibs = $this->ibsCbsItem($produto, $baseIbs);
            $ibsTot['vbc'] = $this->soma2($ibsTot['vbc'], $ibs['vbc']);
            $ibsTot['vuf'] = $this->soma2($ibsTot['vuf'], $ibs['vuf']);
            $ibsTot['vmun'] = $this->soma2($ibsTot['vmun'], $ibs['vmun']);
            $ibsTot['vibs'] = $this->soma2($ibsTot['vibs'], $ibs['vibs']);
            $ibsTot['vcbs'] = $this->soma2($ibsTot['vcbs'], $ibs['vcbs']);
            // NT 2025.002 VB01-10 / W60-10 — vNFTot = Σ vItem.
            $vItem = NfeIbsCbs::vItem($baseIbs, $ibs['vibs'], $ibs['vcbs'], $agoraSp);
            $vNfTot = $this->soma2($vNfTot, $vItem);

            $icms = $this->icmsXml($empresa, $origem, $csosn, $trib, $baseIbs);
            $vBcIcmsTot = $this->soma2($vBcIcmsTot, $icms['v_bc']);
            $vIcmsTot = $this->soma2($vIcmsTot, $icms['v_icms']);

            $dets .= '<det nItem="'.$n.'">'
                .'<prod>'
                .'<cProd>'.$cProd.'</cProd>'
                .'<cEAN>'.$cEAN.'</cEAN>'
                .'<xProd>'.$xProd.'</xProd>'
                .'<NCM>'.$ncm.'</NCM>'
                .$cestXml
                .'<CFOP>'.$cfop.'</CFOP>'
                .'<uCom>'.$this->esc($un).'</uCom>'
                .'<qCom>'.$qtde.'</qCom>'
                .'<vUnCom>'.$unit.'</vUnCom>'
                .'<vProd>'.$bruto.'</vProd>'
                // Ordem XSD prod: vProd → cEANTrib → uTrib → qTrib → vUnTrib → vDesc → indTot
                .'<cEANTrib>'.$cEAN.'</cEANTrib>'
                .'<uTrib>'.$this->esc($un).'</uTrib>'
                .'<qTrib>'.$qtde.'</qTrib>'
                .'<vUnTrib>'.$unit.'</vUnTrib>'
                .$vDescXml
                .'<indTot>1</indTot>'
                .'</prod>'
                .'<imposto>'
                .$icms['xml']
                .'<PIS><PISOutr><CST>'.$cstPis.'</CST><vBC>0.00</vBC><pPIS>0.00</pPIS><vPIS>0.00</vPIS></PISOutr></PIS>'
                .'<COFINS><COFINSOutr><CST>'.$cstCofins.'</CST><vBC>0.00</vBC><pCOFINS>0.00</pCOFINS><vCOFINS>0.00</vCOFINS></COFINSOutr></COFINS>'
                .$ibs['xml']
                .'</imposto>'
                .$infAd
                .'<vItem>'.$vItem.'</vItem>'
                .'</det>';
        }

        $destXml = $this->destXml($dest, $docDest, $ieDest, $indIe, $tpAmb);
        $emitXml = $this->emitXml($empresa, $cnpjEmp);
        $transpXml = $this->transpXml($fat, $modFrete, $volTransp);
        $pagXml = $this->pagXml($fat, $valor);
        $infCpl = $this->infAdicionais($fat);

        $infNFe = '<infNFe Id="NFe'.$chave.'" versao="4.00">'
            .'<ide>'
            .'<cUF>'.NfeChaveAcesso::cuf($ufEmp).'</cUF>'
            .'<cNF>'.$cNF.'</cNF>'
            .'<natOp>'.$natOp.'</natOp>'
            .'<mod>55</mod>'
            .'<serie>'.$serie.'</serie>'
            .'<nNF>'.$nnf.'</nNF>'
            .'<dhEmi>'.$dhEmi.'</dhEmi>'
            .'<tpNF>1</tpNF>'
            .'<idDest>'.$idDest.'</idDest>'
            .'<cMunFG>'.$cMunFG.'</cMunFG>'
            .'<tpImp>1</tpImp>'
            .'<tpEmis>1</tpEmis>'
            .'<cDV>'.substr($chave, -1).'</cDV>'
            .'<tpAmb>'.$tpAmb.'</tpAmb>'
            .'<finNFe>1</finNFe>'
            .'<indFinal>'.$this->indFinal($dest, $indIe).'</indFinal>'
            .'<indPres>'.FiscalSaidaDefaults::PRESENCA_COMPRADOR.'</indPres>'
            .'<procEmi>0</procEmi>'
            .'<verProc>FLEXOERP</verProc>'
            .'</ide>'
            .$emitXml
            .$destXml
            .$dets
            .'<total><ICMSTot>'
            .'<vBC>'.$vBcIcmsTot.'</vBC><vICMS>'.$vIcmsTot.'</vICMS><vICMSDeson>0.00</vICMSDeson>'
            .'<vFCP>0.00</vFCP><vBCST>0.00</vBCST><vST>0.00</vST><vFCPST>0.00</vFCPST><vFCPSTRet>0.00</vFCPSTRet>'
            .'<vProd>'.$valorProd.'</vProd><vFrete>0.00</vFrete><vSeg>0.00</vSeg><vDesc>'.$valorDesc.'</vDesc>'
            .'<vII>0.00</vII><vIPI>0.00</vIPI><vIPIDevol>0.00</vIPIDevol>'
            .'<vPIS>0.00</vPIS><vCOFINS>0.00</vCOFINS><vOutro>0.00</vOutro><vNF>'.$valor.'</vNF>'
            .'</ICMSTot>'
            .$this->ibsCbsTotXml($ibsTot)
            .'<vNFTot>'.$vNfTot.'</vNFTot>'
            .'</total>'
            .$transpXml
            .$pagXml
            .($infCpl !== '' ? '<infAdic><infCpl>'.$this->esc($infCpl).'</infCpl></infAdic>' : '')
            .'</infNFe>';

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<NFe xmlns="http://www.portalfiscal.inf.br/nfe">'.$infNFe.'</NFe>';

        return ['xml' => $xml, 'chave' => $chave, 'cnf' => $cNF];
    }

    /**
     * IBS/CBS do item — LC 214, ano-teste 2026: IBS UF 0,1% · IBS mun 0% · CBS 0,9%.
     * Não entra em vNF. CST/cClassTrib do SKU quando preenchidos.
     *
     * @return array{xml: string, vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string}
     */
    private function ibsCbsItem(?Produto $produto, string $vProd): array
    {
        $cst = preg_replace('/\D/', '', (string) ($produto?->cst_cbs ?? '')) ?: '000';
        $cst = str_pad(substr($cst, 0, 3), 3, '0', STR_PAD_LEFT);
        $classe = preg_replace('/\D/', '', (string) ($produto?->cclass_trib ?? '')) ?: '';
        if (strlen($classe) !== 6 || ! str_starts_with($classe, $cst)) {
            $classe = $cst.'001';
        }

        $calc = NfeIbsCbs::calcular($vProd, $produto?->aliquota_cbs);
        $pUf = $calc['p_uf'];
        $pMun = $calc['p_mun'];
        $pCbs = $calc['p_cbs'];
        $vBc = $calc['vbc'];
        $vUf = $calc['vuf'];
        $vMun = $calc['vmun'];
        $vIbs = $calc['vibs'];
        $vCbs = $calc['vcbs'];

        $xml = '<IBSCBS>'
            .'<CST>'.$cst.'</CST>'
            .'<cClassTrib>'.$classe.'</cClassTrib>'
            .'<gIBSCBS>'
            .'<vBC>'.$vBc.'</vBC>'
            .'<gIBSUF><pIBSUF>'.$pUf.'</pIBSUF><vIBSUF>'.$vUf.'</vIBSUF></gIBSUF>'
            .'<gIBSMun><pIBSMun>'.$pMun.'</pIBSMun><vIBSMun>'.$vMun.'</vIBSMun></gIBSMun>'
            .'<vIBS>'.$vIbs.'</vIBS>'
            .'<gCBS><pCBS>'.$pCbs.'</pCBS><vCBS>'.$vCbs.'</vCBS></gCBS>'
            .'</gIBSCBS>'
            .'</IBSCBS>';

        return [
            'xml' => $xml,
            'vbc' => $vBc,
            'vuf' => $vUf,
            'vmun' => $vMun,
            'vibs' => $vIbs,
            'vcbs' => $vCbs,
        ];
    }

    /**
     * @param  array{vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string}  $tot
     */
    private function ibsCbsTotXml(array $tot): string
    {
        $z = '0.00';

        return '<IBSCBSTot>'
            .'<vBCIBSCBS>'.$tot['vbc'].'</vBCIBSCBS>'
            .'<gIBS>'
            .'<gIBSUF><vDif>'.$z.'</vDif><vDevTrib>'.$z.'</vDevTrib><vIBSUF>'.$tot['vuf'].'</vIBSUF></gIBSUF>'
            .'<gIBSMun><vDif>'.$z.'</vDif><vDevTrib>'.$z.'</vDevTrib><vIBSMun>'.$tot['vmun'].'</vIBSMun></gIBSMun>'
            .'<vIBS>'.$tot['vibs'].'</vIBS>'
            .'<vCredPres>'.$z.'</vCredPres><vCredPresCondSus>'.$z.'</vCredPresCondSus>'
            .'</gIBS>'
            .'<gCBS>'
            .'<vDif>'.$z.'</vDif><vDevTrib>'.$z.'</vDevTrib><vCBS>'.$tot['vcbs'].'</vCBS>'
            .'<vCredPres>'.$z.'</vCredPres><vCredPresCondSus>'.$z.'</vCredPresCondSus>'
            .'</gCBS>'
            .'</IBSCBSTot>';
    }

    private function soma2(string $a, string $b): string
    {
        return $this->money(bcadd($a, $b, 8));
    }

    private function money(string $n): string
    {
        return PadraoDecimal::roundHalfUp($n, PadraoDecimal::SCALE_MONEY);
    }

    /**
     * CSOSN com CRT 1/4 (ou perfil sem CST). Regime normal: CST do perfil — sem CST 40 silencioso.
     *
     * @param  array<string, mixed>  $trib
     * @return array{xml: string, v_bc: string, v_icms: string}
     */
    private function icmsXml(Empresa $empresa, int $origem, string $csosn, array $trib, string $baseItem): array
    {
        $crt = (int) ($empresa->crt ?? 1);
        $cst = preg_replace('/\D/', '', (string) ($trib['cst_icms'] ?? '')) ?: '';
        $usaCsosn = in_array($crt, [1, 4], true) || ($cst === '' && ($trib['csosn'] ?? null));

        if ($usaCsosn && in_array($crt, [1, 4], true)) {
            $cod = preg_replace('/\D/', '', $csosn) ?: FiscalSaidaDefaults::CSOSN_SIMPLES;
            if (! in_array($cod, ['102', '103', '300', '400'], true)) {
                $cod = FiscalSaidaDefaults::CSOSN_SIMPLES;
            }

            return [
                'xml' => '<ICMS><ICMSSN102><orig>'.$origem.'</orig><CSOSN>'.$cod.'</CSOSN></ICMSSN102></ICMS>',
                'v_bc' => '0.00',
                'v_icms' => '0.00',
            ];
        }

        if ($cst === '') {
            throw new InvalidArgumentException(
                'Regime normal sem CST ICMS no perfil fiscal — ver ADR_PERFIL_FISCAL_OPERACAO.'
            );
        }

        $cst = str_pad(substr($cst, -2), 2, '0', STR_PAD_LEFT);
        $pIcms = PadraoDecimal::roundHalfUp((string) ($trib['p_icms'] ?? '0'), PadraoDecimal::SCALE_PERCENT);
        $modBc = (int) ($trib['mod_bc'] ?? 3);

        if (in_array($cst, ['40', '41', '50'], true)) {
            return [
                'xml' => '<ICMS><ICMS40><orig>'.$origem.'</orig><CST>'.$cst.'</CST></ICMS40></ICMS>',
                'v_bc' => '0.00',
                'v_icms' => '0.00',
            ];
        }

        $vBc = $this->money($baseItem);
        $vIcms = $this->money(bcmul($vBc, bcdiv($pIcms, '100', 8), 8));

        if ($cst === '00') {
            return [
                'xml' => '<ICMS><ICMS00>'
                    .'<orig>'.$origem.'</orig><CST>00</CST>'
                    .'<modBC>'.$modBc.'</modBC>'
                    .'<vBC>'.$vBc.'</vBC>'
                    .'<pICMS>'.$this->money($pIcms).'</pICMS>'
                    .'<vICMS>'.$vIcms.'</vICMS>'
                    .'</ICMS00></ICMS>',
                'v_bc' => $vBc,
                'v_icms' => $vIcms,
            ];
        }

        // Demais CSTs: ICMS90 com BC/alíquota do perfil (contador preenche).
        return [
            'xml' => '<ICMS><ICMS90>'
                .'<orig>'.$origem.'</orig><CST>'.$cst.'</CST>'
                .'<modBC>'.$modBc.'</modBC>'
                .'<vBC>'.$vBc.'</vBC>'
                .'<pICMS>'.$this->money($pIcms).'</pICMS>'
                .'<vICMS>'.$vIcms.'</vICMS>'
                .'</ICMS90></ICMS>',
            'v_bc' => $vBc,
            'v_icms' => $vIcms,
        ];
    }

    /** cStat 696 — não contribuinte (indIEDest 9) é consumidor final. */
    private function indFinal(Parceiro $dest, int $indIe): string
    {
        if ($indIe === 9 || $dest->consumidor_final) {
            return '1';
        }

        return '0';
    }

    private function emitXml(Empresa $empresa, string $cnpj): string
    {
        $ie = preg_replace('/\D/', '', (string) $empresa->ie) ?: '';
        $crt = (int) ($empresa->crt ?? 1);

        return '<emit>'
            .'<CNPJ>'.$cnpj.'</CNPJ>'
            .'<xNome>'.$this->esc(mb_substr((string) $empresa->razao_social, 0, 60)).'</xNome>'
            .($empresa->nome_fantasia ? '<xFant>'.$this->esc(mb_substr((string) $empresa->nome_fantasia, 0, 60)).'</xFant>' : '')
            .'<enderEmit>'.$this->enderecoTags($empresa, 'emitente').'</enderEmit>'
            .($ie !== '' ? '<IE>'.$ie.'</IE>' : '')
            .'<CRT>'.$crt.'</CRT>'
            .'</emit>';
    }

    private function destXml(Parceiro $dest, string $doc, string $ie, int $indIe, int $tpAmb = 1): string
    {
        $docTag = strlen($doc) === 11 ? '<CPF>'.$doc.'</CPF>' : '<CNPJ>'.str_pad($doc, 14, '0', STR_PAD_LEFT).'</CNPJ>';
        $ieXml = '';
        if (ParceiroFiscalRules::isIeNumerica($ie)) {
            $ieXml = '<IE>'.preg_replace('/\D/', '', (string) $ie).'</IE>';
        }
        // cStat 596 — SEFAZ exige este xNome literal em homologação (tpAmb=2)
        $xNome = $tpAmb === 2
            ? 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL'
            : $this->esc(mb_substr((string) $dest->razao_social, 0, 60));

        return '<dest>'
            .$docTag
            .'<xNome>'.$xNome.'</xNome>'
            .'<enderDest>'.$this->enderecoTags($dest, 'destinatário').'</enderDest>'
            .'<indIEDest>'.$indIe.'</indIEDest>'
            .$ieXml
            .(($dest->email_xml ?: $dest->email) ? '<email>'.$this->esc((string) ($dest->email_xml ?: $dest->email)).'</email>' : '')
            .'</dest>';
    }

    private function enderecoTags(object $fonte, string $quem): string
    {
        $end = NfeEnderecoSchema::paraXml(NfeEnderecoSchema::ler($fonte));
        if ($end === null) {
            throw new \InvalidArgumentException(NfeEnderecoSchema::mensagemBloqueio($fonte, $quem));
        }

        return '<xLgr>'.$this->esc($end['logradouro']).'</xLgr>'
            .'<nro>'.$this->esc($end['numero']).'</nro>'
            .($end['complemento'] !== null ? '<xCpl>'.$this->esc($end['complemento']).'</xCpl>' : '')
            .'<xBairro>'.$this->esc($end['bairro']).'</xBairro>'
            .'<cMun>'.$end['ibge'].'</cMun>'
            .'<xMun>'.$this->esc($end['municipio']).'</xMun>'
            .'<UF>'.$end['uf'].'</UF>'
            .'<CEP>'.$end['cep'].'</CEP>'
            .'<cPais>1058</cPais><xPais>Brasil</xPais>';
    }

    /**
     * @param  array<string, mixed>|null  $vol
     */
    private function transpXml(Faturamento $fat, int $modFrete, ?array $vol): string
    {
        $xml = '<transp><modFrete>'.$modFrete.'</modFrete>';
        $campos = $this->transporte->focusTransportador($fat->transportador);
        if ($campos !== []) {
            // Ordem do grupo transporta (MOC 4.00): CNPJ|CPF, xNome, IE, xEnder, xMun, UF.
            $xml .= '<transporta>';
            if (! empty($campos['cnpj_transportador'])) {
                $xml .= '<CNPJ>'.$campos['cnpj_transportador'].'</CNPJ>';
            } elseif (! empty($campos['cpf_transportador'])) {
                $xml .= '<CPF>'.$campos['cpf_transportador'].'</CPF>';
            }
            if (! empty($campos['nome_transportador'])) {
                $xml .= '<xNome>'.$this->esc((string) $campos['nome_transportador']).'</xNome>';
            }
            if (! empty($campos['inscricao_estadual_transportador'])) {
                $xml .= '<IE>'.$campos['inscricao_estadual_transportador'].'</IE>';
            }
            if (! empty($campos['endereco_transportador'])) {
                $xml .= '<xEnder>'.$this->esc((string) $campos['endereco_transportador']).'</xEnder>';
            }
            if (! empty($campos['municipio_transportador'])) {
                $xml .= '<xMun>'.$this->esc((string) $campos['municipio_transportador']).'</xMun>';
            }
            if (! empty($campos['uf_transportador'])) {
                $xml .= '<UF>'.$this->esc((string) $campos['uf_transportador']).'</UF>';
            }
            $xml .= '</transporta>';
        }
        if (is_array($vol) && $vol !== []) {
            $miolo = '';
            if (($vol['quantidade'] ?? null) !== null && (int) $vol['quantidade'] >= 1) {
                $miolo .= '<qVol>'.(int) $vol['quantidade'].'</qVol>';
            }
            if (! empty($vol['especie'])) {
                $miolo .= '<esp>'.$this->esc((string) $vol['especie']).'</esp>';
            }
            if (! empty($vol['marca'])) {
                $miolo .= '<marca>'.$this->esc((string) $vol['marca']).'</marca>';
            }
            $nVol = NfeVolumeNumeracao::paraXml(isset($vol['numeracao']) ? (string) $vol['numeracao'] : null);
            if ($nVol !== null) {
                $miolo .= '<nVol>'.$this->esc($nVol).'</nVol>';
            }
            if (! empty($vol['peso_liquido'])) {
                $miolo .= '<pesoL>'.$vol['peso_liquido'].'</pesoL>';
            }
            if (! empty($vol['peso_bruto'])) {
                $miolo .= '<pesoB>'.$vol['peso_bruto'].'</pesoB>';
            }
            if ($miolo !== '') {
                $xml .= '<vol>'.$miolo.'</vol>';
            }
        }
        $xml .= '</transp>';

        return $xml;
    }

    private function pagXml(Faturamento $fat, string $valor): string
    {
        $saldoZero = bccomp((string) $fat->valor_a_cobrar, '0', PadraoDecimal::SCALE_MONEY) <= 0;
        $tPag = FiscalSaidaDefaults::formaPagamentoFocus($fat->forma_pagamento, $saldoZero);
        $indPag = count($fat->titulos ?? []) > 1 ? 1 : 0;

        $tPagPad = str_pad((string) $tPag, 2, '0', STR_PAD_LEFT);
        // NT 2016.002 — tPag=99 exige xPag
        $xPag = $tPagPad === '99' ? '<xPag>Outros</xPag>' : '';

        return '<pag><detPag>'
            .'<indPag>'.$indPag.'</indPag>'
            .'<tPag>'.$tPagPad.'</tPag>'
            .$xPag
            .'<vPag>'.$valor.'</vPag>'
            .'</detPag></pag>';
    }

    private function modFrete(Faturamento $fat): int
    {
        $raw = $fat->mod_frete;
        if ($raw !== null && $raw !== '' && in_array((string) $raw, Faturamento::MOD_FRETES, true)) {
            return (int) $raw;
        }

        return FiscalSaidaDefaults::MODALIDADE_FRETE_SEM;
    }

    /**
     * infCpl somente: Pedido · Ped. cliente · Fatura · informações fiscais.
     * Detalhe de rolos/etiq. fica nas Inf. adicionais do item (infAdProd).
     */
    private function infAdicionais(Faturamento $fat): string
    {
        $fat->loadMissing(['pedido', 'empresa']);
        $ped = trim((string) ($fat->pedido?->codigo ?? ''));
        $crt = (int) ($fat->empresa?->crt ?? 1);
        $parts = array_filter([
            $ped !== '' ? 'Pedido '.$ped : null,
            NfeItemTexto::complementoPedidoCliente($fat->pedido?->pedido_cliente),
            'Fatura '.$fat->codigo,
            NfeItemTexto::complementoTributos($crt),
        ], static fn ($p) => $p !== null && $p !== '');

        return mb_substr(implode(' · ', $parts), 0, 2000);
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function soma(array $itens): string
    {
        $v = '0.00';
        foreach ($itens as $i) {
            $v = bcadd($v, (string) $i['valor'], PadraoDecimal::SCALE_MONEY);
        }

        return PadraoDecimal::roundHalfUp($v, PadraoDecimal::SCALE_MONEY);
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function somaDesconto(array $itens): string
    {
        $v = '0.00';
        foreach ($itens as $i) {
            $v = bcadd($v, (string) ($i['valor_desconto'] ?? '0'), PadraoDecimal::SCALE_MONEY);
        }

        return PadraoDecimal::roundHalfUp($v, PadraoDecimal::SCALE_MONEY);
    }

    /**
     * Unitário tal que round(qCom × vUnCom, 2) === vProd (cStat 629).
     */
    private function vUnComCompativel(string $qCom, string $vProd): string
    {
        if (bccomp($qCom, '0', PadraoDecimal::SCALE_QTY) === 0) {
            return '0.0000000000';
        }
        $scale = PadraoDecimal::SCALE_NF_UNIT;
        $unit = bcdiv($vProd, $qCom, $scale + 4);
        $unit = PadraoDecimal::roundHalfUp($unit, $scale);
        $step = bcpow('10', (string) (-1 * $scale), $scale);
        for ($i = 0; $i < 50; $i++) {
            $calc = PadraoDecimal::roundHalfUp(
                bcmul($qCom, $unit, $scale + 4),
                PadraoDecimal::SCALE_MONEY
            );
            $cmp = bccomp($calc, $vProd, PadraoDecimal::SCALE_MONEY);
            if ($cmp === 0) {
                return $unit;
            }
            $unit = $cmp < 0
                ? bcadd($unit, $step, $scale)
                : bcsub($unit, $step, $scale);
        }

        return $unit;
    }

    private function ncm(?Produto $produto): string
    {
        $ncm = preg_replace('/\D/', '', (string) ($produto?->ncm ?? '')) ?: '';

        return strlen($ncm) === 8 ? $ncm : FiscalSaidaDefaults::NCM_ETIQUETA;
    }

    /**
     * @param  array<string, mixed>  $linha
     */
    private function produtoDaLinha(array $linha): ?Produto
    {
        $p = $linha['produto'] ?? null;

        return $p instanceof Produto ? $p : null;
    }

    private function esc(string $s): string
    {
        return htmlspecialchars(NfeTextoSchema::texto($s), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

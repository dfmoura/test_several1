<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\OrcFacaAmolacao;
use App\Models\Parceiro;
use App\Services\Cadastros\EmpresaFiscalRules;
use App\Services\Cadastros\ParceiroFiscalRules;
use App\Support\PadraoDecimal;
use InvalidArgumentException;

/**
 * XML NF-e de remessa para conserto. Não passa pelo FAT nem pelo motor de venda.
 * Tributação só do perfil REMESSA_CONSERTO.
 */
final class FacaRemessaNfeBuilder
{
    public function __construct(
        private readonly NfeIcmsSaidaCalculo $icmsCalculo,
        private readonly NfePisCofinsSaida $pisCofins,
        private readonly NfeIpiSaida $ipiSaida,
    ) {}

    /**
     * @param  array<string, mixed>  $trib
     * @param  array{serie: int, numero: int}  $num
     * @param  list<array{c_prod: string, x_prod: string, qtde: string, v_un: string, v_prod: string}>  $itens
     * @return array{xml: string, chave: string}
     */
    public function montar(
        Empresa $empresa,
        Parceiro $dest,
        OrcFacaAmolacao $envio,
        array $trib,
        array $itens,
        string $ncm,
        array $num,
        int $tpAmb,
    ): array {
        $ufEmp = strtoupper(trim((string) $empresa->uf));
        $ufDest = strtoupper(trim((string) $dest->uf));
        $cnpjEmp = str_pad(preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '0', 14, '0', STR_PAD_LEFT);
        $docDest = preg_replace('/\D/', '', (string) $dest->cnpj_cpf) ?: '';
        $ieDest = (string) (ParceiroFiscalRules::normalizeIe($dest->ie) ?? '');
        $indIe = (int) ($dest->ind_ie_dest ?: ParceiroFiscalRules::deriveIndIeDest($ieDest));
        $agoraSp = now()->timezone('America/Sao_Paulo');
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

        $natOp = $this->esc(mb_substr((string) $trib['nat_op'], 0, 60));
        $cfop = (string) $trib['cfop'];
        $idDest = $ufEmp === $ufDest ? 1 : 2;
        $cMunFG = preg_replace('/\D/', '', (string) $empresa->ibge) ?: '0000000';

        $dets = '';
        $n = 0;
        $vProd = '0.00';
        $vBc = '0.00';
        $vIcms = '0.00';
        $vIpi = '0.00';
        $vPis = '0.00';
        $vCofins = '0.00';
        $ibsTot = ['vbc' => '0.00', 'vuf' => '0.00', 'vmun' => '0.00', 'vibs' => '0.00', 'vcbs' => '0.00'];
        $vNfTot = '0.00';

        foreach ($itens as $item) {
            $n++;
            $qtde = PadraoDecimal::roundHalfUp((string) $item['qtde'], PadraoDecimal::SCALE_QTY);
            $unit = PadraoDecimal::roundHalfUp((string) $item['v_un'], PadraoDecimal::SCALE_MONEY);
            $bruto = PadraoDecimal::roundHalfUp((string) $item['v_prod'], PadraoDecimal::SCALE_MONEY);
            $icms = $this->icmsXml($empresa, $trib, $bruto);
            $ipi = $this->ipiSaida->doPerfil($trib, $bruto);
            $pis = $this->pisCofins->pis((string) $trib['cst_pis'], (string) $trib['p_pis'], $bruto);
            $cofins = $this->pisCofins->cofins((string) $trib['cst_cofins'], (string) $trib['p_cofins'], $bruto);
            $ibs = $this->ibsXml($bruto);
            $vItem = NfeIbsCbs::vItem($bruto, $ibs['vibs'], $ibs['vcbs'], $agoraSp);

            $vProd = $this->soma($vProd, $bruto);
            $vBc = $this->soma($vBc, $icms['v_bc']);
            $vIcms = $this->soma($vIcms, $icms['v_icms']);
            $vIpi = $this->soma($vIpi, $ipi['v_ipi'] ?? '0.00');
            $vPis = $this->soma($vPis, $pis['v_pis']);
            $vCofins = $this->soma($vCofins, $cofins['v_cofins']);
            foreach (['vbc', 'vuf', 'vmun', 'vibs', 'vcbs'] as $k) {
                $ibsTot[$k] = $this->soma($ibsTot[$k], $ibs[$k]);
            }
            $vNfTot = $this->soma($vNfTot, $vItem);

            $dets .= '<det nItem="'.$n.'">'
                .'<prod>'
                .'<cProd>'.$this->esc($item['c_prod']).'</cProd>'
                .'<cEAN>SEM GTIN</cEAN>'
                .'<xProd>'.$this->esc(mb_substr($item['x_prod'], 0, 120)).'</xProd>'
                .'<NCM>'.$ncm.'</NCM>'
                .'<CFOP>'.$cfop.'</CFOP>'
                .'<uCom>UN</uCom>'
                .'<qCom>'.$qtde.'</qCom>'
                .'<vUnCom>'.$unit.'</vUnCom>'
                .'<vProd>'.$bruto.'</vProd>'
                .'<cEANTrib>SEM GTIN</cEANTrib>'
                .'<uTrib>UN</uTrib>'
                .'<qTrib>'.$qtde.'</qTrib>'
                .'<vUnTrib>'.$unit.'</vUnTrib>'
                .'<indTot>1</indTot>'
                .'</prod>'
                .'<imposto>'
                .$icms['xml']
                .($ipi['xml'] ?? '')
                .$pis['xml']
                .$cofins['xml']
                .$ibs['xml']
                .'</imposto>'
                .'<vItem>'.$vItem.'</vItem>'
                .'</det>';
        }

        $vNf = $this->soma($vProd, $vIpi);
        $infCpl = $this->esc('Remessa para conserto/reparo. Envio '.$envio->codigo
            .'. Sem venda, sem estoque, sem cobranca.');
        if (! empty($trib['base_legal_icms'])) {
            $infCpl .= $this->esc(' '.$trib['base_legal_icms']);
        }

        $infNFe = '<infNFe Id="NFe'.$chave.'" versao="4.00">'
            .'<ide>'
            .'<cUF>'.NfeChaveAcesso::cuf($ufEmp).'</cUF>'
            .'<cNF>'.$cNF.'</cNF>'
            .'<natOp>'.$natOp.'</natOp>'
            .'<mod>55</mod>'
            .'<serie>'.$serie.'</serie>'
            .'<nNF>'.$nnf.'</nNF>'
            .'<dhEmi>'.$agoraSp->format('Y-m-d\TH:i:sP').'</dhEmi>'
            .'<tpNF>1</tpNF>'
            .'<idDest>'.$idDest.'</idDest>'
            .'<cMunFG>'.$cMunFG.'</cMunFG>'
            .'<tpImp>1</tpImp>'
            .'<tpEmis>1</tpEmis>'
            .'<cDV>'.substr($chave, -1).'</cDV>'
            .'<tpAmb>'.$tpAmb.'</tpAmb>'
            .'<finNFe>1</finNFe>'
            .'<indFinal>'.($indIe === 9 ? '1' : '0').'</indFinal>'
            .'<indPres>0</indPres>'
            .'<procEmi>0</procEmi>'
            .'<verProc>FLEXOERP</verProc>'
            .'</ide>'
            .$this->emitXml($empresa, $cnpjEmp)
            .$this->destXml($dest, $docDest, $ieDest, $indIe, $tpAmb)
            .$dets
            .'<total><ICMSTot>'
            .'<vBC>'.$vBc.'</vBC><vICMS>'.$vIcms.'</vICMS><vICMSDeson>0.00</vICMSDeson>'
            .'<vFCP>0.00</vFCP><vBCST>0.00</vBCST><vST>0.00</vST><vFCPST>0.00</vFCPST><vFCPSTRet>0.00</vFCPSTRet>'
            .'<vProd>'.$vProd.'</vProd><vFrete>0.00</vFrete><vSeg>0.00</vSeg><vDesc>0.00</vDesc>'
            .'<vII>0.00</vII><vIPI>'.$vIpi.'</vIPI><vIPIDevol>0.00</vIPIDevol>'
            .'<vPIS>'.$vPis.'</vPIS><vCOFINS>'.$vCofins.'</vCOFINS><vOutro>0.00</vOutro><vNF>'.$vNf.'</vNF>'
            .'</ICMSTot>'
            .'<IBSCBSTot>'
            .'<vBCIBSCBS>'.$ibsTot['vbc'].'</vBCIBSCBS>'
            .'<gIBS><gIBSUF><vDif>0.00</vDif><vDevTrib>0.00</vDevTrib><vIBSUF>'.$ibsTot['vuf'].'</vIBSUF></gIBSUF>'
            .'<gIBSMun><vDif>0.00</vDif><vDevTrib>0.00</vDevTrib><vIBSMun>'.$ibsTot['vmun'].'</vIBSMun></gIBSMun>'
            .'<vIBS>'.$ibsTot['vibs'].'</vIBS><vCredPres>0.00</vCredPres><vCredPresCondSus>0.00</vCredPresCondSus></gIBS>'
            .'<gCBS><vDif>0.00</vDif><vDevTrib>0.00</vDevTrib><vCBS>'.$ibsTot['vcbs'].'</vCBS>'
            .'<vCredPres>0.00</vCredPres><vCredPresCondSus>0.00</vCredPresCondSus></gCBS>'
            .'</IBSCBSTot>'
            .'<vNFTot>'.$vNfTot.'</vNFTot>'
            .'</total>'
            .'<transp><modFrete>'.FiscalSaidaDefaults::MODALIDADE_FRETE_SEM.'</modFrete></transp>'
            .'<pag><detPag><tPag>90</tPag><vPag>0.00</vPag></detPag></pag>'
            .'<infAdic><infCpl>'.$infCpl.'</infCpl></infAdic>'
            .'</infNFe>';

        return [
            'xml' => '<?xml version="1.0" encoding="UTF-8"?><NFe xmlns="http://www.portalfiscal.inf.br/nfe">'.$infNFe.'</NFe>',
            'chave' => $chave,
        ];
    }

    /**
     * @param  array<string, mixed>  $trib
     * @return array{xml: string, v_bc: string, v_icms: string}
     */
    private function icmsXml(Empresa $empresa, array $trib, string $baseItem): array
    {
        $csosn = preg_replace('/\D/', '', (string) ($trib['csosn'] ?? '')) ?: '';
        if (EmpresaFiscalRules::isCrtSimples((int) ($empresa->crt ?? 1))) {
            if ($csosn === '') {
                throw new InvalidArgumentException('Remessa no Simples exige CSOSN no perfil REMESSA_CONSERTO.');
            }
            if (! in_array($csosn, ['102', '103', '300', '400'], true)) {
                throw new InvalidArgumentException('CSOSN da remessa exige grupo ICMS ainda não coberto. O ERP não substitui pelo CSOSN 102 da venda.');
            }

            return [
                'xml' => '<ICMS><ICMSSN102><orig>0</orig><CSOSN>'.$csosn.'</CSOSN></ICMSSN102></ICMS>',
                'v_bc' => '0.00',
                'v_icms' => '0.00',
            ];
        }
        $calc = $this->icmsCalculo->valores($empresa, $trib, $baseItem, null);
        if ($calc['grupo'] === 'incompleto') {
            throw new InvalidArgumentException('Remessa exige CST ICMS no perfil REMESSA_CONSERTO.');
        }
        $cst = $calc['cst_ou_csosn'];
        $xml = match ($calc['grupo']) {
            'ICMSSN102' => '<ICMS><ICMSSN102><orig>0</orig><CSOSN>'.$cst.'</CSOSN></ICMSSN102></ICMS>',
            'ICMS40' => '<ICMS><ICMS40><orig>0</orig><CST>'.$cst.'</CST></ICMS40></ICMS>',
            'ICMS00' => '<ICMS><ICMS00><orig>0</orig><CST>00</CST><modBC>'.$calc['mod_bc'].'</modBC><vBC>'.$calc['v_bc'].'</vBC><pICMS>'.$calc['p_icms'].'</pICMS><vICMS>'.$calc['v_icms'].'</vICMS></ICMS00></ICMS>',
            default => '<ICMS><ICMS90><orig>0</orig><CST>'.$cst.'</CST><modBC>'.$calc['mod_bc'].'</modBC><vBC>'.$calc['v_bc'].'</vBC><pICMS>'.$calc['p_icms'].'</pICMS><vICMS>'.$calc['v_icms'].'</vICMS></ICMS90></ICMS>',
        };

        return ['xml' => $xml, 'v_bc' => $calc['v_bc'], 'v_icms' => $calc['v_icms']];
    }

    /** @return array{xml: string, vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string} */
    private function ibsXml(string $vProd): array
    {
        $calc = NfeIbsCbs::calcular($vProd, null);
        $xml = '<IBSCBS><CST>000</CST><cClassTrib>000001</cClassTrib><gIBSCBS>'
            .'<vBC>'.$calc['vbc'].'</vBC>'
            .'<gIBSUF><pIBSUF>'.$calc['p_uf'].'</pIBSUF><vIBSUF>'.$calc['vuf'].'</vIBSUF></gIBSUF>'
            .'<gIBSMun><pIBSMun>'.$calc['p_mun'].'</pIBSMun><vIBSMun>'.$calc['vmun'].'</vIBSMun></gIBSMun>'
            .'<vIBS>'.$calc['vibs'].'</vIBS>'
            .'<gCBS><pCBS>'.$calc['p_cbs'].'</pCBS><vCBS>'.$calc['vcbs'].'</vCBS></gCBS>'
            .'</gIBSCBS></IBSCBS>';

        return [
            'xml' => $xml,
            'vbc' => $calc['vbc'],
            'vuf' => $calc['vuf'],
            'vmun' => $calc['vmun'],
            'vibs' => $calc['vibs'],
            'vcbs' => $calc['vcbs'],
        ];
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

    private function destXml(Parceiro $dest, string $doc, string $ie, int $indIe, int $tpAmb): string
    {
        $docTag = strlen($doc) === 11 ? '<CPF>'.$doc.'</CPF>' : '<CNPJ>'.str_pad($doc, 14, '0', STR_PAD_LEFT).'</CNPJ>';
        $ieXml = ParceiroFiscalRules::isIeNumerica($ie) ? '<IE>'.preg_replace('/\D/', '', $ie).'</IE>' : '';
        $xNome = $tpAmb === 2
            ? 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL'
            : $this->esc(mb_substr((string) $dest->razao_social, 0, 60));

        return '<dest>'
            .$docTag
            .'<xNome>'.$xNome.'</xNome>'
            .'<enderDest>'.$this->enderecoTags($dest, 'destinatário').'</enderDest>'
            .'<indIEDest>'.$indIe.'</indIEDest>'
            .$ieXml
            .'</dest>';
    }

    private function enderecoTags(object $fonte, string $quem): string
    {
        $end = NfeEnderecoSchema::paraXml(NfeEnderecoSchema::ler($fonte));
        if ($end === null) {
            throw new InvalidArgumentException(NfeEnderecoSchema::mensagemBloqueio($fonte, $quem));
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

    private function soma(string $a, string $b): string
    {
        return PadraoDecimal::roundHalfUp(bcadd($a, $b, 8), PadraoDecimal::SCALE_MONEY);
    }

    private function esc(string $valor): string
    {
        return htmlspecialchars(NfeTextoSchema::texto($valor), ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

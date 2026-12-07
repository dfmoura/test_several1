<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\VendaItem;
use App\Support\ModeloRotulo;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Fiscal\NfeChaveAcesso;
use App\Services\Fiscal\NfeImpostoSaida;
use App\Services\Fiscal\NfeVolumeNumeracao;
use App\Services\Fiscal\NfeVolumesTransporte;
use App\Services\Fiscal\ProdutoFiscalResolver;
use App\Support\Fiscal\IeIndDest;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * XML NF-e 4.00 lite (revenda): empresa + cliente + itens da venda.
 * CRT 1/4 = CSOSN; CRT 2/3 = ICMS/PIS/COFINS com alíquotas; IBS/CBS fora de vNF.
 */
final class NfeXmlBuilderLite
{
    public function __construct(
        private readonly EstoqueVolumeService $volumesSvc,
        private readonly NfeVolumesTransporte $volumesTransporte,
    ) {}

    /**
     * @param  array{serie: int, numero: int}  $num
     * @return array{xml: string, chave: string, cnf: string}
     */
    public function montar(Empresa $empresa, Parceiro $dest, Faturamento $fat, array $num, int $tpAmb): array
    {
        // Sempre recarrega a venda completa — frete (ADR-017) não pode ficar de fora
        // de um eager load parcial (ex.: select tipado no FAT).
        $fat->unsetRelation('venda');
        $fat->load(['venda.itens.produto', 'venda.itens.volumesVinculo.volume', 'titulos']);
        $itens = $fat->venda?->itens;
        if (! $itens || $itens->isEmpty()) {
            throw new RuntimeException('FAT sem itens de venda para NF-e.');
        }

        $ufEmp = strtoupper(trim((string) $empresa->uf));
        $ufDest = strtoupper(trim((string) $dest->uf));
        if ($ufEmp === '' || $ufDest === '') {
            throw new RuntimeException('UF da empresa e do destinatário são obrigatórias para NF-e.');
        }

        $cnpjEmp = str_pad(preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '0', 14, '0', STR_PAD_LEFT);
        $docDest = preg_replace('/\D/', '', (string) $dest->documento) ?: '';
        if (strlen($docDest) !== 11 && strlen($docDest) !== 14) {
            throw new RuntimeException('Documento do destinatário inválido para NF-e.');
        }

        $agora = now()->timezone('America/Sao_Paulo');
        $dhEmi = $agora->format('Y-m-d\TH:i:sP');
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
            'ano' => (int) $agora->year,
            'mes' => (int) $agora->month,
        ]);

        $idDest = $ufEmp === $ufDest ? 1 : 2;
        $cMunFG = preg_replace('/\D/', '', (string) $empresa->municipio_ibge) ?: '0000000';
        $crt = (int) ($empresa->crt ?: 1);
        // NT 2026.005: IBSCBS obrigatório no CRT 3; MEI (CRT 4) e Simples (1/2) não informam
        // (mercadoria Simples só a partir de 2027). Portal público homolog ≠ WS: FAT-00010
        // sem IBSCBS ainda pode aparecer “inexistente” no hportalsped com cStat 100 no WS.
        $incluirIbscbs = $crt === 3;

        $vFrete = $this->vFreteDaVenda($fat->venda);
        $freteItens = $this->ratearFrete($itens->values()->all(), $vFrete);

        $dets = '';
        $vProdTot = 0.0;
        $totIcms = ['vbc' => '0.00', 'vicms' => '0.00', 'vpis' => '0.00', 'vcofins' => '0.00'];
        $ibsTot = ['vbc' => '0.00', 'vuf' => '0.00', 'vmun' => '0.00', 'vibs' => '0.00', 'vcbs' => '0.00'];
        $vNfTot = '0.00';
        $n = 0;
        foreach ($itens as $item) {
            /** @var VendaItem $item */
            $n++;
            $produto = $item->produto instanceof Produto
                ? $item->produto
                : Produto::query()->findOrFail($item->produto_id);

            $fiscal = ProdutoFiscalResolver::resolverSaida($produto, $crt, $ufEmp, $ufDest);
            if ($fiscal['ncm'] === '' || $fiscal['ncm'] === '00000000') {
                throw ValidationException::withMessages([
                    'ncm' => "Produto {$produto->codigo} sem NCM válido — cadastre NCM (8 dígitos) antes de emitir.",
                ]);
            }

            $qCom = number_format((float) $item->qtde, 4, '.', '');
            $vProd = number_format((float) $item->total, 2, '.', '');
            $vFreteItem = $freteItens[$n - 1] ?? '0.00';
            $vUn = NfeImpostoSaida::valorUnitario(
                (string) $item->qtde,
                (string) $item->total,
                (string) $item->preco_unitario,
            );
            $vProdTot += (float) $item->total;
            $uCom = $this->esc(substr((string) ($produto->unidade_comercial ?: 'UN'), 0, 6));
            $cProd = $this->esc(substr((string) $produto->codigo, 0, 60));
            $xProd = $this->esc(substr((string) $produto->descricao, 0, 120));
            $cestXml = $fiscal['cest'] ? '<CEST>'.$fiscal['cest'].'</CEST>' : '';
            $cEAN = $fiscal['gtin'];
            $vFreteXml = bccomp($vFreteItem, '0', 2) > 0 ? '<vFrete>'.$vFreteItem.'</vFrete>' : '';

            $imposto = NfeImpostoSaida::montar($fiscal, $produto, $vProd, $incluirIbscbs);
            $totIcms['vbc'] = $this->soma2($totIcms['vbc'], $imposto['v_bc_icms']);
            $totIcms['vicms'] = $this->soma2($totIcms['vicms'], $imposto['v_icms']);
            $totIcms['vpis'] = $this->soma2($totIcms['vpis'], $imposto['v_pis']);
            $totIcms['vcofins'] = $this->soma2($totIcms['vcofins'], $imposto['v_cofins']);

            $vItemXml = '';
            if ($incluirIbscbs) {
                $ibs = $imposto['ibs'];
                $ibsTot['vbc'] = $this->soma2($ibsTot['vbc'], $ibs['vbc']);
                $ibsTot['vuf'] = $this->soma2($ibsTot['vuf'], $ibs['vuf']);
                $ibsTot['vmun'] = $this->soma2($ibsTot['vmun'], $ibs['vmun']);
                $ibsTot['vibs'] = $this->soma2($ibsTot['vibs'], $ibs['vibs']);
                $ibsTot['vcbs'] = $this->soma2($ibsTot['vcbs'], $ibs['vcbs']);
                // VB01: vItem inclui vFrete do item quando informado.
                $vItem = $this->soma2($vProd, $this->soma2($ibs['vibs'], $ibs['vcbs']));
                if (bccomp($vFreteItem, '0', 2) > 0) {
                    $vItem = $this->soma2($vItem, $vFreteItem);
                }
                $vNfTot = $this->soma2($vNfTot, $vItem);
                $vItemXml = '<vItem>'.$vItem.'</vItem>';
            }

            $infAd = '';
            $vols = $item->volumesVinculo
                ->map(fn ($l) => $l->volume)
                ->filter()
                ->all();
            $compTxt = $vols !== [] ? $this->volumesSvc->textoComposicao($vols) : null;
            $infTxt = ModeloRotulo::infAdProd(ModeloRotulo::nomeDaLinha($produto, $vols), $compTxt);
            if ($infTxt !== '') {
                $infAd = '<infAdProd>'.$this->esc($infTxt).'</infAdProd>';
            }

            // Ordem MOC prod: … vProd → cEANTrib/uTrib/qTrib/vUnTrib → vFrete → … → indTot
            $dets .= '<det nItem="'.$n.'"><prod>'
                .'<cProd>'.$cProd.'</cProd><cEAN>'.$cEAN.'</cEAN>'
                .'<xProd>'.$xProd.'</xProd><NCM>'.$fiscal['ncm'].'</NCM>'
                .$cestXml
                .'<CFOP>'.$fiscal['cfop'].'</CFOP><uCom>'.$uCom.'</uCom>'
                .'<qCom>'.$qCom.'</qCom><vUnCom>'.$vUn.'</vUnCom><vProd>'.$vProd.'</vProd>'
                .'<cEANTrib>'.$cEAN.'</cEANTrib><uTrib>'.$uCom.'</uTrib>'
                .'<qTrib>'.$qCom.'</qTrib><vUnTrib>'.$vUn.'</vUnTrib>'
                .$vFreteXml
                .'<indTot>1</indTot></prod>'
                .$imposto['xml']
                .$infAd
                .$vItemXml
                .'</det>';
        }

        $vProdStr = number_format($vProdTot, 2, '.', '');
        $vNF = number_format($vProdTot + (float) $vFrete, 2, '.', '');
        $emitNome = $this->esc((string) $empresa->razao_social);
        $destNome = $tpAmb === 2
            ? 'NF-E EMITIDA EM AMBIENTE DE HOMOLOGACAO - SEM VALOR FISCAL'
            : $this->esc((string) $dest->nome);

        $ieEmp = preg_replace('/\D/', '', (string) $empresa->ie) ?: '';
        $ieDest = preg_replace('/\D/', '', (string) ($dest->ie ?? '')) ?: '';
        $indIe = (int) ($dest->ind_ie_dest ?: IeIndDest::derive($dest->ie));
        $indFinal = ($indIe === IeIndDest::NAO_CONTRIBUINTE || (bool) $dest->consumidor_final) ? '1' : '0';

        $destDocTag = strlen($docDest) === 14
            ? '<CNPJ>'.$docDest.'</CNPJ>'
            : '<CPF>'.$docDest.'</CPF>';

        $emailDest = trim((string) ($dest->email_xml ?: $dest->email ?: ''));
        $emailXml = $emailDest !== '' ? '<email>'.$this->esc($emailDest).'</email>' : '';

        $pag = $this->blocoPag($fat, $vNF);

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<NFe xmlns="http://www.portalfiscal.inf.br/nfe">'
            .'<infNFe Id="NFe'.$chave.'" versao="4.00">'
            .'<ide>'
            .'<cUF>'.NfeChaveAcesso::cuf($ufEmp).'</cUF>'
            .'<cNF>'.$cNF.'</cNF>'
            .'<natOp>Venda de mercadoria adquirida de terceiros</natOp>'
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
            .'<indFinal>'.$indFinal.'</indFinal>'
            .'<indPres>1</indPres>'
            .'<procEmi>0</procEmi>'
            .'<verProc>LITERP1.0</verProc>'
            .'</ide>'
            .'<emit>'
            .'<CNPJ>'.$cnpjEmp.'</CNPJ>'
            .'<xNome>'.$emitNome.'</xNome>'
            .$this->ender('Emit', $empresa)
            .($ieEmp !== '' ? '<IE>'.$ieEmp.'</IE>' : '<IE>ISENTO</IE>')
            .'<CRT>'.$crt.'</CRT>'
            .'</emit>'
            .'<dest>'
            .$destDocTag
            .'<xNome>'.$destNome.'</xNome>'
            .$this->ender('Dest', $dest)
            .'<indIEDest>'.$indIe.'</indIEDest>'
            .($indIe === 1 && $ieDest !== '' ? '<IE>'.$ieDest.'</IE>' : '')
            .$emailXml
            .'</dest>'
            .$dets
            .'<total><ICMSTot>'
            .'<vBC>'.$totIcms['vbc'].'</vBC><vICMS>'.$totIcms['vicms'].'</vICMS><vICMSDeson>0.00</vICMSDeson>'
            .'<vFCP>0.00</vFCP><vBCST>0.00</vBCST><vST>0.00</vST><vFCPST>0.00</vFCPST><vFCPSTRet>0.00</vFCPSTRet>'
            .'<vProd>'.$vProdStr.'</vProd><vFrete>'.$vFrete.'</vFrete><vSeg>0.00</vSeg><vDesc>0.00</vDesc>'
            .'<vII>0.00</vII><vIPI>0.00</vIPI><vIPIDevol>0.00</vIPIDevol>'
            .'<vPIS>'.$totIcms['vpis'].'</vPIS><vCOFINS>'.$totIcms['vcofins'].'</vCOFINS>'
            .'<vOutro>0.00</vOutro><vNF>'.$vNF.'</vNF>'
            .'</ICMSTot>'
            .($incluirIbscbs ? $this->ibsCbsTotXml($ibsTot).'<vNFTot>'.$vNfTot.'</vNFTot>' : '')
            .'</total>'
            .$this->blocoTransp($empresa, $fat->venda)
            .$pag
            .$this->blocoInfAdic($fat->venda)
            .'</infNFe></NFe>';

        return ['xml' => $xml, 'chave' => $chave, 'cnf' => $cNF];
    }

    private function vFreteDaVenda(?\App\Models\Venda $venda): string
    {
        if (! $venda || ! $venda->temFreteTerceiros()) {
            return '0.00';
        }

        return number_format((float) $venda->frete_valor, 2, '.', '');
    }

    /**
     * Rateia vFrete nos itens (W08-10: total = Σ itens). Último item leva o residual.
     *
     * @param  list<VendaItem>  $itens
     * @return list<string>
     */
    private function ratearFrete(array $itens, string $vFrete): array
    {
        $n = count($itens);
        if ($n === 0) {
            return [];
        }
        if (bccomp($vFrete, '0', 2) <= 0) {
            return array_fill(0, $n, '0.00');
        }

        $totProd = '0.00';
        foreach ($itens as $item) {
            $totProd = bcadd($totProd, (string) $item->total, 2);
        }

        $out = [];
        $acc = '0.00';
        foreach ($itens as $i => $item) {
            if ($i === $n - 1) {
                $share = bcsub($vFrete, $acc, 2);
            } elseif (bccomp($totProd, '0', 2) <= 0) {
                $share = '0.00';
            } else {
                $share = number_format(
                    (float) bcmul($vFrete, bcdiv((string) $item->total, $totProd, 8), 8),
                    2,
                    '.',
                    ''
                );
                $acc = bcadd($acc, $share, 2);
            }
            $out[] = $share;
        }

        return $out;
    }

    private function blocoTransp(Empresa $empresa, ?\App\Models\Venda $venda): string
    {
        $modFrete = '9';
        $transporta = '';
        if ($venda && $venda->temFreteTerceiros()) {
            $modFrete = '0'; // CIF — frete por conta do remetente, cobrado na NF (MOC X02)
            $transp = \App\Services\Frete\FreteTransportadoras::resolveParaNfe($venda);
            $xNome = $transp['xnome'];
            if ($xNome !== '') {
                $cnpj = $transp['cnpj'];
                $transporta = '<transporta>'
                    .($cnpj ? '<CNPJ>'.$cnpj.'</CNPJ>' : '')
                    .'<xNome>'.$this->esc(mb_substr($xNome, 0, 60)).'</xNome>'
                    .'</transporta>';
            }
        }

        $vol = $this->volumesTransporte->paraVenda($empresa, $venda);
        if ($vol === null) {
            return '<transp><modFrete>'.$modFrete.'</modFrete>'.$transporta.'</transp>';
        }
        $miolo = '<qVol>'.$vol['quantidade'].'</qVol>'
            .'<esp>'.$this->esc(substr($vol['especie'], 0, 60)).'</esp>';
        if (! empty($vol['marca'])) {
            $miolo .= '<marca>'.$this->esc(mb_substr((string) $vol['marca'], 0, NfeVolumesTransporte::MARCA_XML_MAX)).'</marca>';
        }
        $nVol = NfeVolumeNumeracao::paraXml($vol['numeracao'] ?? null);
        if ($nVol !== null) {
            $miolo .= '<nVol>'.$this->esc($nVol).'</nVol>';
        }
        if (! empty($vol['peso_liquido'])) {
            $miolo .= '<pesoL>'.$vol['peso_liquido'].'</pesoL>';
        }
        if (! empty($vol['peso_bruto'])) {
            $miolo .= '<pesoB>'.$vol['peso_bruto'].'</pesoB>';
        }

        return '<transp><modFrete>'.$modFrete.'</modFrete>'.$transporta.'<vol>'.$miolo.'</vol></transp>';
    }

    private function blocoInfAdic(?\App\Models\Venda $venda): string
    {
        if (! $venda) {
            return '';
        }
        $venda->loadMissing('itens.volumesVinculo.volume');
        $nItens = $venda->itens->count();
        $nRolos = 0;
        $composicoes = [];
        $nItem = 0;
        foreach ($venda->itens as $item) {
            $nItem++;
            $vols = $item->volumesVinculo
                ->map(fn ($l) => $l->volume)
                ->filter()
                ->all();
            $nRolos += count($vols);
            if ($vols === []) {
                continue;
            }
            $txtItem = $this->volumesSvc->textoComposicao($vols);
            if ($txtItem === '') {
                continue;
            }
            $composicoes[] = $nItens > 1 ? 'Item '.$nItem.': '.$txtItem : $txtItem;
        }
        $nCaixas = (int) ($venda->n_caixas ?: 0);
        if ($nRolos < 1 && $nCaixas < 1) {
            return '';
        }
        $parts = [];
        if ($nCaixas > 0) {
            $esp = strtoupper((string) ($venda->especie_volume ?: 'CAIXA'));
            $parts[] = $nCaixas.' '.$esp.'(S)';
        }
        foreach ($composicoes as $c) {
            $parts[] = $c;
        }
        if ($parts === [] && $nRolos > 0) {
            $parts[] = $nRolos.' ROLO(S)';
        }
        $txt = $this->esc(substr(implode(' · ', $parts), 0, 2000));

        return '<infAdic><infCpl>'.$txt.'</infCpl></infAdic>';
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
        return number_format((float) bcadd($a, $b, 8), 2, '.', '');
    }

    private function blocoPag(Faturamento $fat, string $vNF): string
    {
        $titulos = $fat->titulos ?? collect();
        if ($titulos->isEmpty()) {
            // Venda com valor: nunca tPag=90 com vPag>0 (rejeição 904). Espelho NF 6881 = 99.
            return '<pag><detPag><tPag>99</tPag><xPag>Outros</xPag><vPag>'.$vNF.'</vPag></detPag></pag>';
        }
        $dets = '';
        foreach ($titulos as $t) {
            $v = number_format((float) $t->valor, 2, '.', '');
            $dets .= '<detPag><tPag>15</tPag><vPag>'.$v.'</vPag></detPag>';
        }

        return '<pag>'.$dets.'</pag>';
    }

    private function ender(string $sufixo, Empresa|Parceiro $p): string
    {
        $tag = 'ender'.$sufixo;
        $cMun = preg_replace('/\D/', '', (string) $p->municipio_ibge) ?: '0000000';
        $cep = preg_replace('/\D/', '', (string) ($p->cep ?? '')) ?: '00000000';

        return '<'.$tag.'>'
            .'<xLgr>'.$this->esc(substr((string) ($p->logradouro ?: 'RUA'), 0, 60)).'</xLgr>'
            .'<nro>'.$this->esc(substr((string) ($p->numero ?: 'S/N'), 0, 60)).'</nro>'
            .'<xBairro>'.$this->esc(substr((string) ($p->bairro ?: 'CENTRO'), 0, 60)).'</xBairro>'
            .'<cMun>'.$cMun.'</cMun>'
            .'<xMun>'.$this->esc(substr((string) ($p->municipio ?: 'MUNICIPIO'), 0, 60)).'</xMun>'
            .'<UF>'.strtoupper(trim((string) $p->uf)).'</UF>'
            .'<CEP>'.str_pad(substr($cep, 0, 8), 8, '0', STR_PAD_LEFT).'</CEP>'
            .'<cPais>1058</cPais><xPais>Brasil</xPais>'
            .'</'.$tag.'>';
    }

    private function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

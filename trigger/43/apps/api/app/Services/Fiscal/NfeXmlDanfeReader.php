<?php

namespace App\Services\Fiscal;

use App\Models\Faturamento;
use App\Support\PadraoDecimal;
use Carbon\Carbon;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Eco do XML NF-e (nfeProc ou NFe) no contrato da prévia/DANFE.
 * Não recalcula imposto e não inventa chave, protocolo nem alíquota.
 */
final class NfeXmlDanfeReader
{
    private const NS = 'http://www.portalfiscal.inf.br/nfe';

    /**
     * @return array{
     *   chave: ?string,
     *   protocolo: ?string,
     *   numero: ?int,
     *   serie: ?int,
     *   tp_amb: ?string,
     *   previa: array<string, mixed>
     * }
     */
    public function ler(string $xmlContent): array
    {
        $xml = $this->loadXml($xmlContent);
        $inf = $this->findInfNFe($xml);
        if ($inf === null) {
            throw new InvalidArgumentException('XML da remessa sem infNFe.');
        }

        $ide = $this->child($inf, 'ide');
        $emit = $this->child($inf, 'emit');
        $dest = $this->child($inf, 'dest');
        $total = $this->child($this->child($inf, 'total'), 'ICMSTot');
        $ibsTot = $this->child($this->child($inf, 'total'), 'IBSCBSTot');
        $transp = $this->child($inf, 'transp');
        $prot = $this->findInfProt($xml);

        $chave = $this->chave($inf, $xml, $prot);
        $protocolo = $this->text($prot, 'nProt');
        $numero = $this->intOrNull($this->text($ide, 'nNF'));
        $serie = $this->intOrNull($this->text($ide, 'serie'));
        $tpAmb = $this->text($ide, 'tpAmb') ?? $this->text($prot, 'tpAmb');

        $dhEmi = $this->text($ide, 'dhEmi') ?? $this->text($ide, 'dEmi');
        $dhSai = $this->text($ide, 'dhSaiEnt') ?? $this->text($ide, 'dSaiEnt') ?? $dhEmi;
        $emitEnd = $this->child($emit, 'enderEmit');
        $destEnd = $this->child($dest, 'enderDest');

        $itens = [];
        foreach ($this->namedChildren($inf, 'det') as $det) {
            $itens[] = $this->item($det);
        }

        $vNf = $this->money($this->text($total, 'vNF'));
        $vProd = $this->money($this->text($total, 'vProd') ?? $vNf);
        $gIbs = $this->child($ibsTot, 'gIBS');
        $gCbs = $this->child($ibsTot, 'gCBS');

        $duplicatas = [];
        $cobr = $this->child($inf, 'cobr');
        foreach ($this->namedChildren($cobr, 'dup') as $dup) {
            $duplicatas[] = [
                'numero' => (string) ($this->text($dup, 'nDup') ?? (string) (count($duplicatas) + 1)),
                'vencimento' => (string) ($this->text($dup, 'dVenc') ?? ''),
                'valor' => $this->money($this->text($dup, 'vDup')),
            ];
        }

        $volumes = [];
        foreach ($this->namedChildren($transp, 'vol') as $vol) {
            $volumes[] = [
                'quantidade' => (string) ($this->text($vol, 'qVol') ?? ''),
                'especie' => (string) ($this->text($vol, 'esp') ?? ''),
                'marca' => $this->text($vol, 'marca'),
                'numeracao' => $this->text($vol, 'nVol'),
                'peso_liquido' => $this->text($vol, 'pesoL'),
                'peso_bruto' => $this->text($vol, 'pesoB'),
            ];
        }

        $modFrete = $this->text($transp, 'modFrete') ?? (string) FiscalSaidaDefaults::MODALIDADE_FRETE_SEM;
        $transporta = $this->child($transp, 'transporta');
        $enderTransporta = trim(implode(', ', array_filter([
            $this->text($transporta, 'xEnder'),
        ])));

        $previa = [
            'oficial' => false,
            'simulada' => false,
            'cancelada' => false,
            'formato_envio' => 'xml_nfe',
            'rotulo' => 'NF-e (produto)',
            'modelo' => $this->text($ide, 'mod') ?? '55',
            'aviso' => '',
            'natureza' => (string) ($this->text($ide, 'natOp') ?? ''),
            'informacoes_adicionais' => (string) ($this->text($this->child($inf, 'infAdic'), 'infCpl') ?? ''),
            'data_emissao' => $this->data($dhEmi),
            'data_saida' => $this->data($dhSai),
            'hora_saida' => $this->hora($dhSai),
            'serie_envio' => $serie,
            'numero' => $numero,
            'chave' => $chave,
            'protocolo' => $protocolo,
            'emitente' => [
                'nome' => $this->text($emit, 'xNome'),
                'nome_fantasia' => $this->text($emit, 'xFant'),
                'cnpj' => $this->digits($this->text($emit, 'CNPJ') ?? $this->text($emit, 'CPF')),
                'ie' => $this->text($emit, 'IE'),
                'im' => $this->text($emit, 'IM'),
                'logradouro' => $this->text($emitEnd, 'xLgr'),
                'numero' => $this->text($emitEnd, 'nro'),
                'bairro' => $this->text($emitEnd, 'xBairro'),
                'endereco' => $this->enderecoLinha($emitEnd),
                'municipio' => $this->text($emitEnd, 'xMun'),
                'uf' => $this->text($emitEnd, 'UF'),
                'cep' => $this->digits($this->text($emitEnd, 'CEP')),
                'telefone' => $this->digits($this->text($emitEnd, 'fone')),
                'crt' => $this->intOrNull($this->text($emit, 'CRT')),
            ],
            'destinatario' => [
                'nome' => $this->text($dest, 'xNome'),
                'documento' => $this->digits($this->text($dest, 'CNPJ') ?? $this->text($dest, 'CPF')),
                'endereco' => $this->enderecoLinha($destEnd),
                'bairro' => $this->text($destEnd, 'xBairro'),
                'municipio' => $this->text($destEnd, 'xMun'),
                'uf' => $this->text($destEnd, 'UF'),
                'cep' => $this->digits($this->text($destEnd, 'CEP')),
                'email' => $this->text($dest, 'email'),
                'ie' => $this->text($dest, 'IE'),
            ],
            'itens' => $itens,
            'duplicatas' => $duplicatas,
            'volumes' => $volumes,
            'transporte' => [
                'mod_frete' => $modFrete,
                'mod_frete_label' => Faturamento::modFreteLabel($modFrete),
                'nome' => $this->text($transporta, 'xNome'),
                'documento' => $this->digits($this->text($transporta, 'CNPJ') ?? $this->text($transporta, 'CPF')),
                'ie' => $this->text($transporta, 'IE'),
                'endereco' => $enderTransporta !== '' ? $enderTransporta : null,
                'municipio' => $this->text($transporta, 'xMun'),
                'uf' => $this->text($transporta, 'UF'),
            ],
            'valor_produtos' => $vProd,
            'valor_desconto' => $this->money($this->text($total, 'vDesc')),
            'valor_total' => $vNf,
            'impostos' => [
                'v_bc_icms' => $this->money($this->text($total, 'vBC')),
                'v_icms' => $this->money($this->text($total, 'vICMS')),
                'v_ipi' => $this->money($this->text($total, 'vIPI')),
                'v_ibs_uf' => $this->money($this->text($this->child($gIbs, 'gIBSUF'), 'vIBSUF')),
                'v_ibs_mun' => $this->money($this->text($this->child($gIbs, 'gIBSMun'), 'vIBSMun')),
                'v_cbs' => $this->money($this->text($gCbs, 'vCBS')),
                'v_nf_tot' => $this->money($this->text($this->child($inf, 'total'), 'vNFTot') ?? $vNf),
            ],
            'pedido' => null,
            'pedido_cliente' => null,
            'faturamento' => null,
            'danfse' => null,
        ];

        return [
            'chave' => $chave,
            'protocolo' => $protocolo,
            'numero' => $numero,
            'serie' => $serie,
            'tp_amb' => $tpAmb,
            'ver_aplic' => $this->text($prot, 'verAplic'),
            'previa' => $previa,
        ];
    }

    /** @return array<string, mixed> */
    private function item(SimpleXMLElement $det): array
    {
        $prod = $this->child($det, 'prod');
        $imposto = $this->child($det, 'imposto');
        $icmsGrupo = $this->primeiroFilho($this->child($imposto, 'ICMS'));
        $ipi = $this->child($imposto, 'IPI');
        $ipiGrupo = $this->primeiroFilho($ipi, ['cEnq']);
        $pisGrupo = $this->primeiroFilho($this->child($imposto, 'PIS'));
        $cofinsGrupo = $this->primeiroFilho($this->child($imposto, 'COFINS'));
        $ibs = $this->child($this->child($imposto, 'IBSCBS'), 'gIBSCBS');
        $nItem = (string) ($det['nItem'] ?? '');

        $cstIcms = $this->text($icmsGrupo, 'CST') ?? $this->text($icmsGrupo, 'CSOSN');

        return [
            'numero' => $nItem !== '' ? $nItem : 0,
            'codigo' => $this->text($prod, 'cProd'),
            'descricao' => (string) ($this->text($prod, 'xProd') ?? ''),
            'ncm' => (string) ($this->text($prod, 'NCM') ?? ''),
            'cfop' => (string) ($this->text($prod, 'CFOP') ?? ''),
            'csosn' => $cstIcms,
            'origem' => $this->intOrNull($this->text($icmsGrupo, 'orig')) ?? 0,
            'cst_pis' => $this->text($pisGrupo, 'CST'),
            'cst_cofins' => $this->text($cofinsGrupo, 'CST'),
            'bc_icms' => $this->money($this->text($icmsGrupo, 'vBC')),
            'v_icms' => $this->money($this->text($icmsGrupo, 'vICMS')),
            'p_icms' => $this->pct($this->text($icmsGrupo, 'pICMS')),
            'v_ipi' => $this->money($this->text($ipiGrupo, 'vIPI')),
            'p_ipi' => $this->pct($this->text($ipiGrupo, 'pIPI')),
            'cst_ipi' => $this->text($ipiGrupo, 'CST'),
            'p_ibs_uf' => $this->pct($this->text($this->child($ibs, 'gIBSUF'), 'pIBSUF')),
            'p_ibs_mun' => $this->pct($this->text($this->child($ibs, 'gIBSMun'), 'pIBSMun')),
            'p_cbs' => $this->pct($this->text($this->child($ibs, 'gCBS'), 'pCBS')),
            'v_ibs_uf' => $this->money($this->text($this->child($ibs, 'gIBSUF'), 'vIBSUF')),
            'v_ibs_mun' => $this->money($this->text($this->child($ibs, 'gIBSMun'), 'vIBSMun')),
            'v_cbs' => $this->money($this->text($this->child($ibs, 'gCBS'), 'vCBS')),
            'unidade' => (string) ($this->text($prod, 'uCom') ?? ''),
            'quantidade' => (string) ($this->text($prod, 'qCom') ?? ''),
            'valor_unitario' => (string) ($this->text($prod, 'vUnCom') ?? ''),
            'valor' => $this->money($this->text($prod, 'vProd')),
            'informacoes_adicionais' => $this->text($det, 'infAdProd'),
        ];
    }

    private function loadXml(string $xmlContent): SimpleXMLElement
    {
        $trimmed = trim($xmlContent);
        if ($trimmed === '') {
            throw new InvalidArgumentException('XML da remessa vazio.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($trimmed, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $xml instanceof SimpleXMLElement) {
            throw new InvalidArgumentException('XML da remessa inválido.');
        }

        return $xml;
    }

    private function findInfNFe(SimpleXMLElement $xml): ?SimpleXMLElement
    {
        if (strcasecmp($xml->getName(), 'infNFe') === 0) {
            return $xml;
        }
        $nfe = $this->child($xml, 'NFe') ?? $this->child($this->child($xml, 'nfeProc'), 'NFe') ?? $xml;
        $inf = $this->child($nfe, 'infNFe');

        return $inf;
    }

    private function findInfProt(SimpleXMLElement $xml): ?SimpleXMLElement
    {
        $prot = $this->child($xml, 'protNFe') ?? $this->child($this->child($xml, 'nfeProc'), 'protNFe');

        return $this->child($prot, 'infProt');
    }

    private function chave(SimpleXMLElement $inf, SimpleXMLElement $root, ?SimpleXMLElement $prot): ?string
    {
        $fromProt = $this->digits($this->text($prot, 'chNFe'));
        if (is_string($fromProt) && strlen($fromProt) === 44) {
            return $fromProt;
        }
        $id = (string) ($inf['Id'] ?? '');
        $fromId = $this->digits($id);
        if (is_string($fromId) && strlen($fromId) === 44) {
            return $fromId;
        }
        $fromRoot = $this->digits($this->text($root, 'chNFe'));

        return is_string($fromRoot) && strlen($fromRoot) === 44 ? $fromRoot : null;
    }

    private function enderecoLinha(?SimpleXMLElement $ender): ?string
    {
        $linha = trim(implode(', ', array_filter([
            $this->text($ender, 'xLgr'),
            $this->text($ender, 'nro'),
            $this->text($ender, 'xCpl'),
        ])));

        return $linha !== '' ? $linha : null;
    }

    /** @param  list<string>  $ignorar */
    private function primeiroFilho(?SimpleXMLElement $parent, array $ignorar = []): ?SimpleXMLElement
    {
        if ($parent === null) {
            return null;
        }
        foreach ([$parent->children(), $parent->children(self::NS)] as $children) {
            foreach ($children as $child) {
                if (in_array($child->getName(), $ignorar, true)) {
                    continue;
                }

                return $child;
            }
        }

        return null;
    }

    private function child(?SimpleXMLElement $parent, string $localName): ?SimpleXMLElement
    {
        if ($parent === null) {
            return null;
        }
        foreach ($parent->children() as $child) {
            if (strcasecmp($child->getName(), $localName) === 0) {
                return $child;
            }
        }
        foreach ($parent->children(self::NS) as $child) {
            if (strcasecmp($child->getName(), $localName) === 0) {
                return $child;
            }
        }

        return null;
    }

    /** @return list<SimpleXMLElement> */
    private function namedChildren(?SimpleXMLElement $parent, string $localName): array
    {
        if ($parent === null) {
            return [];
        }
        $out = [];
        foreach ([$parent->children(), $parent->children(self::NS)] as $children) {
            foreach ($children as $child) {
                if (strcasecmp($child->getName(), $localName) === 0) {
                    $out[] = $child;
                }
            }
            if ($out !== []) {
                return $out;
            }
        }

        return [];
    }

    private function text(?SimpleXMLElement $parent, string $localName): ?string
    {
        $node = $this->child($parent, $localName);
        if ($node === null) {
            return null;
        }
        $value = trim((string) $node);

        return $value === '' ? null : $value;
    }

    private function digits(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $d = preg_replace('/\D/', '', $value) ?: '';

        return $d !== '' ? $d : null;
    }

    private function money(?string $value): string
    {
        return PadraoDecimal::roundHalfUp((string) ($value ?? '0'), PadraoDecimal::SCALE_MONEY);
    }

    private function pct(?string $value): string
    {
        return PadraoDecimal::roundHalfUp((string) ($value ?? '0'), PadraoDecimal::SCALE_PERCENT);
    }

    private function intOrNull(?string $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        $n = (int) preg_replace('/\D/', '', $value);

        return $n > 0 || $value === '0' ? $n : null;
    }

    private function data(?string $dh): string
    {
        if ($dh === null || $dh === '') {
            return '';
        }
        try {
            return Carbon::parse($dh)->timezone('America/Sao_Paulo')->toDateString();
        } catch (\Throwable) {
            return substr($dh, 0, 10);
        }
    }

    private function hora(?string $dh): string
    {
        if ($dh === null || $dh === '') {
            return '';
        }
        try {
            return Carbon::parse($dh)->timezone('America/Sao_Paulo')->format('H:i:s');
        } catch (\Throwable) {
            return strlen($dh) >= 19 ? substr($dh, 11, 8) : '';
        }
    }
}

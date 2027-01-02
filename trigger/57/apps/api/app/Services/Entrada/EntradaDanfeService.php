<?php

namespace App\Services\Entrada;

use App\Models\DocumentoEntrada;
use App\Services\Fiscal\NfeXmlItemImposto;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Monta o DANFE de uma NF-e recebida a partir do XML guardado,
 * no mesmo conjunto de campos usado pela emissão.
 */
final class EntradaDanfeService
{
    /**
     * @return array<string, mixed>
     */
    public function paraDocumento(DocumentoEntrada $doc): array
    {
        if (! $doc->xml_path || ! Storage::disk('local')->exists($doc->xml_path)) {
            throw ValidationException::withMessages(['xml' => 'XML desta NF-e não está guardado.']);
        }

        return $this->deXml((string) Storage::disk('local')->get($doc->xml_path), $doc);
    }

    /**
     * @return array<string, mixed>
     */
    public function deXml(string $xml, ?DocumentoEntrada $doc = null): array
    {
        $dom = new \DOMDocument('1.0', 'UTF-8');
        if (! @$dom->loadXML($xml)) {
            throw ValidationException::withMessages(['xml' => 'XML desta NF-e está inválido.']);
        }
        $xp = new \DOMXPath($dom);
        $inf = $xp->query('//*[local-name()="infNFe"]')->item(0);
        if (! $inf instanceof \DOMElement) {
            throw ValidationException::withMessages(['xml' => 'DANFE exige o XML completo da NF-e.']);
        }

        $ide = $this->filho($xp, $inf, 'ide');
        $emit = $this->filho($xp, $inf, 'emit');
        $dest = $this->filho($xp, $inf, 'dest');
        $enderEmit = $emit instanceof \DOMElement ? $this->filho($xp, $emit, 'enderEmit') : null;
        $enderDest = $dest instanceof \DOMElement ? $this->filho($xp, $dest, 'enderDest') : null;
        $tot = $this->filho($xp, $inf, 'ICMSTot');
        $transp = $this->filho($xp, $inf, 'transp');
        $transporta = $transp instanceof \DOMElement ? $this->filho($xp, $transp, 'transporta') : null;

        $chave = preg_replace('/\D/', '', $inf->getAttribute('Id')) ?: '';
        if (strlen($chave) !== 44) {
            $chave = preg_replace('/\D/', '', $this->texto($xp, $dom, 'chNFe')) ?: (string) ($doc?->chave ?? '');
        }

        $tpAmb = $this->texto($xp, $ide, 'tpAmb');
        $homolog = $tpAmb === '2';
        $protocolo = $this->texto($xp, $dom, 'nProt');
        $dhEmi = $this->texto($xp, $ide, 'dhEmi') ?: $this->texto($xp, $ide, 'dEmi');
        $dhSai = $this->texto($xp, $ide, 'dhSaiEnt') ?: $this->texto($xp, $ide, 'dSaiEnt') ?: $dhEmi;
        $autorizado = $this->texto($xp, $dom, 'dhRecbto') ?: $dhEmi;
        $tpNf = (int) ($this->texto($xp, $ide, 'tpNF') ?: '1');

        $itens = [];
        $dets = $xp->query('.//*[local-name()="det"]', $inf);
        if ($dets !== false) {
            foreach ($dets as $det) {
                if (! $det instanceof \DOMElement) {
                    continue;
                }
                $prod = $this->filho($xp, $det, 'prod');
                $imposto = $this->filho($xp, $det, 'imposto');
                $icms = $imposto instanceof \DOMElement ? $this->filho($xp, $imposto, 'ICMS') : null;
                $pis = $imposto instanceof \DOMElement ? $this->filho($xp, $imposto, 'PIS') : null;
                $cofins = $imposto instanceof \DOMElement ? $this->filho($xp, $imposto, 'COFINS') : null;
                $trib = NfeXmlItemImposto::doImposto($xp, $imposto instanceof \DOMElement ? $imposto : null);
                $itens[] = [
                    'numero' => (int) ($det->getAttribute('nItem') ?: count($itens) + 1),
                    'codigo' => $this->texto($xp, $prod, 'cProd'),
                    'descricao' => $this->texto($xp, $prod, 'xProd'),
                    'ncm' => $this->texto($xp, $prod, 'NCM'),
                    'cfop' => $this->texto($xp, $prod, 'CFOP'),
                    'origem' => (int) ($this->texto($xp, $icms, 'orig') ?: '0'),
                    'csosn' => $this->texto($xp, $icms, 'CSOSN') ?: null,
                    'cst' => $this->texto($xp, $icms, 'CST') ?: null,
                    'unidade' => $this->texto($xp, $prod, 'uCom') ?: 'UN',
                    'quantidade' => $this->texto($xp, $prod, 'qCom') ?: '0',
                    'valor_unitario' => $this->texto($xp, $prod, 'vUnCom') ?: '0',
                    'valor' => $this->texto($xp, $prod, 'vProd') ?: '0',
                    'bc_icms' => $trib['bc_icms'],
                    'v_icms' => $trib['v_icms'],
                    'p_icms' => $trib['p_icms'],
                    'v_ipi' => $trib['v_ipi'],
                    'p_ipi' => $trib['p_ipi'],
                    'cst_pis' => $this->texto($xp, $pis, 'CST') ?: null,
                    'cst_cofins' => $this->texto($xp, $cofins, 'CST') ?: null,
                    'inf_ad_prod' => $this->texto($xp, $det, 'infAdProd') ?: null,
                ];
            }
        }

        $duplicatas = [];
        $dups = $xp->query('.//*[local-name()="dup"]', $inf);
        if ($dups !== false) {
            foreach ($dups as $dup) {
                if (! $dup instanceof \DOMElement) {
                    continue;
                }
                $duplicatas[] = [
                    'numero' => $this->texto($xp, $dup, 'nDup') ?: (string) (count($duplicatas) + 1),
                    'vencimento' => $this->texto($xp, $dup, 'dVenc') ?: null,
                    'valor' => $this->texto($xp, $dup, 'vDup') ?: '0.00',
                ];
            }
        }

        $volumes = [];
        if ($transp instanceof \DOMElement) {
            $vols = $xp->query('.//*[local-name()="vol"]', $transp);
            if ($vols !== false) {
                foreach ($vols as $vol) {
                    if (! $vol instanceof \DOMElement) {
                        continue;
                    }
                    $volumes[] = [
                        'quantidade' => $this->texto($xp, $vol, 'qVol') ?: null,
                        'especie' => $this->texto($xp, $vol, 'esp') ?: null,
                        'marca' => $this->texto($xp, $vol, 'marca') ?: null,
                        'numeracao' => $this->texto($xp, $vol, 'nVol') ?: null,
                        'peso_bruto' => $this->texto($xp, $vol, 'pesoB') ?: null,
                        'peso_liquido' => $this->texto($xp, $vol, 'pesoL') ?: null,
                    ];
                }
            }
        }

        $modFrete = $transp instanceof \DOMElement ? ($this->texto($xp, $transp, 'modFrete') ?: '9') : '9';
        $infCpl = $this->texto($xp, $inf, 'infCpl');
        $infFisco = $this->texto($xp, $inf, 'infAdFisco');

        return [
            'origem' => 'XML',
            'ambiente' => $homolog ? 'homologacao' : 'producao',
            'oficial' => ! $homolog && $protocolo !== '',
            'simulada' => false,
            'homolog' => $homolog,
            'tp_nf' => $tpNf,
            'numero' => (int) ($this->texto($xp, $ide, 'nNF') ?: ($doc?->numero ?? 0)),
            'serie' => (int) ($this->texto($xp, $ide, 'serie') ?: ($doc?->serie ?? 0)),
            'chave' => $chave,
            'protocolo' => $protocolo !== '' ? $protocolo : null,
            'data_emissao' => $dhEmi !== '' ? $dhEmi : null,
            'data_saida' => $dhSai !== '' ? $dhSai : null,
            'hora_saida' => $this->hora($dhSai),
            'autorizado_em' => $autorizado !== '' ? $autorizado : null,
            'natureza' => $this->texto($xp, $ide, 'natOp'),
            'faturamento' => $doc?->codigo,
            'emitente' => $this->pessoa($xp, $emit, $enderEmit, true),
            'destinatario' => $this->pessoa($xp, $dest, $enderDest, false),
            'duplicatas' => $duplicatas,
            'impostos' => [
                'v_bc_icms' => $this->texto($xp, $tot, 'vBC') ?: '0.00',
                'v_icms' => $this->texto($xp, $tot, 'vICMS') ?: '0.00',
                'v_bc_st' => $this->texto($xp, $tot, 'vBCST') ?: '0.00',
                'v_st' => $this->texto($xp, $tot, 'vST') ?: '0.00',
                'v_frete' => $this->texto($xp, $tot, 'vFrete') ?: '0.00',
                'v_seguro' => $this->texto($xp, $tot, 'vSeg') ?: '0.00',
                'v_desc' => $this->texto($xp, $tot, 'vDesc') ?: '0.00',
                'v_outro' => $this->texto($xp, $tot, 'vOutro') ?: '0.00',
                'v_ipi' => $this->texto($xp, $tot, 'vIPI') ?: '0.00',
                'v_prod' => $this->texto($xp, $tot, 'vProd') ?: '0.00',
                'v_nf' => $this->texto($xp, $tot, 'vNF') ?: (string) ($doc?->valor_total ?? '0.00'),
            ],
            'transporte' => [
                'nome' => $this->texto($xp, $transporta, 'xNome') ?: null,
                'documento' => $this->texto($xp, $transporta, 'CNPJ') ?: $this->texto($xp, $transporta, 'CPF') ?: null,
                'mod_frete' => $modFrete,
                'mod_frete_label' => $this->frete($modFrete),
                'endereco' => $this->texto($xp, $transporta, 'xEnder') ?: null,
                'municipio' => $this->texto($xp, $transporta, 'xMun') ?: null,
                'uf' => $this->texto($xp, $transporta, 'UF') ?: null,
                'ie' => $this->texto($xp, $transporta, 'IE') ?: null,
            ],
            'volumes' => $volumes,
            'totais' => [
                'produtos' => $this->texto($xp, $tot, 'vProd') ?: '0.00',
                'frete' => $this->texto($xp, $tot, 'vFrete') ?: '0.00',
                'nf' => $this->texto($xp, $tot, 'vNF') ?: (string) ($doc?->valor_total ?? '0.00'),
            ],
            'itens' => $itens,
            'informacoes_adicionais' => trim($infCpl.($infFisco !== '' ? ' '.$infFisco : '')),
            'selo' => $homolog ? 'AMBIENTE DE HOMOLOGAÇÃO — SEM VALOR FISCAL' : null,
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function pessoa(\DOMXPath $xp, ?\DOMElement $no, ?\DOMElement $ender, bool $emitente): array
    {
        $log = $this->texto($xp, $ender, 'xLgr');
        $nro = $this->texto($xp, $ender, 'nro');
        $endereco = trim(implode(', ', array_filter([$log, $nro])));

        return [
            'nome' => $this->texto($xp, $no, 'xNome') ?: null,
            'fantasia' => $emitente ? ($this->texto($xp, $no, 'xFant') ?: null) : null,
            'cnpj' => $emitente ? ($this->texto($xp, $no, 'CNPJ') ?: $this->texto($xp, $no, 'CPF') ?: null) : null,
            'documento' => $emitente ? null : ($this->texto($xp, $no, 'CNPJ') ?: $this->texto($xp, $no, 'CPF') ?: null),
            'ie' => $this->texto($xp, $no, 'IE') ?: null,
            'telefone' => $this->fone($this->texto($xp, $ender, 'fone') ?: $this->texto($xp, $no, 'fone')),
            'logradouro' => $log ?: null,
            'numero' => $nro ?: null,
            'bairro' => $this->texto($xp, $ender, 'xBairro') ?: null,
            'cep' => $this->texto($xp, $ender, 'CEP') ?: null,
            'municipio' => $this->texto($xp, $ender, 'xMun') ?: null,
            'uf' => $this->texto($xp, $ender, 'UF') ?: null,
            'endereco' => $endereco !== '' ? $endereco : null,
        ];
    }

    private function filho(\DOMXPath $xp, ?\DOMNode $ctx, string $nome): ?\DOMElement
    {
        if (! $ctx instanceof \DOMNode) {
            return null;
        }
        $nodes = $xp->query('.//*[local-name()="'.$nome.'"]', $ctx);
        $item = $nodes !== false ? $nodes->item(0) : null;

        return $item instanceof \DOMElement ? $item : null;
    }

    private function texto(\DOMXPath $xp, ?\DOMNode $ctx, string $nome): string
    {
        if (! $ctx instanceof \DOMNode) {
            return '';
        }
        $nodes = $xp->query('.//*[local-name()="'.$nome.'"]', $ctx);
        if ($nodes === false || $nodes->length < 1) {
            return '';
        }

        return trim((string) $nodes->item(0)?->textContent);
    }

    private function hora(string $valor): ?string
    {
        if (preg_match('/T(\d{2}:\d{2}:\d{2})/', $valor, $m)) {
            return $m[1];
        }

        return null;
    }

    private function fone(string $fone): ?string
    {
        $d = preg_replace('/\D/', '', $fone) ?: '';
        if (strlen($d) === 10) {
            return sprintf('(%s) %s-%s', substr($d, 0, 2), substr($d, 2, 4), substr($d, 6));
        }
        if (strlen($d) === 11) {
            return sprintf('(%s) %s-%s', substr($d, 0, 2), substr($d, 2, 5), substr($d, 7));
        }

        return $fone !== '' ? $fone : null;
    }

    private function frete(string $codigo): string
    {
        return match ($codigo) {
            '0' => 'CIF (emitente)',
            '1' => 'FOB (destinatário)',
            '2' => 'Terceiros',
            '3' => 'Próprio por conta do remetente',
            '4' => 'Próprio por conta do destinatário',
            default => 'Sem frete',
        };
    }
}

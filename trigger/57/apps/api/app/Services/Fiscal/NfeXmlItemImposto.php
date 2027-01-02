<?php

namespace App\Services\Fiscal;

/**
 * Imposto do item no DANFE — eco do XML autorizado.
 * Tag ausente (CSOSN 102, CST 40/41, IPINT) vira 0,00. Não recalcula.
 */
final class NfeXmlItemImposto
{
    /**
     * @return array{bc_icms: string, v_icms: string, p_icms: string, v_ipi: string, p_ipi: string}
     */
    public static function zeros(): array
    {
        return [
            'bc_icms' => '0.00',
            'v_icms' => '0.00',
            'p_icms' => '0.00',
            'v_ipi' => '0.00',
            'p_ipi' => '0.00',
        ];
    }

    /**
     * @return array{bc_icms: string, v_icms: string, p_icms: string, v_ipi: string, p_ipi: string}
     */
    public static function doImposto(?\DOMXPath $xp, ?\DOMElement $imposto): array
    {
        if (! $xp instanceof \DOMXPath || ! $imposto instanceof \DOMElement) {
            return self::zeros();
        }

        $icmsGrupo = self::primeiroFilho(self::filho($xp, $imposto, 'ICMS'));
        $ipiGrupo = self::primeiroFilho(self::filho($xp, $imposto, 'IPI'), ['cEnq']);

        return [
            'bc_icms' => self::valor($xp, $icmsGrupo, 'vBC'),
            'v_icms' => self::valor($xp, $icmsGrupo, 'vICMS'),
            'p_icms' => self::valor($xp, $icmsGrupo, 'pICMS'),
            'v_ipi' => self::valor($xp, $ipiGrupo, 'vIPI'),
            'p_ipi' => self::valor($xp, $ipiGrupo, 'pIPI'),
        ];
    }

    /**
     * @return array{
     *   itens: array<int, array{codigo: string, bc_icms: string, v_icms: string, p_icms: string, v_ipi: string, p_ipi: string}>,
     *   totais: array{v_bc_icms: string, v_icms: string, v_ipi: string}|null
     * }
     */
    public static function doXml(string $xml): array
    {
        $vazio = ['itens' => [], 'totais' => null];
        if (trim($xml) === '') {
            return $vazio;
        }

        $dom = new \DOMDocument;
        $anterior = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($anterior);
        if (! $ok) {
            return $vazio;
        }

        $xp = new \DOMXPath($dom);
        $inf = $xp->query('//*[local-name()="infNFe"]')->item(0);
        if (! $inf instanceof \DOMElement) {
            return $vazio;
        }

        $itens = [];
        $dets = $xp->query('./*[local-name()="det"]', $inf);
        if ($dets !== false) {
            foreach ($dets as $det) {
                if (! $det instanceof \DOMElement) {
                    continue;
                }
                $n = (int) $det->getAttribute('nItem');
                if ($n < 1) {
                    continue;
                }
                $prod = self::filho($xp, $det, 'prod');
                $itens[$n] = array_merge(
                    ['codigo' => self::texto($xp, $prod, 'cProd')],
                    self::doImposto($xp, self::filho($xp, $det, 'imposto')),
                );
            }
        }

        $totNodes = $xp->query('.//*[local-name()="ICMSTot"]', $inf);
        $tot = $totNodes !== false ? $totNodes->item(0) : null;
        $totais = $tot instanceof \DOMElement
            ? [
                'v_bc_icms' => self::valor($xp, $tot, 'vBC'),
                'v_icms' => self::valor($xp, $tot, 'vICMS'),
                'v_ipi' => self::valor($xp, $tot, 'vIPI'),
            ]
            : null;

        return ['itens' => $itens, 'totais' => $totais];
    }

    private static function filho(\DOMXPath $xp, ?\DOMNode $ctx, string $nome): ?\DOMElement
    {
        if (! $ctx instanceof \DOMNode) {
            return null;
        }
        $nodes = $xp->query('./*[local-name()="'.$nome.'"]', $ctx);
        $item = $nodes !== false ? $nodes->item(0) : null;

        return $item instanceof \DOMElement ? $item : null;
    }

    /**
     * @param  list<string>  $ignorar
     */
    private static function primeiroFilho(?\DOMElement $no, array $ignorar = []): ?\DOMElement
    {
        if (! $no instanceof \DOMElement) {
            return null;
        }
        foreach ($no->childNodes as $filho) {
            if (! $filho instanceof \DOMElement) {
                continue;
            }
            $nome = $filho->localName ?: $filho->nodeName;
            if (in_array($nome, $ignorar, true)) {
                continue;
            }

            return $filho;
        }

        return null;
    }

    private static function valor(\DOMXPath $xp, ?\DOMNode $ctx, string $nome): string
    {
        $txt = self::texto($xp, $ctx, $nome);

        return $txt !== '' ? $txt : '0.00';
    }

    private static function texto(\DOMXPath $xp, ?\DOMNode $ctx, string $nome): string
    {
        if (! $ctx instanceof \DOMNode) {
            return '';
        }
        $nodes = $xp->query('./*[local-name()="'.$nome.'"]', $ctx);
        if ($nodes === false || $nodes->length < 1) {
            return '';
        }

        return trim((string) $nodes->item(0)?->textContent);
    }
}

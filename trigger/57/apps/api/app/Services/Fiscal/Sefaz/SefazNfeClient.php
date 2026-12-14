<?php

namespace App\Services\Fiscal\Sefaz;

use RuntimeException;

/**
 * Cliente SOAP real — NFeAutorizacao4 / NFeRetAutorizacao4 / NFeRecepcaoEvento4.
 */
final class SefazNfeClient implements NfeSefazClient
{
    public function __construct(
        private readonly SefazNfeSoapClient $soap,
        private readonly SefazNfeUrlResolver $urls,
    ) {}

    public function autorizar(string $uf, int $tpAmb, string $xmlNfeAssinado, array $cert): NfeSefazResultado
    {
        $urls = $this->urls->urls($uf, $tpAmb);
        $idLote = str_pad((string) random_int(1, 999999999999999), 15, '0', STR_PAD_LEFT);
        $enviNFe = '<enviNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .'<idLote>'.$idLote.'</idLote><indSinc>1</indSinc>'
            .$this->stripDecl($xmlNfeAssinado)
            .'</enviNFe>';

        $ns = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeAutorizacao4';
        $envelope = $this->soap->envelope($enviNFe, $ns);
        $resp = $this->soap->post(
            $urls['autorizacao'],
            $ns.'/nfeAutorizacaoLote',
            $envelope,
            $cert
        );

        return $this->parseAutorizacao($resp, $tpAmb, $xmlNfeAssinado);
    }

    public function consultarRecibo(string $uf, int $tpAmb, string $recibo, array $cert, ?string $xmlNfeAssinado = null): NfeSefazResultado
    {
        $urls = $this->urls->urls($uf, $tpAmb);
        $cons = '<consReciNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .'<tpAmb>'.$tpAmb.'</tpAmb><nRec>'.$this->esc($recibo).'</nRec></consReciNFe>';
        $ns = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeRetAutorizacao4';
        $envelope = $this->soap->envelope($cons, $ns);
        $resp = $this->soap->post(
            $urls['ret_autorizacao'],
            $ns.'/nfeRetAutorizacaoLote',
            $envelope,
            $cert
        );

        return $this->parseAutorizacao($resp, $tpAmb, $xmlNfeAssinado);
    }

    public function enviarEvento(string $uf, int $tpAmb, string $xmlEventoAssinado, array $cert): NfeSefazResultado
    {
        $uf = strtoupper(trim($uf));
        $eventoUrl = $uf === 'AN'
            ? $this->urls->eventoAnUrl($tpAmb)
            : $this->urls->urls($uf, $tpAmb)['evento'];
        $idLote = str_pad((string) random_int(1, 999999999999999), 15, '0', STR_PAD_LEFT);
        $envEvento = '<envEvento xmlns="http://www.portalfiscal.inf.br/nfe" versao="1.00">'
            .'<idLote>'.$idLote.'</idLote>'
            .$this->stripDecl($xmlEventoAssinado)
            .'</envEvento>';
        $ns = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeRecepcaoEvento4';
        $envelope = $this->soap->envelope($envEvento, $ns);
        $resp = $this->soap->post(
            $eventoUrl,
            $ns.'/nfeRecepcaoEvento',
            $envelope,
            $cert
        );

        return $this->parseEvento($resp);
    }

    public function consultarChave(string $uf, int $tpAmb, string $chave, array $cert): NfeSefazResultado
    {
        $chave = preg_replace('/\D/', '', $chave) ?: '';
        if (strlen($chave) !== 44) {
            throw new RuntimeException('Chave de acesso inválida para consulta SEFAZ.');
        }

        $url = $this->urls->consultaUrl($uf, $tpAmb);
        $cons = '<consSitNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .'<tpAmb>'.$tpAmb.'</tpAmb>'
            .'<xServ>CONSULTAR</xServ>'
            .'<chNFe>'.$chave.'</chNFe>'
            .'</consSitNFe>';
        $ns = 'http://www.portalfiscal.inf.br/nfe/wsdl/NFeConsultaProtocolo4';
        $resp = $this->soap->post(
            $url,
            $ns.'/nfeConsultaNF',
            $this->soap->envelope($cons, $ns),
            $cert
        );

        return $this->parseConsultaChave($resp, $chave);
    }

    private function parseConsultaChave(string $resp, string $chaveInformada): NfeSefazResultado
    {
        $cStat = $this->tag($resp, 'cStat') ?? '';
        $xMotivo = $this->tag($resp, 'xMotivo') ?? '';
        // Preferir cStat/xMotivo do protNFe quando houver (igual autorização).
        if (preg_match_all('/<cStat>(\d+)<\/cStat>/', $resp, $allStat) && count($allStat[1]) > 1) {
            $cStat = $allStat[1][count($allStat[1]) - 1];
        }
        if (preg_match_all('/<xMotivo>([^<]*)<\/xMotivo>/', $resp, $allMot) && count($allMot[1]) > 1) {
            $xMotivo = html_entity_decode($allMot[1][count($allMot[1]) - 1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
        }
        $chave = $this->tag($resp, 'chNFe') ?: $chaveInformada;
        $prot = $this->tag($resp, 'nProt');

        if (in_array($cStat, ['100', '150'], true)) {
            return new NfeSefazResultado(
                status: NfeSefazResultado::STATUS_AUTORIZADO,
                mensagem: $xMotivo !== '' ? $xMotivo : 'Autorizado o uso da NF-e',
                cStat: $cStat,
                chave: $chave,
                numero: (int) substr($chave, 25, 9),
                serie: (int) substr($chave, 22, 3),
                protocolo: $prot,
                xmlRetorno: $resp,
                body: ['cStat' => $cStat, 'xMotivo' => $xMotivo, 'fonte' => 'consulta_protocolo'],
            );
        }
        if (in_array($cStat, ['101', '151'], true)) {
            return new NfeSefazResultado(
                status: NfeSefazResultado::STATUS_CANCELADO,
                mensagem: $xMotivo !== '' ? $xMotivo : 'NF-e cancelada',
                cStat: $cStat,
                chave: $chave,
                protocolo: $prot,
                xmlRetorno: $resp,
                body: ['cStat' => $cStat, 'xMotivo' => $xMotivo, 'fonte' => 'consulta_protocolo'],
            );
        }
        if ($cStat === '217') {
            return new NfeSefazResultado(
                status: NfeSefazResultado::STATUS_REJEITADO,
                mensagem: $xMotivo !== '' ? $xMotivo : 'NF-e não consta na base de dados da SEFAZ',
                cStat: $cStat,
                chave: $chave,
                xmlRetorno: $resp,
                body: ['cStat' => $cStat, 'xMotivo' => $xMotivo, 'fonte' => 'consulta_protocolo'],
            );
        }
        if ($cStat === '') {
            return new NfeSefazResultado(
                status: NfeSefazResultado::STATUS_ERRO,
                mensagem: 'Resposta SEFAZ de consulta sem cStat',
                xmlRetorno: $resp,
                httpStatus: 502,
                body: ['raw' => mb_substr($resp, 0, 4000), 'fonte' => 'consulta_protocolo'],
            );
        }

        return new NfeSefazResultado(
            status: NfeSefazResultado::STATUS_REJEITADO,
            mensagem: $xMotivo !== '' ? $xMotivo : 'Consulta SEFAZ cStat '.$cStat,
            cStat: $cStat,
            chave: $chave,
            protocolo: $prot,
            xmlRetorno: $resp,
            body: ['cStat' => $cStat, 'xMotivo' => $xMotivo, 'fonte' => 'consulta_protocolo'],
        );
    }

    private function parseAutorizacao(string $resp, int $tpAmb, ?string $xmlNfeAssinado = null): NfeSefazResultado
    {
        $cStat = $this->tag($resp, 'cStat') ?? '';
        $xMotivo = $this->tag($resp, 'xMotivo') ?? '';
        $recibo = $this->tag($resp, 'nRec');
        $chave = $this->tag($resp, 'chNFe');
        $prot = $this->tag($resp, 'nProt');

        // Preferir cStat/xMotivo do protocolo interno quando o lote veio 104.
        $protCStat = $cStat;
        $protMotivo = $xMotivo;
        if (preg_match_all('/<cStat>(\d+)<\/cStat>/', $resp, $allStat) && count($allStat[1]) > 1) {
            $protCStat = $allStat[1][count($allStat[1]) - 1];
        }
        if (preg_match_all('/<xMotivo>([^<]*)<\/xMotivo>/', $resp, $allMot) && count($allMot[1]) > 1) {
            $protMotivo = html_entity_decode($allMot[1][count($allMot[1]) - 1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
        }

        // 100 = autorizado; 104 = lote processado com prot; 103/105 = em processamento
        if (in_array($cStat, ['100', '150'], true) || ($cStat === '104' && $prot !== null)) {
            if (in_array($protCStat, ['100', '150'], true) || $cStat === '100') {
                $serie = $chave ? (int) substr($chave, 22, 3) : null;
                $numero = $chave ? (int) substr($chave, 25, 9) : null;
                $nfeProc = $this->montarNfeProc($resp, $xmlNfeAssinado);

                return new NfeSefazResultado(
                    status: NfeSefazResultado::STATUS_AUTORIZADO,
                    mensagem: $protMotivo !== '' ? $protMotivo : 'Autorizado o uso da NF-e',
                    cStat: $protCStat,
                    chave: $chave,
                    numero: $numero,
                    serie: $serie,
                    protocolo: $prot,
                    recibo: $recibo,
                    xmlNfe: $nfeProc,
                    xmlRetorno: $resp,
                    body: [
                        'cStat' => $protCStat,
                        'xMotivo' => $protMotivo,
                        'raw' => mb_substr($resp, 0, 4000),
                    ],
                );
            }

            // 104 + prot com rejeição (ex.: 539, 215) — expor o motivo interno.
            return new NfeSefazResultado(
                status: NfeSefazResultado::STATUS_REJEITADO,
                mensagem: $protMotivo !== '' ? $protMotivo : 'Rejeição SEFAZ '.$protCStat,
                cStat: $protCStat,
                chave: $chave,
                recibo: $recibo,
                xmlRetorno: $resp,
                body: [
                    'cStat' => $protCStat,
                    'xMotivo' => $protMotivo,
                    'cStat_lote' => $cStat,
                    'raw' => mb_substr($resp, 0, 4000),
                ],
            );
        }

        if (in_array($cStat, ['103', '105'], true) || ($recibo !== null && $prot === null && $cStat === '104')) {
            return new NfeSefazResultado(
                status: NfeSefazResultado::STATUS_PROCESSANDO,
                mensagem: $xMotivo !== '' ? $xMotivo : 'Lote em processamento',
                cStat: $cStat,
                recibo: $recibo,
                xmlRetorno: $resp,
                body: ['cStat' => $cStat, 'xMotivo' => $xMotivo, 'nRec' => $recibo],
            );
        }

        if ($cStat === '') {
            return new NfeSefazResultado(
                status: NfeSefazResultado::STATUS_ERRO,
                mensagem: 'Resposta SEFAZ sem cStat',
                xmlRetorno: $resp,
                httpStatus: 502,
                body: ['raw' => mb_substr($resp, 0, 4000)],
            );
        }

        return new NfeSefazResultado(
            status: NfeSefazResultado::STATUS_REJEITADO,
            mensagem: ($protMotivo !== '' ? $protMotivo : ($xMotivo !== '' ? $xMotivo : 'Rejeição SEFAZ '.$cStat)),
            cStat: $protCStat !== '' ? $protCStat : $cStat,
            chave: $chave,
            recibo: $recibo,
            xmlRetorno: $resp,
            body: [
                'cStat' => $protCStat !== '' ? $protCStat : $cStat,
                'xMotivo' => $protMotivo !== '' ? $protMotivo : $xMotivo,
                'raw' => mb_substr($resp, 0, 4000),
            ],
        );
    }

    private function parseEvento(string $resp): NfeSefazResultado
    {
        $cStat = $this->tag($resp, 'cStat') ?? '';
        // Eventos: 135/136 ok
        if (preg_match_all('/<cStat>(\d+)<\/cStat>/', $resp, $all) && count($all[1]) > 1) {
            $cStat = $all[1][count($all[1]) - 1];
        }
        $xMotivo = $this->tag($resp, 'xMotivo') ?? '';
        if (preg_match_all('/<xMotivo>([^<]*)<\/xMotivo>/', $resp, $m) && count($m[1]) > 1) {
            $xMotivo = html_entity_decode($m[1][count($m[1]) - 1], ENT_XML1 | ENT_QUOTES, 'UTF-8');
        }
        $prot = $this->tag($resp, 'nProt');
        $chave = $this->tag($resp, 'chNFe');
        $tp = $this->tag($resp, 'tpEvento');

        if (in_array($cStat, ['135', '136', '155'], true)) {
            $status = $tp === '110111'
                ? NfeSefazResultado::STATUS_CANCELADO
                : NfeSefazResultado::STATUS_AUTORIZADO;

            return new NfeSefazResultado(
                status: $status,
                mensagem: $xMotivo,
                cStat: $cStat,
                chave: $chave,
                protocolo: $prot,
                xmlRetorno: $resp,
                body: ['cStat' => $cStat, 'xMotivo' => $xMotivo, 'tpEvento' => $tp],
            );
        }

        if ($cStat === '') {
            throw new RuntimeException('Resposta de evento SEFAZ sem cStat.');
        }

        return new NfeSefazResultado(
            status: NfeSefazResultado::STATUS_REJEITADO,
            mensagem: $xMotivo !== '' ? $xMotivo : 'Evento rejeitado '.$cStat,
            cStat: $cStat,
            chave: $chave,
            xmlRetorno: $resp,
            body: ['cStat' => $cStat, 'xMotivo' => $xMotivo],
        );
    }

    private function montarNfeProc(string $resp, ?string $xmlNfeAssinado = null): ?string
    {
        $nfeXml = null;
        if (is_string($xmlNfeAssinado) && $xmlNfeAssinado !== '') {
            if (preg_match('/<(?:\w+:)?NFe\b[^>]*>.*?<\/(?:\w+:)?NFe>/s', $xmlNfeAssinado, $nfe)) {
                $nfeXml = $nfe[0];
            }
        }
        if ($nfeXml === null && preg_match('/<(?:\w+:)?NFe\b[^>]*>.*?<\/(?:\w+:)?NFe>/s', $resp, $nfe)) {
            $nfeXml = $nfe[0];
        }
        if ($nfeXml === null) {
            return null;
        }
        if (! preg_match('/<(?:\w+:)?protNFe\b[^>]*>.*?<\/(?:\w+:)?protNFe>/s', $resp, $prot)) {
            return null;
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .$this->stripDecl($nfeXml).$prot[0]
            .'</nfeProc>';
    }

    private function tag(string $xml, string $name, int $index = 0): ?string
    {
        if (! preg_match_all('/<(?:\w+:)?'.$name.'>([^<]*)<\/(?:\w+:)?'.$name.'>/', $xml, $m)) {
            return null;
        }

        return isset($m[1][$index]) ? html_entity_decode($m[1][$index], ENT_XML1 | ENT_QUOTES, 'UTF-8') : null;
    }

    private function stripDecl(string $xml): string
    {
        $xml = preg_replace('/<\?xml[^?]*\?>\s*/', '', $xml) ?? $xml;
        $xml = preg_replace('/>\s+</', '><', $xml) ?? $xml;
        $xml = preg_replace("/[\r\n\t]/", '', $xml) ?? $xml;

        return $xml;
    }

    private function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}

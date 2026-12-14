<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\Empresa;
use App\Services\A1\CertificadoA1Service;
use Illuminate\Validation\ValidationException;

/**
 * Manifestação do destinatário — Ciência da Operação (tpEvento 210210, cOrgao=91).
 * Necessária para o Ambiente Nacional liberar o XML completo (procNFe) após resNFe.
 */
final class NfeManifestacaoDestinatarioService
{
    public const TP_CIENCIA = '210210';

    public const DESC_CIENCIA = 'Ciencia da Operacao';

    /** cStat em que o evento já vale (ou já estava registrado). */
    private const CSTAT_OK = ['135', '136', '573'];

    public function __construct(
        private readonly NfeSefazClient $client,
        private readonly NfeXmlSigner $signer,
        private readonly NfeAutorizacaoService $autorizacao,
        private readonly CertificadoA1Service $a1,
    ) {}

    /**
     * @param  array{path: string, senha: string}|null  $material  Reaproveita A1 já materializado.
     * @return array{ok: bool, c_stat: ?string, mensagem: string, protocolo: ?string, ja_registrado: bool}
     */
    public function cienciaDaOperacao(Empresa $empresa, string $chave, ?array $material = null): array
    {
        $chave = preg_replace('/\D/', '', $chave) ?: '';
        if (strlen($chave) !== 44) {
            throw ValidationException::withMessages(['chave' => 'Chave inválida para ciência da operação.']);
        }

        $driver = strtolower((string) config('literp.nfe.driver', config('literp.dfe.driver', 'sefaz')));
        $ownMaterial = false;
        try {
            if ($driver === 'fake') {
                $cert = ['path' => '', 'senha' => ''];
                $assinado = $this->montarEventoCiencia($empresa, $chave);
            } else {
                if (! $this->a1->aptoOperacional($empresa)) {
                    throw ValidationException::withMessages([
                        'a1' => 'A1 apto obrigatório para ciência da operação no fisco.',
                    ]);
                }
                if ($material === null) {
                    $material = $this->a1->materializar();
                    $ownMaterial = true;
                }
                $cert = ['path' => $material['path'], 'senha' => $material['senha']];
                $assinado = $this->signer->assinarEvento($this->montarEventoCiencia($empresa, $chave), $cert);
            }

            // Manifestação exige cOrgao=91 e o WS do Ambiente Nacional.
            $resultado = $this->client->enviarEvento(
                'AN',
                $this->autorizacao->tpAmb(),
                $assinado,
                $cert,
            );

            $cStat = (string) ($resultado->cStat ?? '');
            $ok = in_array($cStat, self::CSTAT_OK, true)
                || $resultado->status === NfeSefazResultado::STATUS_AUTORIZADO;

            return [
                'ok' => $ok,
                'c_stat' => $cStat !== '' ? $cStat : null,
                'mensagem' => $resultado->mensagem !== '' ? $resultado->mensagem : ('Evento '.$cStat),
                'protocolo' => $resultado->protocolo,
                'ja_registrado' => $cStat === '573',
            ];
        } finally {
            if ($ownMaterial) {
                $this->a1->liberar($material);
            }
        }
    }

    private function montarEventoCiencia(Empresa $empresa, string $chave): string
    {
        $cnpj = str_pad(preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '0', 14, '0', STR_PAD_LEFT);
        $tpAmb = $this->autorizacao->tpAmb();
        $nSeq = 1;
        $id = 'ID'.self::TP_CIENCIA.$chave.str_pad((string) $nSeq, 2, '0', STR_PAD_LEFT);
        $dh = now()->timezone('America/Sao_Paulo')->format('Y-m-d\TH:i:sP');

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<evento xmlns="http://www.portalfiscal.inf.br/nfe" versao="1.00">'
            .'<infEvento Id="'.$id.'">'
            .'<cOrgao>91</cOrgao>'
            .'<tpAmb>'.$tpAmb.'</tpAmb>'
            .'<CNPJ>'.$cnpj.'</CNPJ>'
            .'<chNFe>'.$chave.'</chNFe>'
            .'<dhEvento>'.$dh.'</dhEvento>'
            .'<tpEvento>'.self::TP_CIENCIA.'</tpEvento>'
            .'<nSeqEvento>'.$nSeq.'</nSeqEvento>'
            .'<verEvento>1.00</verEvento>'
            .'<detEvento versao="1.00">'
            .'<descEvento>'.self::DESC_CIENCIA.'</descEvento>'
            .'</detEvento>'
            .'</infEvento>'
            .'</evento>';
    }
}

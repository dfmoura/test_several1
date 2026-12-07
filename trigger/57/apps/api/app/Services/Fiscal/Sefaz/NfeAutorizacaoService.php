<?php

namespace App\Services\Fiscal\Sefaz;

use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Services\A1\CertificadoA1Service;
use RuntimeException;

/**
 * Orquestra emissão NF-e: numeração → XML → assinatura → SEFAZ (padrão 43, lite).
 */
final class NfeAutorizacaoService
{
    public function __construct(
        private readonly NfeSefazClient $client,
        private readonly NfeXmlBuilderLite $builder,
        private readonly NfeXmlSigner $signer,
        private readonly NfeNumeracaoService $numeracao,
        private readonly CertificadoA1Service $a1,
    ) {}

    public function tpAmb(): int
    {
        $stage = strtolower(trim((string) config('literp.stage', 'local')));

        return in_array($stage, ['production', 'prod', 'producao'], true) ? 1 : 2;
    }

    public function sefazDisponivel(): bool
    {
        $driver = strtolower((string) config('literp.nfe.driver', 'sefaz'));
        if ($driver === 'fake') {
            return true;
        }
        $stage = strtolower(trim((string) config('literp.stage', 'local')));

        return in_array($stage, config('literp.nfe.stages_permitidos', ['homolog', 'production']), true);
    }

    /**
     * @return array{resultado: NfeSefazResultado, chave: string, serie: int, numero: int, xml?: string|null}
     */
    public function emitir(Empresa $empresa, Faturamento $fat, DocumentoFiscalSaida $doc, Parceiro $dest): array
    {
        if (! $this->sefazDisponivel()) {
            throw new RuntimeException('Emissão SEFAZ indisponível neste ambiente (use ERP_STAGE=homolog + NFE_DRIVER=sefaz|fake).');
        }

        $driver = strtolower((string) config('literp.nfe.driver', 'sefaz'));
        if ($driver !== 'fake' && ! $this->a1->aptoOperacional($empresa)) {
            throw new RuntimeException('Certificado A1 não está apto para emissão NF-e (CNPJ idêntico + vigente).');
        }

        // Reuso de nNF/chave se já houve tentativa PROCESSANDO/ERRO (P0-07) — evita buraco de numeração.
        $chaveExistente = preg_replace('/\D/', '', (string) ($doc->chave_acesso ?: '')) ?: '';
        $podeReusar = strlen($chaveExistente) === 44
            && (int) ($doc->serie ?? 0) > 0
            && (int) ($doc->numero ?? 0) > 0
            && in_array((string) $doc->status, ['PROCESSANDO', 'ERRO'], true);

        if ($podeReusar) {
            $num = [
                'serie' => (int) $doc->serie,
                'numero' => (int) $doc->numero,
            ];
            $built = $this->builder->montar($empresa, $dest, $fat, $num, $this->tpAmb());
            // Se o builder gerar outra chave (dados mudaram), reserva nova.
            if (($built['chave'] ?? '') !== $chaveExistente) {
                $num = $this->numeracao->reservar($empresa);
                $built = $this->builder->montar($empresa, $dest, $fat, $num, $this->tpAmb());
            }
        } else {
            $num = $this->numeracao->reservar($empresa);
            $built = $this->builder->montar($empresa, $dest, $fat, $num, $this->tpAmb());
        }

        $doc->serie = $num['serie'];
        $doc->numero = $num['numero'];
        $doc->chave_acesso = $built['chave'];
        $doc->ambiente = $this->tpAmb() === 1 ? 'production' : 'homolog';
        $doc->status = 'PROCESSANDO';
        $doc->payload_preview = array_merge(is_array($doc->payload_preview) ? $doc->payload_preview : [], [
            'canal' => 'sefaz',
            'driver' => $driver,
            'chave' => $built['chave'],
            'serie' => $num['serie'],
            'numero' => $num['numero'],
            'reuso_numeracao' => $podeReusar && ($built['chave'] ?? '') === $chaveExistente,
            'enviado_em' => now()->toIso8601String(),
        ]);
        $doc->save();

        $material = null;
        try {
            if ($driver === 'fake') {
                $cert = ['path' => '', 'senha' => ''];
                $assinado = $built['xml'];
            } else {
                $material = $this->a1->materializar();
                $cert = ['path' => $material['path'], 'senha' => $material['senha']];
                $assinado = $this->signer->assinarNfe($built['xml'], $cert);
            }

            $doc->payload_preview = array_merge(is_array($doc->payload_preview) ? $doc->payload_preview : [], [
                'xml_assinado_bytes' => strlen($assinado),
            ]);
            $doc->save();

            $resultado = $this->client->autorizar(
                strtoupper((string) $empresa->uf),
                $this->tpAmb(),
                $assinado,
                $cert,
            );

            return [
                'resultado' => $resultado,
                'chave' => $built['chave'],
                'serie' => $num['serie'],
                'numero' => $num['numero'],
                'xml' => $resultado->xmlNfe,
            ];
        } finally {
            $this->a1->liberar($material);
        }
    }

    /**
     * Consulta situação oficial pela chave (NFeConsultaProtocolo4).
     * Fonte da verdade — o portal web público pode atrasar/ficar inconsistente em homolog.
     */
    public function consultarChave(Empresa $empresa, string $chave): NfeSefazResultado
    {
        $chave = preg_replace('/\D/', '', $chave) ?: '';
        if (strlen($chave) !== 44) {
            throw new RuntimeException('Chave de acesso inválida.');
        }
        if (! $this->sefazDisponivel()) {
            throw new RuntimeException('Consulta SEFAZ indisponível neste ambiente.');
        }

        $driver = strtolower((string) config('literp.nfe.driver', 'sefaz'));
        $material = null;
        try {
            if ($driver === 'fake') {
                $cert = ['path' => '', 'senha' => ''];
            } else {
                if (! $this->a1->aptoOperacional($empresa)) {
                    throw new RuntimeException('Certificado A1 não está apto para consulta SEFAZ.');
                }
                $material = $this->a1->materializar();
                $cert = ['path' => $material['path'], 'senha' => $material['senha']];
            }

            return $this->client->consultarChave(
                strtoupper((string) $empresa->uf),
                $this->tpAmb(),
                $chave,
                $cert,
            );
        } finally {
            $this->a1->liberar($material);
        }
    }
}

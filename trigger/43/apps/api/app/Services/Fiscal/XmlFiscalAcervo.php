<?php

namespace App\Services\Fiscal;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Acervo privado do XML oficial de saída (ADR_NFE_MISTA_E_ACERVO_XML).
 * Entrada permanece em nfe-entradas/{empresa_id}/{chave}.xml.
 * Falha de disco não desfaz autorização: o JSON do DFS continua dono do download.
 */
final class XmlFiscalAcervo
{
    public const DISK = 'local';

    public function pathNfeSaida(int $empresaId, string $chave): string
    {
        return sprintf('nfe-saidas/%d/%s.xml', $empresaId, $chave);
    }

    public function pathEventoSaida(int $empresaId, string $chave, string $tpEvento, int $nSeq): string
    {
        return sprintf(
            'nfe-saidas/%d/%s/eventos/%s-%d.xml',
            $empresaId,
            $chave,
            $tpEvento,
            $nSeq,
        );
    }

    public function guardarNfeSaida(int $empresaId, string $chave, string $xml): void
    {
        $chave = preg_replace('/\D/', '', $chave) ?: '';
        $xml = trim($xml);
        if ($empresaId < 1 || strlen($chave) !== 44 || $xml === '') {
            return;
        }
        $this->put($this->pathNfeSaida($empresaId, $chave), $xml);
    }

    public function lerNfeSaida(int $empresaId, string $chave): ?string
    {
        $chave = preg_replace('/\D/', '', $chave) ?: '';
        if ($empresaId < 1 || strlen($chave) !== 44) {
            return null;
        }
        $path = $this->pathNfeSaida($empresaId, $chave);
        try {
            if (! Storage::disk(self::DISK)->exists($path)) {
                return null;
            }
            $xml = trim((string) Storage::disk(self::DISK)->get($path));

            return $xml !== '' ? $xml : null;
        } catch (Throwable $e) {
            Log::warning('Acervo XML saída: leitura falhou', [
                'empresa_id' => $empresaId,
                'chave' => $chave,
                'erro' => $e->getMessage(),
            ]);

            return null;
        }
    }

    public function guardarEventoSaida(
        int $empresaId,
        string $chave,
        string $tpEvento,
        int $nSeq,
        string $xml,
    ): void {
        $chave = preg_replace('/\D/', '', $chave) ?: '';
        $tpEvento = preg_replace('/\D/', '', $tpEvento) ?: '';
        $xml = trim($xml);
        if ($empresaId < 1 || strlen($chave) !== 44 || $tpEvento === '' || $nSeq < 1 || $xml === '') {
            return;
        }
        $this->put($this->pathEventoSaida($empresaId, $chave, $tpEvento, $nSeq), $xml);
    }

    private function put(string $path, string $xml): void
    {
        try {
            Storage::disk(self::DISK)->put($path, $xml);
        } catch (Throwable $e) {
            Log::warning('Acervo XML saída: gravação falhou', [
                'path' => $path,
                'erro' => $e->getMessage(),
            ]);
        }
    }
}

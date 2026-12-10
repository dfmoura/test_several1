<?php

namespace App\Support;

/**
 * Trust store para TLS outbound (cURL → SEFAZ AN / ADN).
 * Estende verificação com CA do sistema ou bundle explícito — nunca desliga VERIFYPEER.
 */
final class OutboundTlsCa
{
    /**
     * @return array<int, mixed>
     */
    public static function opcoesCurl(): array
    {
        $bundle = self::resolverBundle();
        if ($bundle === null) {
            return [];
        }

        return [
            CURLOPT_CAINFO => $bundle,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
    }

    public static function resolverBundle(): ?string
    {
        $configured = self::configuredBundlePath();
        if ($configured !== '' && is_file($configured) && is_readable($configured)) {
            return $configured;
        }

        foreach ([
            getenv('CURL_CA_BUNDLE') ?: null,
            getenv('SSL_CERT_FILE') ?: null,
            '/etc/ssl/certs/ca-certificates.crt',
            '/etc/pki/tls/certs/ca-bundle.crt',
        ] as $candidate) {
            if (! is_string($candidate) || $candidate === '') {
                continue;
            }
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private static function configuredBundlePath(): string
    {
        if (function_exists('config')) {
            try {
                return trim((string) config('erp.tls.ca_bundle', ''));
            } catch (\Throwable) {
                // Fora do bootstrap Laravel (CLI cru) — cai no getenv abaixo.
            }
        }

        return trim((string) (getenv('ERP_TLS_CA_BUNDLE') ?: getenv('CURL_CA_BUNDLE') ?: ''));
    }
}

<?php

namespace App\Services\A1;

/**
 * Opções cURL mTLS para SEFAZ (PFX A1).
 */
final class A1Tls
{
    /**
     * @return array<int, mixed>
     */
    public static function opcoesCurl(string $pfxPath, string $senha): array
    {
        $opts = [
            CURLOPT_SSLCERT => $pfxPath,
            CURLOPT_SSLCERTPASSWD => $senha,
            CURLOPT_SSLCERTTYPE => 'P12',
        ];

        $ca = self::caBundlePath();
        if ($ca !== null) {
            $opts[CURLOPT_CAINFO] = $ca;
        }

        return $opts;
    }

    /**
     * Sistema + intermediários extras (ex.: Let's Encrypt YR2 usado pelo portal NF-e).
     */
    public static function caBundlePath(): ?string
    {
        $system = '/etc/ssl/certs/ca-certificates.crt';
        if (! is_file($system)) {
            $system = '/etc/ssl/cert.pem';
        }
        if (! is_file($system)) {
            return null;
        }

        $extraDir = base_path('resources/certs');
        $extras = [];
        if (is_dir($extraDir)) {
            foreach (glob($extraDir.'/*.pem') ?: [] as $pem) {
                if (is_file($pem)) {
                    $extras[] = $pem;
                }
            }
        }
        if ($extras === []) {
            return $system;
        }

        $cache = storage_path('app/sefaz-ca-bundle.pem');
        $stamp = (string) filemtime($system);
        foreach ($extras as $pem) {
            $stamp .= '|'.filemtime($pem);
        }
        $meta = $cache.'.stamp';
        if (is_file($cache) && is_file($meta) && trim((string) file_get_contents($meta)) === $stamp) {
            return $cache;
        }

        $buf = (string) file_get_contents($system);
        foreach ($extras as $pem) {
            $buf .= "\n".(string) file_get_contents($pem)."\n";
        }
        if (@file_put_contents($cache, $buf) === false) {
            return $system;
        }
        @file_put_contents($meta, $stamp);

        return $cache;
    }
}

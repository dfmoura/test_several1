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
        return [
            CURLOPT_SSLCERT => $pfxPath,
            CURLOPT_SSLCERTPASSWD => $senha,
            CURLOPT_SSLCERTTYPE => 'P12',
        ];
    }
}

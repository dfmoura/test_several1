<?php

namespace App\Services\Auth;

/**
 * TOTP RFC 6238 (HMAC-SHA1, 30s, 6 dígitos) — compatível com Google Authenticator.
 * Sem dependência externa (ADR-019).
 */
final class TotpService
{
    private const BASE32 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $bytes = 20): string
    {
        return $this->base32Encode(random_bytes($bytes));
    }

    /**
     * Key URI compatível com Google Authenticator.
     * Colon do label NÃO pode ir como %3A — o app rejeita o QR.
     *
     * @see https://github.com/google/google-authenticator/wiki/Key-Uri-Format
     */
    public function otpauthUri(string $secretBase32, string $account, string $issuer = 'LITERP'): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);
        // URI mínima (SHA1 / 6 / 30 são o padrão do Authenticator)
        $query = 'secret='.rawurlencode($secretBase32)
            .'&issuer='.rawurlencode($issuer);

        return "otpauth://totp/{$label}?{$query}";
    }

    public function code(string $secretBase32, ?int $timestamp = null): string
    {
        $timestamp ??= time();
        $counter = intdiv($timestamp, 30);
        $secret = $this->base32Decode($secretBase32);
        $binCounter = pack('N*', 0, $counter);
        $hash = hash_hmac('sha1', $binCounter, $secret, true);
        $offset = ord($hash[19]) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        ) % 1_000_000;

        return str_pad((string) $truncated, 6, '0', STR_PAD_LEFT);
    }

    public function verify(string $secretBase32, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (! preg_match('/^\d{6}$/', $code)) {
            return false;
        }

        $now = time();
        for ($i = -$window; $i <= $window; $i++) {
            $candidate = $this->code($secretBase32, $now + ($i * 30));
            if (hash_equals($candidate, $code)) {
                return true;
            }
        }

        return false;
    }

    public function base32Encode(string $data): string
    {
        $binary = '';
        foreach (str_split($data) as $char) {
            $binary .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($binary, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $out .= self::BASE32[bindec($chunk)];
        }

        return $out;
    }

    public function base32Decode(string $b32): string
    {
        $b32 = strtoupper(preg_replace('/[^A-Z2-7]/', '', $b32) ?? '');
        $binary = '';
        foreach (str_split($b32) as $char) {
            $idx = strpos(self::BASE32, $char);
            if ($idx === false) {
                continue;
            }
            $binary .= str_pad(decbin($idx), 5, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($binary, 8) as $chunk) {
            if (strlen($chunk) === 8) {
                $out .= chr(bindec($chunk));
            }
        }

        return $out;
    }
}

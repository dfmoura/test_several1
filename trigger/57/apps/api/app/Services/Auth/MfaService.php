<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

final class MfaService
{
    public function __construct(private readonly TotpService $totp) {}

    public function isEnabled(User $user): bool
    {
        return $user->mfa_enabled_at !== null && filled($user->mfa_secret_cipher);
    }

    /**
     * Inicia enrollment: grava segredo cifrado sem ativar MFA.
     *
     * @return array{secret: string, otpauth_uri: string}
     */
    public function beginSetup(User $user): array
    {
        $secret = $this->totp->generateSecret();
        $user->forceFill([
            'mfa_secret_cipher' => Crypt::encryptString($secret),
            'mfa_enabled_at' => null,
            'mfa_recovery_hashes' => null,
        ])->save();

        return [
            'secret' => $secret,
            'otpauth_uri' => $this->totp->otpauthUri($secret, (string) $user->email),
        ];
    }

    /**
     * Confirma 1º código e ativa MFA. Devolve recovery codes em claro (só nesta resposta).
     *
     * @return list<string>
     */
    public function confirmSetup(User $user, string $code): array
    {
        $secret = $this->plainSecret($user);
        if ($secret === null || ! $this->totp->verify($secret, $code)) {
            throw ValidationException::withMessages([
                'code' => 'Código inválido. Confira o app Authenticator e tente de novo.',
            ]);
        }

        $plainCodes = $this->generateRecoveryCodes();
        $hashes = array_map(
            fn (string $c) => Hash::make($this->normalizeRecovery($c)),
            $plainCodes,
        );

        $user->forceFill([
            'mfa_enabled_at' => now(),
            'mfa_recovery_hashes' => $hashes,
        ])->save();

        return $plainCodes;
    }

    public function verifyLoginCode(User $user, string $code): bool
    {
        $secret = $this->plainSecret($user);
        if ($secret === null || ! $this->isEnabled($user)) {
            return false;
        }

        return $this->totp->verify($secret, $code);
    }

    /**
     * Consome um recovery code (one-shot).
     */
    public function consumeRecoveryCode(User $user, string $recoveryCode): bool
    {
        if (! $this->isEnabled($user)) {
            return false;
        }

        $normalized = $this->normalizeRecovery($recoveryCode);
        $hashes = $user->mfa_recovery_hashes ?? [];
        if ($normalized === '' || ! is_array($hashes) || $hashes === []) {
            return false;
        }

        foreach ($hashes as $i => $hash) {
            if (! is_string($hash)) {
                continue;
            }
            if (Hash::check($normalized, $hash)) {
                unset($hashes[$i]);
                $user->forceFill([
                    'mfa_recovery_hashes' => array_values($hashes),
                ])->save();

                return true;
            }
        }

        return false;
    }

    public function disable(User $user, string $password, string $code): void
    {
        if (! Hash::check($password, (string) $user->password)) {
            throw ValidationException::withMessages([
                'password' => 'Senha incorreta.',
            ]);
        }

        if (! $this->verifyLoginCode($user, $code)) {
            throw ValidationException::withMessages([
                'code' => 'Código do Authenticator inválido.',
            ]);
        }

        $user->forceFill([
            'mfa_secret_cipher' => null,
            'mfa_enabled_at' => null,
            'mfa_recovery_hashes' => null,
        ])->save();
    }

    public function plainSecret(User $user): ?string
    {
        if (! filled($user->mfa_secret_cipher)) {
            return null;
        }

        try {
            return Crypt::decryptString((string) $user->mfa_secret_cipher);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function generateRecoveryCodes(int $count = 8): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = strtoupper(bin2hex(random_bytes(4)));
            $codes[] = substr($raw, 0, 4).'-'.substr($raw, 4, 4);
        }

        return $codes;
    }

    private function normalizeRecovery(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }
}

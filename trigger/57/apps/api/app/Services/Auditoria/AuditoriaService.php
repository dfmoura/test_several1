<?php

namespace App\Services\Auditoria;

use App\Models\AuditoriaEvento;
use App\Models\User;
use Illuminate\Http\Request;

final class AuditoriaService
{
    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     * @param  array<string, mixed>|null  $meta
     */
    public function registrar(
        string $acao,
        ?User $actor = null,
        ?string $alvoTipo = null,
        ?int $alvoId = null,
        ?array $before = null,
        ?array $after = null,
        ?array $meta = null,
        ?Request $request = null,
    ): AuditoriaEvento {
        $request ??= request();

        return AuditoriaEvento::query()->create([
            'acao' => $acao,
            'actor_id' => $actor?->id,
            'actor_email' => $actor?->email,
            'ip' => $request?->ip(),
            'user_agent' => substr((string) $request?->userAgent(), 0, 255) ?: null,
            'alvo_tipo' => $alvoTipo,
            'alvo_id' => $alvoId,
            'before' => $this->safe($before),
            'after' => $this->safe($after),
            'meta' => $this->safe($meta),
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $data
     * @return array<string, mixed>|null
     */
    private function safe(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        $blocked = [
            'password', 'senha', 'senha_pfx', 'pfx', 'arquivo', 'remember_token', 'token',
            'mfa_secret', 'mfa_secret_cipher', 'secret', 'otpauth_uri', 'recovery_codes',
            'recovery_code', 'totp', 'code',
            'token_sandbox', 'token_production', 'client_id', 'client_secret',
            'cert_pem', 'key_pem', 'payload_cipher', 'cert_file', 'key_file',
        ];
        foreach ($blocked as $key) {
            unset($data[$key]);
        }

        return $data;
    }
}

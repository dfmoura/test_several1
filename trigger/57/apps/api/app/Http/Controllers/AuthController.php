<?php

namespace App\Http\Controllers;

use App\Exceptions\SessaoAcessoException;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Auth\MfaService;
use App\Services\Auth\SessaoAcessoService;
use App\Services\Licenca\LicencaAcessoService;
use App\Services\Licenca\LicencaCobrancaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    private const MFA_PENDING_KEY = 'mfa.pending_user_id';

    private const MFA_PENDING_UNTIL = 'mfa.pending_until';

    private const MFA_PENDING_SUBSTITUIR = 'mfa.pending_substituir';

    private const MFA_PENDING_MODE = 'mfa.pending_mode';

    private const MFA_MODE_CHALLENGE = 'challenge';

    private const MFA_MODE_ENROLL = 'enroll';

    /** Challenge TOTP — janela curta. */
    private const MFA_PENDING_TTL_SECONDS = 300;

    /** Enrollment (QR + confirmação) — tempo para escanear o app. */
    private const MFA_ENROLL_TTL_SECONDS = 900;

    public function __construct(
        private readonly AuditoriaService $auditoria,
        private readonly MfaService $mfa,
        private readonly SessaoAcessoService $sessaoAcesso,
        private readonly LicencaAcessoService $licencaAcesso,
        private readonly LicencaCobrancaService $licencaCobranca,
    ) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'encerrar_sessao_anterior' => ['sometimes', 'boolean'],
        ]);

        $substituir = (bool) ($credentials['encerrar_sessao_anterior'] ?? false);

        $user = User::query()->where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], (string) $user->password)) {
            $this->auditoria->registrar(
                'auth.login_falho',
                null,
                meta: ['email' => $credentials['email']],
                request: $request,
            );

            throw ValidationException::withMessages([
                'email' => 'Credenciais inválidas.',
            ]);
        }

        if ($this->mfa->isEnabled($user)) {
            $this->putMfaPending($request, $user, self::MFA_MODE_CHALLENGE, $substituir);

            $this->auditoria->registrar(
                'auth.mfa_desafio',
                $user,
                meta: ['role' => $user->role?->codigo],
                request: $request,
            );

            return response()->json([
                'mfa_required' => true,
                'mfa_enrollment_required' => false,
                'message' => 'Informe o código do Authenticator.',
            ]);
        }

        if ($this->mfaRequired()) {
            $this->putMfaPending($request, $user, self::MFA_MODE_ENROLL, $substituir);

            $this->auditoria->registrar(
                'auth.mfa_enrollment_obrigatorio',
                $user,
                meta: ['role' => $user->role?->codigo],
                request: $request,
            );

            return response()->json([
                'mfa_required' => false,
                'mfa_enrollment_required' => true,
                'message' => 'Ative o Google Authenticator para entrar no sistema.',
            ]);
        }

        return $this->completeLogin($request, $user, $substituir);
    }

    public function mfaChallenge(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['nullable', 'string'],
            'recovery_code' => ['nullable', 'string'],
            'encerrar_sessao_anterior' => ['sometimes', 'boolean'],
        ]);

        if (empty($data['code']) && empty($data['recovery_code'])) {
            throw ValidationException::withMessages([
                'code' => 'Informe o código do Authenticator ou um código de recuperação.',
            ]);
        }

        $user = $this->pendingMfaUser($request, self::MFA_MODE_CHALLENGE);
        if (! $user) {
            throw ValidationException::withMessages([
                'code' => 'Sessão MFA expirada. Faça login novamente.',
            ]);
        }

        $ok = false;
        $via = 'totp';

        if (! empty($data['code'])) {
            $ok = $this->mfa->verifyLoginCode($user, (string) $data['code']);
        }

        if (! $ok && ! empty($data['recovery_code'])) {
            $ok = $this->mfa->consumeRecoveryCode($user, (string) $data['recovery_code']);
            $via = 'recovery';
        }

        if (! $ok) {
            $this->auditoria->registrar(
                'auth.mfa_falho',
                $user,
                meta: ['via' => $via],
                request: $request,
            );

            throw ValidationException::withMessages([
                'code' => 'Código inválido.',
            ]);
        }

        $substituir = array_key_exists('encerrar_sessao_anterior', $data)
            ? (bool) $data['encerrar_sessao_anterior']
            : (bool) $request->session()->get(self::MFA_PENDING_SUBSTITUIR, false);

        $this->auditoria->registrar(
            'auth.mfa_ok',
            $user,
            meta: ['via' => $via, 'role' => $user->role?->codigo],
            request: $request,
        );

        // Só limpa o pending após claim ok — 409 SESSAO_OCUPADA mantém o desafio MFA.
        $response = $this->completeLogin($request, $user, $substituir);
        $this->clearMfaPending($request);

        return $response;
    }

    /**
     * Inicia enrollment sob pending (AUTH_MFA_REQUIRED) — sem Sanctum pleno.
     */
    public function mfaEnrollSetup(Request $request): JsonResponse
    {
        $user = $this->pendingMfaUser($request, self::MFA_MODE_ENROLL);
        if (! $user) {
            throw ValidationException::withMessages([
                'mfa' => 'Sessão de ativação expirada. Faça login novamente.',
            ]);
        }

        if ($this->mfa->isEnabled($user)) {
            throw ValidationException::withMessages([
                'mfa' => 'Authenticator já está ativo. Faça login e informe o código.',
            ]);
        }

        $setup = $this->mfa->beginSetup($user);

        $this->auditoria->registrar(
            'auth.mfa_setup_inicio',
            $user,
            alvoTipo: 'user',
            alvoId: $user->id,
            meta: ['via' => 'enroll'],
            request: $request,
        );

        return response()->json([
            'secret' => $setup['secret'],
            'otpauth_uri' => $setup['otpauth_uri'],
            'issuer' => 'LITERP',
            'account' => $user->email,
        ]);
    }

    /**
     * Confirma enrollment, ativa MFA e completa o login (ADR-019 fase 2).
     */
    public function mfaEnrollConfirm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string'],
            'encerrar_sessao_anterior' => ['sometimes', 'boolean'],
        ]);

        $user = $this->pendingMfaUser($request, self::MFA_MODE_ENROLL);
        if (! $user) {
            throw ValidationException::withMessages([
                'code' => 'Sessão de ativação expirada. Faça login novamente.',
            ]);
        }

        if ($this->mfa->isEnabled($user)) {
            throw ValidationException::withMessages([
                'mfa' => 'Authenticator já está ativo.',
            ]);
        }

        if (! filled($user->mfa_secret_cipher)) {
            throw ValidationException::withMessages([
                'code' => 'Inicie o setup do Authenticator antes de confirmar.',
            ]);
        }

        $recovery = $this->mfa->confirmSetup($user, $data['code']);

        $this->auditoria->registrar(
            'auth.mfa_ativado',
            $user,
            alvoTipo: 'user',
            alvoId: $user->id,
            meta: ['via' => 'enroll'],
            request: $request,
        );

        $substituir = array_key_exists('encerrar_sessao_anterior', $data)
            ? (bool) $data['encerrar_sessao_anterior']
            : (bool) $request->session()->get(self::MFA_PENDING_SUBSTITUIR, false);

        $response = $this->completeLogin($request, $user, $substituir);
        $this->clearMfaPending($request);

        $payload = $response->getData(true);
        $payload['recovery_codes'] = $recovery;
        $payload['message'] = 'Guarde os códigos de recuperação em local seguro. Eles só aparecem agora.';

        return response()->json($payload);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $this->sessaoAcesso->encerrarSeAtual($user, $request->session()->getId());
            $this->auditoria->registrar('auth.logout', $user, request: $request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['ok' => true]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user) {
            $user->load('role');
        }

        return response()->json([
            'user' => $user ? $this->userPayload($user) : null,
            'sessao' => $this->sessaoDto(),
            'licenca' => $this->licencaAcesso->snapshot($user),
        ]);
    }

    /**
     * Keepalive leve — presence do SPA (ADR-020).
     */
    public function ping(Request $request): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'sessao' => $this->sessaoDto(),
        ]);
    }

    public function mfaStatus(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'mfa_enabled' => $this->mfa->isEnabled($user),
            'mfa_required' => $this->mfaRequired(),
            'recovery_remaining' => is_array($user->mfa_recovery_hashes)
                ? count($user->mfa_recovery_hashes)
                : 0,
        ]);
    }

    public function mfaSetup(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($this->mfa->isEnabled($user)) {
            throw ValidationException::withMessages([
                'mfa' => 'MFA já está ativo. Desative antes de reconfigurar.',
            ]);
        }

        $setup = $this->mfa->beginSetup($user);

        $this->auditoria->registrar(
            'auth.mfa_setup_inicio',
            $user,
            alvoTipo: 'user',
            alvoId: $user->id,
            request: $request,
        );

        return response()->json([
            'secret' => $setup['secret'],
            'otpauth_uri' => $setup['otpauth_uri'],
            'issuer' => 'LITERP',
            'account' => $user->email,
        ]);
    }

    public function mfaConfirm(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validate([
            'code' => ['required', 'string'],
        ]);

        if ($this->mfa->isEnabled($user)) {
            throw ValidationException::withMessages([
                'mfa' => 'MFA já está ativo.',
            ]);
        }

        if (! filled($user->mfa_secret_cipher)) {
            throw ValidationException::withMessages([
                'code' => 'Inicie o setup do Authenticator antes de confirmar.',
            ]);
        }

        $recovery = $this->mfa->confirmSetup($user, $data['code']);

        $this->auditoria->registrar(
            'auth.mfa_ativado',
            $user,
            alvoTipo: 'user',
            alvoId: $user->id,
            request: $request,
        );

        return response()->json([
            'mfa_enabled' => true,
            'recovery_codes' => $recovery,
            'message' => 'Guarde os códigos de recuperação em local seguro. Eles só aparecem agora.',
        ]);
    }

    public function mfaDisable(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($this->mfaRequired()) {
            throw ValidationException::withMessages([
                'mfa' => 'Authenticator é obrigatório neste ambiente. Não é possível desativar.',
            ]);
        }

        $data = $request->validate([
            'password' => ['required', 'string'],
            'code' => ['required', 'string'],
        ]);

        if (! $this->mfa->isEnabled($user)) {
            return response()->json(['mfa_enabled' => false, 'ok' => true]);
        }

        $this->mfa->disable($user, $data['password'], $data['code']);

        $this->auditoria->registrar(
            'auth.mfa_desativado',
            $user,
            alvoTipo: 'user',
            alvoId: $user->id,
            request: $request,
        );

        return response()->json(['mfa_enabled' => false, 'ok' => true]);
    }

    private function completeLogin(Request $request, User $user, bool $substituir): JsonResponse
    {
        $sessaoAnteriorId = $request->session()->getId();

        // Falha cedo (409) sem abrir sessão autenticada — preserva pending MFA.
        $this->sessaoAcesso->autorizarEntrada($user, $sessaoAnteriorId, $substituir);

        // Sanctum SPA: após requests API o default pode ser RequestGuard — forçar web.
        Auth::shouldUse('web');
        Auth::login($user, remember: false);
        $request->session()->regenerate();

        try {
            $this->sessaoAcesso->emitir($user, $request->session()->getId(), [
                'substituir_ativa' => $substituir,
                'sessao_anterior_id' => $sessaoAnteriorId,
            ]);
        } catch (SessaoAcessoException $e) {
            $mfaPending = [
                self::MFA_PENDING_KEY => $request->session()->get(self::MFA_PENDING_KEY),
                self::MFA_PENDING_UNTIL => $request->session()->get(self::MFA_PENDING_UNTIL),
                self::MFA_PENDING_SUBSTITUIR => $request->session()->get(self::MFA_PENDING_SUBSTITUIR),
                self::MFA_PENDING_MODE => $request->session()->get(self::MFA_PENDING_MODE),
            ];

            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            foreach ($mfaPending as $key => $value) {
                if ($value !== null) {
                    $request->session()->put($key, $value);
                }
            }

            throw $e;
        }

        $user->load('role');

        // ADR-021: âncora + eventual 1ª fatura (só com enforce; lab intacto).
        try {
            $this->licencaCobranca->garantirCobrancaInicial($user);
        } catch (\Throwable) {
            // Não impede login se emissão falhar — gate/UI tratam fatura aberta.
        }

        $this->auditoria->registrar(
            'auth.login_ok',
            $user,
            meta: [
                'role' => $user->role?->codigo,
                'mfa' => $this->mfa->isEnabled($user),
                'substituiu_sessao' => $substituir,
            ],
            request: $request,
        );

        return response()->json([
            'mfa_required' => false,
            'mfa_enrollment_required' => false,
            'user' => $this->userPayload($user),
            'sessao' => $this->sessaoDto(),
            'licenca' => $this->licencaAcesso->snapshot($user),
        ]);
    }

    private function putMfaPending(Request $request, User $user, string $mode, bool $substituir): void
    {
        $ttl = $mode === self::MFA_MODE_ENROLL
            ? self::MFA_ENROLL_TTL_SECONDS
            : self::MFA_PENDING_TTL_SECONDS;

        $request->session()->put(self::MFA_PENDING_KEY, $user->id);
        $request->session()->put(self::MFA_PENDING_UNTIL, now()->addSeconds($ttl)->getTimestamp());
        $request->session()->put(self::MFA_PENDING_SUBSTITUIR, $substituir);
        $request->session()->put(self::MFA_PENDING_MODE, $mode);
        $request->session()->migrate(true);
    }

    private function pendingMfaUser(Request $request, string $expectedMode): ?User
    {
        $userId = $request->session()->get(self::MFA_PENDING_KEY);
        $until = (int) $request->session()->get(self::MFA_PENDING_UNTIL, 0);
        $mode = (string) $request->session()->get(self::MFA_PENDING_MODE, self::MFA_MODE_CHALLENGE);

        if (! $userId || $until < time()) {
            $this->clearMfaPending($request);

            return null;
        }

        // Não apaga pending de outro modo (challenge × enroll).
        if ($mode !== $expectedMode) {
            return null;
        }

        $user = User::query()->find($userId);
        if (! $user) {
            $this->clearMfaPending($request);

            return null;
        }

        if ($expectedMode === self::MFA_MODE_CHALLENGE && ! $this->mfa->isEnabled($user)) {
            $this->clearMfaPending($request);

            return null;
        }

        if ($expectedMode === self::MFA_MODE_ENROLL && $this->mfa->isEnabled($user)) {
            $this->clearMfaPending($request);

            return null;
        }

        return $user;
    }

    private function clearMfaPending(Request $request): void
    {
        $request->session()->forget([
            self::MFA_PENDING_KEY,
            self::MFA_PENDING_UNTIL,
            self::MFA_PENDING_SUBSTITUIR,
            self::MFA_PENDING_MODE,
        ]);
    }

    private function mfaRequired(): bool
    {
        return (bool) config('literp.auth.mfa_required', false);
    }

    /**
     * @return array{idle_minutes: int, max_usuarios_simultaneos: int}
     */
    private function sessaoDto(): array
    {
        return [
            'idle_minutes' => $this->sessaoAcesso->idleMinutes(),
            'max_usuarios_simultaneos' => $this->sessaoAcesso->maxUsuariosSimultaneos(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->codigo,
            'role_nome' => $user->role?->nome,
            'is_admin' => $user->isAdmin(),
            'permissions' => $user->permissionCodigos(),
            'mfa_enabled' => $this->mfa->isEnabled($user),
            'is_plataforma' => $user->isPlataforma(),
        ];
    }
}

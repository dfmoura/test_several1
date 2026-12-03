<?php

namespace App\Http\Controllers;

use App\Services\Auditoria\AuditoriaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function __construct(private readonly AuditoriaService $auditoria) {}

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, remember: true)) {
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

        $request->session()->regenerate();
        $user = $request->user();
        $user?->load('role');

        $this->auditoria->registrar(
            'auth.login_ok',
            $user,
            meta: ['role' => $user?->role?->codigo],
            request: $request,
        );

        return response()->json([
            'user' => $this->userPayload($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->auditoria->registrar('auth.logout', $user, request: $request);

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
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function userPayload($user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role?->codigo,
            'role_nome' => $user->role?->nome,
            'is_admin' => $user->isAdmin(),
            'permissions' => $user->permissionCodigos(),
        ];
    }
}

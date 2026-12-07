<?php

namespace App\Services\Auth;

use App\Exceptions\SessaoAcessoException;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;

/**
 * Fonte única de claim/revogação de sessão cookie (Sanctum SPA).
 *
 * Política (espelho ADR_SESSAO_ACESSO do 43, adaptada a cookie/Redis):
 * uma sessão viva por usuário; teto de usuários distintos; idle por sessao_visto_em.
 */
class SessaoAcessoService
{
    public const CODIGO_SESSAO_OCUPADA = 'SESSAO_OCUPADA';

    public const CODIGO_SESSOES_LIMITE = 'SESSOES_LIMITE';

    public const CODIGO_SESSAO_INATIVA = 'SESSAO_INATIVA';

    public const CODIGO_SESSAO_SUBSTITUIDA = 'SESSAO_SUBSTITUIDA';

    public const CODIGO_NAO_AUTENTICADO = 'NAO_AUTENTICADO';

    public function idleMinutes(): int
    {
        $minutes = (int) config('literp.auth.idle_minutes', 30);

        return max(1, $minutes);
    }

    public function maxUsuariosSimultaneos(): int
    {
        $max = (int) config('literp.auth.max_usuarios_simultaneos', 1);

        return max(1, $max);
    }

    /**
     * Pré-checagem (antes de Auth::login) — evita abrir cookie se já houver conflito.
     */
    public function autorizarEntrada(User $user, string $sessaoAtualId, bool $substituir): void
    {
        DB::transaction(function () use ($user, $sessaoAtualId, $substituir): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->lockAssentosVivos();
            $this->assertPodeAssumir($locked, $sessaoAtualId, $substituir);
        });
    }

    /**
     * Claim atômico após Auth::login + session()->regenerate().
     *
     * @param  array{substituir_ativa?: bool, sessao_anterior_id?: string|null}  $opcoes
     */
    public function emitir(User $user, string $novaSessaoId, array $opcoes = []): void
    {
        $substituir = (bool) ($opcoes['substituir_ativa'] ?? false);
        $sessaoAnterior = trim((string) ($opcoes['sessao_anterior_id'] ?? ''));

        DB::transaction(function () use ($user, $novaSessaoId, $substituir, $sessaoAnterior): void {
            /** @var User $locked */
            $locked = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $this->lockAssentosVivos();
            $this->assertPodeAssumir($locked, $sessaoAnterior, $substituir);
            $this->gravarClaim($locked, $novaSessaoId);
        });

        $user->refresh();
    }

    private function lockAssentosVivos(): void
    {
        User::query()
            ->whereNotNull('sessao_id')
            ->where('sessao_visto_em', '>=', $this->limiteIdle())
            ->lockForUpdate()
            ->get(['id']);
    }

    private function assertPodeAssumir(User $locked, string $sessaoConhecida, bool $substituir): void
    {
        if ($sessaoConhecida !== ''
            && $locked->sessao_id === $sessaoConhecida
            && $this->claimEstaVivo($locked)
        ) {
            return;
        }

        if ($this->claimEstaVivo($locked)) {
            if (! $substituir) {
                throw new SessaoAcessoException(
                    'Já existe uma sessão ativa neste usuário. Encerre o acesso no outro dispositivo ou use «Encerrar sessão anterior e entrar».',
                    self::CODIGO_SESSAO_OCUPADA,
                    409,
                    ['pode_encerrar_anterior' => true],
                );
            }

            return;
        }

        $this->assertVagaSimultanea($locked);
    }

    public function encerrarSessoes(User $user): void
    {
        $user->forceFill([
            'sessao_id' => null,
            'sessao_visto_em' => null,
        ])->save();
    }

    public function encerrarSeAtual(User $user, string $sessaoId): void
    {
        if ($user->sessao_id === $sessaoId) {
            $this->encerrarSessoes($user);
        }
    }

    public function possuiSessaoAtiva(User $user): bool
    {
        return $this->claimEstaVivo($user);
    }

    /**
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public function idsComSessaoAtiva(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', $userIds)
            ->whereNotNull('sessao_id')
            ->where('sessao_visto_em', '>=', $this->limiteIdle())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    public function contarUsuariosSimultaneos(): int
    {
        return (int) User::query()
            ->whereNotNull('sessao_id')
            ->where('sessao_visto_em', '>=', $this->limiteIdle())
            ->count();
    }

    /**
     * Valida claim da request autenticada. Atualiza presença.
     * Em falha marca código na request e retorna false (caller encerra a sessão cookie).
     */
    public function garantirSessaoViva(User $user, string $sessaoId): bool
    {
        $user->refresh();

        if ($user->sessao_id === null || $user->sessao_id !== $sessaoId) {
            $this->marcarCodigo(self::CODIGO_SESSAO_SUBSTITUIDA);

            return false;
        }

        if (! $this->claimEstaVivo($user)) {
            $this->marcarCodigo(self::CODIGO_SESSAO_INATIVA);
            $this->encerrarSessoes($user);

            return false;
        }

        $this->tocarPresenca($user);

        return true;
    }

    public function claimEstaVivo(User $user): bool
    {
        if ($user->sessao_id === null || $user->sessao_visto_em === null) {
            return false;
        }

        return $user->sessao_visto_em->gte($this->limiteIdle());
    }

    private function assertVagaSimultanea(User $user): void
    {
        $max = $this->maxUsuariosSimultaneos();
        $ocupadas = User::query()
            ->whereNotNull('sessao_id')
            ->where('sessao_visto_em', '>=', $this->limiteIdle())
            ->where('id', '!=', $user->id)
            ->count();

        if ($ocupadas >= $max) {
            throw new SessaoAcessoException(
                "O sistema já possui {$max} usuários conectados. Peça que alguém saia ou que o administrador libere uma sessão.",
                self::CODIGO_SESSOES_LIMITE,
                409,
                [
                    'pode_encerrar_anterior' => false,
                    'max' => $max,
                    'ocupadas' => $ocupadas,
                ],
            );
        }
    }

    private function gravarClaim(User $user, string $sessaoId): void
    {
        $user->forceFill([
            'sessao_id' => $sessaoId,
            'sessao_visto_em' => now(),
        ])->save();
    }

    private function tocarPresenca(User $user): void
    {
        $visto = $user->sessao_visto_em;
        // Evita write a cada request: só se passou ≥ 30s.
        if ($visto instanceof Carbon && $visto->gt(now()->subSeconds(30))) {
            return;
        }

        $user->forceFill(['sessao_visto_em' => now()])->save();
    }

    private function limiteIdle(): Carbon
    {
        return now()->subMinutes($this->idleMinutes());
    }

    private function marcarCodigo(string $codigo): void
    {
        if (app()->bound('request')) {
            request()->attributes->set('auth_sessao_codigo', $codigo);
        }
    }
}

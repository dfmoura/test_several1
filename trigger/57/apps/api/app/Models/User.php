<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role_id'])]
#[Hidden(['password', 'remember_token', 'mfa_secret_cipher', 'mfa_recovery_hashes', 'sessao_id'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'mfa_enabled_at' => 'datetime',
            'mfa_recovery_hashes' => 'array',
            'sessao_visto_em' => 'datetime',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function isAdmin(): bool
    {
        return (bool) $this->role?->is_admin;
    }

    /** Operador TRIGGER (ADR-021) — não é ADMIN do ERP. */
    public function isPlataforma(): bool
    {
        return strtoupper((string) $this->role?->codigo) === 'PLATAFORMA';
    }

    public function canPermission(string $codigo): bool
    {
        if (str_starts_with($codigo, 'plataforma.')) {
            if (! $this->isPlataforma()) {
                return false;
            }
            $this->loadMissing('role.permissions');

            return (bool) $this->role?->permissions?->contains('codigo', $codigo);
        }

        if ($this->isAdmin()) {
            return true;
        }

        $this->loadMissing('role.permissions');

        return (bool) $this->role?->permissions?->contains('codigo', $codigo);
    }

    /**
     * @return list<string>
     */
    public function permissionCodigos(): array
    {
        if ($this->isPlataforma()) {
            $this->loadMissing('role.permissions');

            return $this->role?->permissions?->pluck('codigo')->values()->all() ?? [];
        }

        if ($this->isAdmin()) {
            return array_values(array_filter(
                array_column(\App\Support\RbacCatalog::permissions(), 'codigo'),
                fn (string $c) => ! str_starts_with($c, 'plataforma.'),
            ));
        }

        $this->loadMissing('role.permissions');

        return $this->role?->permissions?->pluck('codigo')->values()->all() ?? [];
    }
}

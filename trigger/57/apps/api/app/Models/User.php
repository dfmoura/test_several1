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

    public function canPermission(string $codigo): bool
    {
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
        if ($this->isAdmin()) {
            return array_column(\App\Support\RbacCatalog::permissions(), 'codigo');
        }

        $this->loadMissing('role.permissions');

        return $this->role?->permissions?->pluck('codigo')->values()->all() ?? [];
    }
}

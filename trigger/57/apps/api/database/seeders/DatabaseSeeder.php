<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        $this->call(RbacSeeder::class);
        $this->call(FiscalCatalogSeeder::class);

        $adminRole = Role::query()->where('codigo', 'ADMIN')->firstOrFail();
        $stage = strtolower((string) env('ERP_STAGE', 'local'));

        $email = env('ADMIN_EMAIL', 'admin@literp.local');
        $password = env('ADMIN_PASSWORD', 'Admin@Literp57');

        // Preserva senha se o admin já existe (não resetar em re-seed / reboot).
        $admin = User::query()->where('email', $email)->first();
        if ($admin) {
            $admin->fill([
                'name' => $admin->name ?: 'Admin LITERP',
                'email_verified_at' => $admin->email_verified_at ?? now(),
                'role_id' => $adminRole->id,
            ]);
            $admin->save();
        } else {
            User::query()->create([
                'email' => $email,
                'name' => 'Admin LITERP',
                'password' => Hash::make($password),
                'email_verified_at' => now(),
                'role_id' => $adminRole->id,
            ]);
        }

        // Usuários lab só em local — nunca em homolog/production.
        if ($stage !== 'local') {
            return;
        }

        $leituraRole = Role::query()->where('codigo', 'LEITURA')->firstOrFail();
        $sodRole = Role::query()->where('codigo', 'SOD_TEST')->firstOrFail();

        $this->ensureLabUser('leitura@literp.local', 'Leitura LITERP', 'Leitura@Literp57', $leituraRole->id);
        $this->ensureLabUser('sod@literp.local', 'SoD Conflito Lab', 'Sod@Literp57', $sodRole->id);
    }

    private function ensureLabUser(string $email, string $name, string $password, int $roleId): void
    {
        if (User::query()->where('email', $email)->exists()) {
            return;
        }

        User::query()->create([
            'email' => $email,
            'name' => $name,
            'password' => Hash::make($password),
            'email_verified_at' => now(),
            'role_id' => $roleId,
        ]);
    }
}

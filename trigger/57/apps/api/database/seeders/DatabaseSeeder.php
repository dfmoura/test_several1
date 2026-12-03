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
        $leituraRole = Role::query()->where('codigo', 'LEITURA')->firstOrFail();
        $sodRole = Role::query()->where('codigo', 'SOD_TEST')->firstOrFail();

        $email = env('ADMIN_EMAIL', 'admin@literp.local');
        $password = env('ADMIN_PASSWORD', 'Admin@Literp57');

        User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => 'Admin LITERP',
                'password' => Hash::make($password),
                'email_verified_at' => now(),
                'role_id' => $adminRole->id,
            ],
        );

        User::query()->updateOrCreate(
            ['email' => 'leitura@literp.local'],
            [
                'name' => 'Leitura LITERP',
                'password' => Hash::make('Leitura@Literp57'),
                'email_verified_at' => now(),
                'role_id' => $leituraRole->id,
            ],
        );

        User::query()->updateOrCreate(
            ['email' => 'sod@literp.local'],
            [
                'name' => 'SoD Conflito Lab',
                'password' => Hash::make('Sod@Literp57'),
                'email_verified_at' => now(),
                'role_id' => $sodRole->id,
            ],
        );
    }
}

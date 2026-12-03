<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\RbacCatalog;
use Illuminate\Database\Seeder;

class RbacSeeder extends Seeder
{
    public function run(): void
    {
        $permIds = [];
        foreach (RbacCatalog::permissions() as $p) {
            $perm = Permission::query()->updateOrCreate(
                ['codigo' => $p['codigo']],
                ['descricao' => $p['descricao']],
            );
            $permIds[$p['codigo']] = $perm->id;
        }

        foreach (RbacCatalog::roles() as $codigo => $def) {
            $role = Role::query()->updateOrCreate(
                ['codigo' => $codigo],
                [
                    'nome' => $def['nome'],
                    'is_admin' => $def['is_admin'],
                ],
            );
            $ids = [];
            foreach ($def['perms'] as $pc) {
                if (isset($permIds[$pc])) {
                    $ids[] = $permIds[$pc];
                }
            }
            $role->permissions()->sync($ids);
        }
    }
}

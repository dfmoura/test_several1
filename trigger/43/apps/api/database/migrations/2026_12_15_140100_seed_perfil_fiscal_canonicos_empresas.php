<?php

use App\Models\Empresa;
use App\Services\Fiscal\PerfilFiscalSeedService;
use Illuminate\Database\Migrations\Migration;

/**
 * Backfill Fase 1 — operações/perfis Simples para EMPs já existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! class_exists(PerfilFiscalSeedService::class)) {
            return;
        }

        $seed = app(PerfilFiscalSeedService::class);
        Empresa::query()->orderBy('id')->each(function (Empresa $empresa) use ($seed): void {
            $seed->ensureCanonicos($empresa);
        });
    }

    public function down(): void
    {
        // Seed idempotente — não remove perfis configurados pelo contador.
    }
};

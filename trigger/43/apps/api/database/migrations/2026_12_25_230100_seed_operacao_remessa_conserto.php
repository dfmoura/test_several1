<?php

use App\Models\Empresa;
use App\Services\Fiscal\PerfilFiscalSeedService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $seed = app(PerfilFiscalSeedService::class);
        Empresa::query()->orderBy('id')->each(function (Empresa $empresa) use ($seed) {
            $seed->ensureCanonicos($empresa);
        });
    }

    public function down(): void
    {
        // Operação canônica permanece; o seed é idempotente.
    }
};

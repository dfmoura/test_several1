<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financeiro_conciliacoes', function (Blueprint $table) {
            $table->boolean('baixou_titulo')->default(false)->after('valor');
        });
    }

    public function down(): void
    {
        Schema::table('financeiro_conciliacoes', function (Blueprint $table) {
            $table->dropColumn('baixou_titulo');
        });
    }
};

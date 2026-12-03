<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dfe_sync_estados', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ult_nsu')->default(0);
            $table->unsignedBigInteger('max_nsu')->default(0);
            $table->string('sync_status', 20)->default('IDLE'); // IDLE|QUEUED|RUNNING|ERRO
            $table->string('modo', 20)->default('delta'); // hidratar|delta
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('last_enqueue_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->unsignedInteger('docs_importados')->default(0);
            $table->timestamps();
        });

        Schema::table('documentos_entrada', function (Blueprint $table) {
            $table->unsignedBigInteger('nsu')->nullable()->after('origem');
            $table->string('schema_dfe', 40)->nullable()->after('nsu');
            $table->index(['origem', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('documentos_entrada', function (Blueprint $table) {
            $table->dropIndex(['origem', 'status']);
            $table->dropColumn(['nsu', 'schema_dfe']);
        });
        Schema::dropIfExists('dfe_sync_estados');
    }
};

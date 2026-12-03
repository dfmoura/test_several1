<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parceiros', function (Blueprint $table) {
            $table->unsignedTinyInteger('ind_ie_dest')->nullable()->after('ie');
            // 1=Contribuinte ICMS | 2=Isento | 9=Não contribuinte
        });
    }

    public function down(): void
    {
        Schema::table('parceiros', function (Blueprint $table) {
            $table->dropColumn('ind_ie_dest');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Interruptor del mapa integrado por conductor (spec tenant/041, §11.3, D-09): nulo = igual que su
 * flotilla, 0 = no, 1 = sí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conductores', function (Blueprint $table) {
            $table->boolean('navegacion_integrada')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conductores', function (Blueprint $table) {
            $table->dropColumn('navegacion_integrada');
        });
    }
};

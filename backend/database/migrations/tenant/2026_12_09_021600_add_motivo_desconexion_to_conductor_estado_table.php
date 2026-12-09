<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Por qué quedó fuera de línea el conductor (spec tenant/019, RN-10; spec tenant/041, D-48):
 * `MANUAL`, `INACTIVIDAD` o `CIERRE_SESION`. Nulo mientras está en línea y en las filas de antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conductor_estado', function (Blueprint $table) {
            $table->string('motivo_desconexion', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conductor_estado', function (Blueprint $table) {
            $table->dropColumn('motivo_desconexion');
        });
    }
};

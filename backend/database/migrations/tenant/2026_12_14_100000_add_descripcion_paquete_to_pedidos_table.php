<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué se envía (spec tenant/006 y tenant/031, RN-64). Obligatorio al crear un pedido nuevo; nulo
 * solo en los pedidos de antes del 2026-12-14.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('descripcion_paquete', 150)->nullable()->after('telefono_solicitante');
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropColumn('descripcion_paquete');
        });
    }
};

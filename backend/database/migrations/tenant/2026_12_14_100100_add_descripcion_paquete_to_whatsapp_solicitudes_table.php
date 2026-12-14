<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué se envía, anotado en la hoja del bot antes de crear el pedido (spec tenant/031, RN-64).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->string('descripcion_paquete', 150)->nullable()->after('destinatario_telefono');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropColumn('descripcion_paquete');
        });
    }
};

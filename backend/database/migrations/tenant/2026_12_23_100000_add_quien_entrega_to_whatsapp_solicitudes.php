<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/031, versión 1.11 (D34): al enviar, si el paquete lo entrega el propio cliente u otra
 * persona (RN-153), y si ya se dijo la frase de paso a los datos del cliente (RN-154).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->string('quien_entrega', 10)->nullable();
            $table->boolean('paso_al_cliente_dicho')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropColumn(['quien_entrega', 'paso_al_cliente_dicho']);
        });
    }
};

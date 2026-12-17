<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Teléfonos que escribieron BAJA y ya no reciben el aviso a quien recibe (spec tenant/031, RN-85).
 * Va aparte de `clientes.avisos_whatsapp` porque quien recibe casi nunca es un cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_bajas_receptor', function (Blueprint $table) {
            $table->id('id_baja');
            $table->string('telefono', 10)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_bajas_receptor');
    }
};

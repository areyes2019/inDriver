<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/031, versión 1.9 (D32): si el cliente envía o recibe (RN-104), quién entrega en
 * "Recibir" (RN-105), las indicaciones de cada punto (RN-123), si ya se preguntaron las de la
 * recogida (RN-124) y las opciones que el bot ofreció y esperan respuesta (RN-120, RN-130).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->string('sentido', 10)->nullable();
            $table->string('contacto_recogida_nombre')->nullable();
            $table->string('contacto_recogida_telefono', 20)->nullable();
            $table->string('recogida_referencias', 500)->nullable();
            $table->string('entrega_referencias', 500)->nullable();
            $table->boolean('indicaciones_preguntadas')->default(false);
            $table->json('opciones')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropColumn([
                'sentido', 'contacto_recogida_nombre', 'contacto_recogida_telefono', 'recogida_referencias',
                'entrega_referencias', 'indicaciones_preguntadas', 'opciones',
            ]);
        });
    }
};

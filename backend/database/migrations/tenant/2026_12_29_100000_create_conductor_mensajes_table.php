<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/047 v1.10 (D-59, RN-MD-24): la libreta de cada repartidor, la conversación general con
 * despacho que no va ligada a un envío. No se edita ni se borra.
 *
 * - `visto_repartidor_en`: cuándo vio el repartidor un mensaje de despacho (✓✓, RN-MD-26).
 * - `leido_panel_en`: cuándo alguien del Panel abrió la tarjeta con esa respuesta del repartidor (📝,
 *   RN-MD-25).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conductor_mensajes', function (Blueprint $table) {
            $table->id('id_mensaje');
            $table->foreignId('id_conductor')->constrained('conductores', 'id_conductor')->cascadeOnDelete();
            $table->string('texto', 500);
            $table->string('origen', 15);
            $table->unsignedBigInteger('id_usuario')->nullable();
            $table->timestamp('visto_repartidor_en')->nullable();
            $table->timestamp('leido_panel_en')->nullable();
            $table->timestamps();

            $table->index(['id_conductor', 'id_mensaje']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conductor_mensajes');
    }
};

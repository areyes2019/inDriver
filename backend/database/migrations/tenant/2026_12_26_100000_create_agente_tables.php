<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agente de logística (spec tenant/050, §9.4 y §5.6): la traza de cada mensaje que atiende
 * (`agente_ejecuciones`, T-10) y los objetivos del cliente que persisten entre mensajes
 * (`agente_objetivos`, E3-01). Ninguna modifica tablas existentes; las dos se borran a los 90 días.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agente_objetivos', function (Blueprint $table) {
            $table->id('id_objetivo');
            $table->foreignId('id_conversacion')
                ->constrained('whatsapp_conversaciones', 'id_conversacion')
                ->cascadeOnDelete();
            $table->unsignedBigInteger('id_cliente')->nullable();
            // E3-01: el objetivo de pedir un envío apunta a la hoja; no copia sus datos.
            $table->unsignedBigInteger('id_solicitud')->nullable();
            $table->string('tipo', 30);
            $table->string('descripcion', 255);
            $table->string('prioridad', 10)->default('normal');
            $table->string('estado', 30);
            $table->string('folio', 20)->nullable();
            $table->json('datos_confirmados')->nullable();
            $table->json('faltantes')->nullable();
            $table->json('restricciones')->nullable();
            $table->json('acciones_pendientes')->nullable();
            $table->json('autorizaciones')->nullable();
            $table->string('resultado', 500)->nullable();
            // Los puntos que ubicó el servidor (id_punto con su dirección y coordenadas), para el siguiente mensaje.
            $table->json('puntos')->nullable();
            $table->timestamps();

            $table->index(['id_conversacion', 'estado']);
        });

        Schema::create('agente_ejecuciones', function (Blueprint $table) {
            $table->id('id_ejecucion');
            $table->unsignedBigInteger('id_conversacion')->nullable();
            $table->unsignedBigInteger('id_mensaje')->nullable();
            $table->string('origen', 12)->default('whatsapp');
            $table->string('modelo', 40)->nullable();
            $table->string('resultado', 30);
            $table->string('detalle', 255)->nullable();
            // Herramientas usadas con su entrada resumida, estado, código de error y milisegundos; y los
            // objetivos tocados. Nunca el razonamiento interno del modelo.
            $table->json('pasos')->nullable();
            $table->unsignedInteger('tokens_entrada')->default(0);
            $table->unsignedInteger('tokens_cache')->default(0);
            $table->unsignedInteger('tokens_salida')->default(0);
            $table->decimal('costo_usd', 10, 6)->default(0);
            $table->unsignedInteger('ms')->default(0);
            $table->timestamp('created_at')->nullable();

            $table->index('created_at');
            $table->index('id_conversacion');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agente_ejecuciones');
        Schema::dropIfExists('agente_objetivos');
    }
};

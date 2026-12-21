<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agente de ventas por WhatsApp (spec tenant/049, §16): el modo de la hoja (envío real, envío de
 * prueba o cotización), la ficha comercial de cada conversación y la bitácora de eventos del embudo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->string('modo', 12)->default('REAL');
            $table->string('nombre_contacto', 120)->nullable();
            // RN-19: la recogida que se ofreció salió de la ficha y no de una dirección guardada del cliente.
            $table->boolean('ficha_ofrecida')->default(false);
        });

        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->string('estado_comercial', 20)->nullable();
            // RN-36 y RN-37: el registro corto espera el nombre o una corrección.
            $table->string('paso_comercial', 20)->nullable();
            $table->string('nombre_contacto', 120)->nullable();
            $table->string('nombre_negocio', 120)->nullable();
            $table->string('tipo_cliente', 12)->nullable();
            $table->string('recogida_direccion', 255)->nullable();
            $table->decimal('recogida_lat', 10, 7)->nullable();
            $table->decimal('recogida_lng', 10, 7)->nullable();
            $table->unsignedSmallInteger('pruebas_completadas')->default(0);
            $table->unsignedSmallInteger('cotizaciones')->default(0);
            $table->boolean('acepta_comerciales')->default(false);
        });

        Schema::create('whatsapp_eventos_comerciales', function (Blueprint $table) {
            $table->id('id_evento');
            $table->foreignId('id_conversacion')
                ->constrained('whatsapp_conversaciones', 'id_conversacion')
                ->cascadeOnDelete();
            $table->string('evento', 30);
            $table->string('paso', 40)->nullable();
            $table->string('sentido', 10)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['evento', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_eventos_comerciales');

        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->dropColumn([
                'estado_comercial', 'paso_comercial', 'nombre_contacto', 'nombre_negocio', 'tipo_cliente',
                'recogida_direccion', 'recogida_lat', 'recogida_lng', 'pruebas_completadas', 'cotizaciones',
                'acepta_comerciales',
            ]);
        });

        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropColumn(['modo', 'nombre_contacto', 'ficha_ofrecida']);
        });
    }
};

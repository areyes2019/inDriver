<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las solicitudes de cambio de ruta (spec tenant/046, §8.1). Nunca se borran (RN-62).
 * `id_pedido_pendiente` vale el id del envío solo mientras la solicitud está pendiente: su índice
 * único es la garantía de "una sola pendiente por envío" (RN-05), también con dos peticiones a la vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedido_modificaciones', function (Blueprint $table) {
            $table->id('id_modificacion');
            $table->uuid('uuid')->unique();
            $table->foreignId('id_pedido')->constrained('pedidos', 'id_pedido');
            $table->unsignedBigInteger('id_pedido_pendiente')->nullable()->unique();
            $table->unsignedBigInteger('id_conductor')->nullable();
            $table->unsignedBigInteger('id_usuario');
            $table->string('estado', 12);
            $table->string('paso', 10)->nullable();
            $table->string('motivo', 200);
            $table->string('motivo_cierre', 20)->nullable();
            $table->string('rechazada_por', 10)->nullable();
            $table->boolean('cambia_recogida')->default(false);
            $table->boolean('cambia_entrega')->default(false);
            $table->json('recogida_anterior')->nullable();
            $table->json('recogida_nueva')->nullable();
            $table->json('entrega_anterior')->nullable();
            $table->json('entrega_nueva')->nullable();
            $table->json('posicion_conductor')->nullable();
            $table->json('trazo_propuesto')->nullable();
            $table->decimal('distancia_vigente_km', 8, 2);
            $table->decimal('km_consolidados_nuevos', 8, 2)->default(0);
            $table->decimal('distancia_pendiente_km', 8, 2);
            $table->decimal('distancia_nueva_km', 8, 2);
            $table->decimal('importe_anterior', 10, 2);
            $table->decimal('adicional', 10, 2);
            $table->decimal('importe_nuevo', 10, 2);
            $table->json('tarifas');
            $table->unsignedInteger('minutos_estimados')->nullable();
            $table->string('modalidad_pago', 40);
            $table->string('flujo', 10);
            $table->string('cubre_adicional', 10)->nullable();
            $table->unsignedInteger('version_ruta');
            $table->string('telefono_cliente', 20);
            $table->string('telefono_receptor', 20)->nullable();
            $table->string('via_cliente', 10)->nullable();
            $table->string('via_receptor', 10)->nullable();
            $table->string('wamid_cliente')->nullable()->index();
            $table->string('wamid_receptor')->nullable()->index();
            $table->string('wamid_respuesta_cliente')->nullable();
            $table->string('wamid_respuesta_receptor')->nullable();
            $table->string('estado_mensaje_cliente', 10)->nullable();
            $table->string('estado_mensaje_receptor', 10)->nullable();
            $table->unsignedBigInteger('id_usuario_acuerdo')->nullable();
            $table->timestamp('acuerdo_en')->nullable();
            $table->string('observaciones_acuerdo', 255)->nullable();
            $table->timestamp('entregado_en')->nullable();
            $table->timestamp('vence_en');
            $table->timestamp('respondida_en')->nullable();
            $table->timestamp('receptor_respondio_en')->nullable();
            $table->timestamp('autorizada_en')->nullable();
            $table->timestamp('aplicada_en')->nullable();
            $table->timestamp('confirmada_en')->nullable();
            $table->timestamp('cerrada_en')->nullable();
            $table->timestamps();

            $table->index(['estado', 'vence_en']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_modificaciones');
    }
};

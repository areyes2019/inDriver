<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pendientes por cambios de ruta (spec tenant/046, §8.3): el cobro de un pago por acuerdo al cliente
 * y el ajuste a favor del repartidor. Solo registran obligaciones y su liquidación declarada; no
 * mueven dinero. El índice único evita duplicados por reintentos (RN-29).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cambio_ruta_pendientes', function (Blueprint $table) {
            $table->id('id_pendiente');
            $table->string('tipo', 20);
            $table->foreignId('id_pedido')->constrained('pedidos', 'id_pedido');
            $table->foreignId('id_modificacion')->constrained('pedido_modificaciones', 'id_modificacion');
            $table->unsignedBigInteger('id_conductor')->nullable()->index();
            $table->string('telefono_cliente', 20)->nullable();
            $table->string('nombre_cliente', 120)->nullable();
            $table->decimal('importe', 10, 2);
            $table->decimal('tarifa_anterior', 10, 2);
            $table->decimal('tarifa_nueva', 10, 2);
            $table->string('paga', 10);
            $table->string('recibe', 10);
            $table->string('motivo', 255);
            $table->string('estado', 10)->default('PENDIENTE');
            $table->unsignedBigInteger('id_usuario_resuelve')->nullable();
            $table->timestamp('resuelto_en')->nullable();
            $table->string('observaciones', 255)->nullable();
            $table->timestamps();

            $table->unique(['id_modificacion', 'tipo']);
            $table->index(['tipo', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cambio_ruta_pendientes');
    }
};

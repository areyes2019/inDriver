<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promociones de envío gratis con código (spec tenant/044, §8). Todo vive en la base de la flotilla
 * (D-02). `pedidos` no recibe columnas: la promoción de un pedido se lee de `promocion_usos`, y
 * `importe_envio` sigue guardando la tarifa normal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('promociones', function (Blueprint $table) {
            $table->id('id_promocion');
            $table->string('nombre', 80);
            // RN-01: ya normalizado, en mayúsculas y solo letras y números.
            $table->string('codigo', 20)->unique();
            $table->unsignedSmallInteger('envios_por_cliente');
            $table->unsignedInteger('tope_envios');
            $table->date('fecha_inicio');
            $table->date('fecha_fin');
            $table->enum('estado', ['ACTIVA', 'PAUSADA'])->default('ACTIVA');
            $table->foreignId('id_usuario')->nullable()->constrained('usuarios', 'id_usuario')->nullOnDelete();
            $table->timestamps();
        });

        // Quién activó el código. Activar no gasta envíos.
        Schema::create('promocion_clientes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('id_promocion')->constrained('promociones', 'id_promocion')->cascadeOnDelete();
            $table->string('telefono', 100);
            $table->foreignId('id_cliente')->nullable()->constrained('clientes', 'id_cliente')->nullOnDelete();
            $table->dateTime('activada_en');
            $table->timestamps();

            $table->unique(['id_promocion', 'telefono']);
            $table->index('telefono');
        });

        // Un envío gratis. El UNIQUE de `id_pedido` es la garantía de "a lo más un uso por pedido".
        Schema::create('promocion_usos', function (Blueprint $table) {
            $table->id('id_uso');
            $table->foreignId('id_promocion')->constrained('promociones', 'id_promocion')->cascadeOnDelete();
            $table->foreignId('id_pedido')->unique()->constrained('pedidos', 'id_pedido')->cascadeOnDelete();
            $table->string('telefono', 100);
            $table->foreignId('id_conductor')->nullable()->constrained('conductores', 'id_conductor')->nullOnDelete();
            $table->decimal('importe_normal', 10, 2);
            $table->enum('estado', ['APARTADO', 'CONFIRMADO', 'LIBERADO'])->default('APARTADO');
            $table->dateTime('confirmado_en')->nullable();
            $table->dateTime('liberado_en')->nullable();
            $table->timestamps();

            $table->index(['id_promocion', 'estado']);
            $table->index(['id_promocion', 'telefono', 'estado']);
            $table->index(['id_promocion', 'id_conductor', 'estado']);
        });

        // Lo que el dueño le paga a un repartidor por una promoción. Registro interno: no mueve dinero.
        Schema::create('promocion_pagos', function (Blueprint $table) {
            $table->id('id_pago');
            $table->foreignId('id_promocion')->constrained('promociones', 'id_promocion')->cascadeOnDelete();
            $table->foreignId('id_conductor')->constrained('conductores', 'id_conductor')->cascadeOnDelete();
            $table->decimal('monto', 10, 2);
            $table->string('nota', 120)->nullable();
            $table->foreignId('id_usuario')->nullable()->constrained('usuarios', 'id_usuario')->nullOnDelete();
            $table->timestamps();

            $table->index(['id_promocion', 'id_conductor']);
        });

        // La promoción con la que el bot mandó el resumen: al confirmar se aparta esa o se avisa
        // que se terminó, aunque el cliente haya visto $0 (RN-20).
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->foreignId('id_promocion')->nullable()->after('importe_envio')
                ->constrained('promociones', 'id_promocion')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('id_promocion');
        });
        Schema::dropIfExists('promocion_pagos');
        Schema::dropIfExists('promocion_usos');
        Schema::dropIfExists('promocion_clientes');
        Schema::dropIfExists('promociones');
    }
};

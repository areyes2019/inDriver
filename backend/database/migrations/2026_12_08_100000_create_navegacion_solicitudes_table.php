<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de cada vez que la app pide permiso para una ruta del Navigation SDK (spec tenant/041,
 * §10.5 y §11.4). Central, para poder sumar topes globales. No guarda calles ni la ruta (§5.6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('navegacion_solicitudes', function (Blueprint $table) {
            // La genera la app por toque: hace idempotente la pregunta (un reintento no cuenta doble).
            $table->uuid('id')->primary();
            $table->foreignId('id_tenant')->constrained('tenants', 'id_tenant')->cascadeOnDelete();
            $table->unsignedBigInteger('id_conductor');
            $table->unsignedBigInteger('id_pedido');
            $table->string('tramo', 10);
            $table->string('motivo', 24);
            $table->boolean('autorizada');
            $table->string('motivo_rechazo', 24)->nullable();
            $table->string('estado_ruta', 40)->nullable();
            $table->boolean('facturable_estimado')->default(false);
            $table->string('error', 255)->nullable();
            $table->unsignedInteger('version_app')->nullable();
            $table->timestamp('creada_en')->useCurrent();
            $table->timestamp('resuelta_en')->nullable();

            $table->index(['id_tenant', 'id_conductor', 'creada_en']);
            $table->index(['id_tenant', 'id_pedido', 'tramo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('navegacion_solicitudes');
    }
};

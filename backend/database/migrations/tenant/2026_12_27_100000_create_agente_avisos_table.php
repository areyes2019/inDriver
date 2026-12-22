<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos del agente de logística (spec tenant/050, §5.8, E5-05): cada situación operativa que detecta
 * Laravel (envío sin repartidor, retraso, GPS perdido...), con su investigación, su seguimiento y su
 * cierre. La flotilla es la base de datos misma. `llave` evita duplicados: la misma situación del
 * mismo envío nunca abre dos avisos. Se borran a los 90 días, como la traza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agente_avisos', function (Blueprint $table) {
            $table->id('id_aviso');
            $table->string('tipo', 30);
            // Tipo, envío y el momento que ancla la situación: la misma situación no se repite.
            $table->string('llave', 120)->unique();
            // Los avisos del mismo envío comparten correlación mientras alguno siga abierto.
            $table->uuid('correlacion');
            $table->unsignedBigInteger('id_pedido')->nullable();
            $table->unsignedBigInteger('id_conductor')->nullable();
            $table->string('prioridad', 10);
            $table->string('estado', 20);
            // Lo mínimo de la detección: estado del envío, minutos, folio. Sin datos del cliente.
            $table->json('contexto')->nullable();
            $table->string('resumen', 1000)->nullable();
            $table->json('opciones')->nullable();
            $table->boolean('con_ia')->default(false);
            $table->unsignedTinyInteger('revisiones')->default(0);
            $table->unsignedTinyInteger('intentos')->default(0);
            $table->string('ultimo_error', 255)->nullable();
            $table->timestamp('detectado_en');
            $table->timestamp('proxima_revision')->nullable();
            $table->timestamp('cerrado_en')->nullable();
            $table->string('cierre', 255)->nullable();
            $table->unsignedBigInteger('id_usuario_atendio')->nullable();
            $table->timestamps();

            $table->index(['estado', 'proxima_revision']);
            $table->index('id_pedido');
            $table->index('correlacion');
        });

        Schema::table('agente_ejecuciones', function (Blueprint $table) {
            $table->unsignedBigInteger('id_aviso')->nullable()->after('id_mensaje');
        });
    }

    public function down(): void
    {
        Schema::table('agente_ejecuciones', function (Blueprint $table) {
            $table->dropColumn('id_aviso');
        });

        Schema::dropIfExists('agente_avisos');
    }
};

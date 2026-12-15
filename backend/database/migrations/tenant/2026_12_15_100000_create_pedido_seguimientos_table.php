<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El enlace de seguimiento de un pedido de WhatsApp y la ruta que comparten todos los que lo abren
 * (spec tenant/043, §8).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedido_seguimientos', function (Blueprint $table) {
            $table->id('id_seguimiento');
            $table->unsignedBigInteger('id_pedido')->unique();
            $table->char('clave', 24)->unique();
            $table->string('tramo', 10)->nullable();
            $table->json('ruta_puntos')->nullable();
            $table->unsignedInteger('ruta_segundos')->nullable();
            $table->dateTime('ruta_calculada_en')->nullable();
            $table->unsignedTinyInteger('recalculos')->default(0);
            $table->dateTime('vence_en')->nullable();
            $table->timestamps();

            $table->foreign('id_pedido')->references('id_pedido')->on('pedidos')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_seguimientos');
    }
};

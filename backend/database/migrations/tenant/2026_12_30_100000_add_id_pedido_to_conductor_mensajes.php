<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/047 v1.12 (D-67, RN-MD-50): el chat único entre despacho y el repartidor guarda el viaje
 * activo del repartidor al escribirse cada mensaje, para la etiqueta "ENV-..." y para que el agente de
 * logística lea las respuestas de ese envío. Nulo sin viaje. Nada se borra de `pedido_notas` (D-72).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conductor_mensajes', function (Blueprint $table) {
            $table->unsignedBigInteger('id_pedido')->nullable()->after('id_usuario');
            $table->index(['id_pedido', 'origen']);
        });
    }

    public function down(): void
    {
        Schema::table('conductor_mensajes', function (Blueprint $table) {
            $table->dropIndex(['id_pedido', 'origen']);
            $table->dropColumn('id_pedido');
        });
    }
};

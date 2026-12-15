<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Para cuándo es el envío que se arma por WhatsApp (spec tenant/031, D26 y RN-71). Las dos columnas
 * nulas son "lo antes posible". `pide_hora` marca que el bot tiene que preguntar la hora exacta,
 * porque el cliente dio una vaga o una que no se puede (RN-66 y RN-67).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->date('fecha_servicio')->nullable()->after('descripcion_paquete');
            $table->string('hora_desde', 5)->nullable()->after('fecha_servicio');
            $table->boolean('pide_hora')->default(false)->after('hora_desde');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropColumn(['fecha_servicio', 'hora_desde', 'pide_hora']);
        });
    }
};

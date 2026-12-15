<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tarifa nocturna (spec tenant/045). `pedidos.tarifa_nocturna` dice si el envío se cobró con ella
 * (RN-07); los envíos de antes quedan en `false`. En la hoja de WhatsApp, `cotizado_en` y
 * `tarifa_nocturna` sirven para respetar el precio 5 minutos al cambiar de horario (RN-12).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->boolean('tarifa_nocturna')->default(false)->after('importe_envio');
        });

        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->timestamp('cotizado_en')->nullable()->after('importe_envio');
            $table->boolean('tarifa_nocturna')->default(false)->after('cotizado_en');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropColumn(['cotizado_en', 'tarifa_nocturna']);
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropColumn('tarifa_nocturna');
        });
    }
};

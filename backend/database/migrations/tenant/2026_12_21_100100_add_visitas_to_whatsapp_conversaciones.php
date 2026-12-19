<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/031, versión 1.9: la cuenta de visitas para rotar el saludo (RN-100, RN-101), cuándo
 * se mandó el aviso del número nuevo (RN-140, una vez por teléfono) y cuándo pidió que le llamen
 * (RN-111).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->unsignedInteger('visitas')->default(0);
            $table->timestamp('aviso_numero_en')->nullable();
            $table->timestamp('pide_llamada_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->dropColumn(['visitas', 'aviso_numero_en', 'pide_llamada_en']);
        });
    }
};

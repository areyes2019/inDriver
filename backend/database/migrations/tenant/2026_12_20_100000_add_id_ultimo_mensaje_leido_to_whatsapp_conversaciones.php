<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hasta qué mensaje vio alguien del Panel cada conversación (spec tenant/047, RN-11; spec 031,
 * RN-92). Los no leídos son los mensajes del cliente con un id mayor.
 *
 * Lo que ya existía se da por leído: sin eso, al desplegar, cada conversación vieja amanecería con
 * todo su historial como "no leído".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->unsignedBigInteger('id_ultimo_mensaje_leido')->nullable();
        });

        DB::table('whatsapp_conversaciones')->update([
            'id_ultimo_mensaje_leido' => DB::raw('(SELECT MAX(whatsapp_mensajes.id_mensaje) FROM whatsapp_mensajes WHERE whatsapp_mensajes.id_conversacion = whatsapp_conversaciones.id_conversacion)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->dropColumn('id_ultimo_mensaje_leido');
        });
    }
};

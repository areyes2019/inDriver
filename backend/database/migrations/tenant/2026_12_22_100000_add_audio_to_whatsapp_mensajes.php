<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audios del cliente (spec tenant/031 v1.10, D33 y RN-141 a RN-150). El texto que sale del audio va
 * en `texto`, como cualquier mensaje; aquí queda el id del archivo en Meta (para bajarlo cuando haga
 * falta), qué pasó al pasarlo a texto y cuántos segundos duró, para medir el costo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->string('archivo_id_meta', 100)->nullable();
            $table->string('audio_estado', 20)->nullable();
            $table->unsignedSmallInteger('audio_segundos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->dropColumn(['archivo_id_meta', 'audio_estado', 'audio_segundos']);
        });
    }
};

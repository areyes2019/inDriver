<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Imágenes y documentos del chat (spec tenant/047, D-45 a D-47; spec 031, RN-95 a RN-98). El archivo
 * vive en el almacenamiento privado de la flotilla; aquí solo dónde está y qué es. `tipo` (image,
 * document) ya existía.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->string('archivo_ruta')->nullable();
            $table->string('archivo_nombre')->nullable();
            $table->string('archivo_mime', 120)->nullable();
            $table->unsignedBigInteger('archivo_bytes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->dropColumn(['archivo_ruta', 'archivo_nombre', 'archivo_mime', 'archivo_bytes']);
        });
    }
};

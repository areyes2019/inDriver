<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Respuestas automáticas de los negocios (spec tenant/031 v1.21, D44). En un mensaje entrante dice si
 * lo mandó solo el WhatsApp del negocio (nulo: no se ha revisado); en uno saliente, que es la
 * despedida que recibe (RN-186).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->boolean('automatico')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_mensajes', function (Blueprint $table) {
            $table->dropColumn('automatico');
        });
    }
};

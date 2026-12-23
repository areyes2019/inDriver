<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Por qué la conversación pasó a una persona, cuando no fue el cliente quien lo pidió (spec 051,
 * RN-21; tenant/031 RN-178): hoy solo "sin_saldo". Se limpia al devolverla al bot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->string('motivo_persona', 30)->nullable()->after('pide_persona_en');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_conversaciones', function (Blueprint $table) {
            $table->dropColumn('motivo_persona');
        });
    }
};

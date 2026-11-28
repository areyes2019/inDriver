<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/037 v1.1, D15: la licencia está suspendida y el autorregistrado tiene perfil desde
 * que se registra, sin licencia. Ningún valor existente cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conductores', function (Blueprint $table) {
            $table->string('numero_licencia')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('conductores', function (Blueprint $table) {
            $table->string('numero_licencia')->nullable(false)->change();
        });
    }
};

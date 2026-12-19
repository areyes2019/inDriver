<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/006, RN-IN-01 (spec 031 v1.9, RN-123): las referencias de cada punto pasan a ser las
 * "Indicaciones" (dónde es y qué hacer ahí) y suben de 255 a 500 caracteres.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('referencias_recogida', 500)->nullable()->change();
            $table->string('referencias_entrega', 500)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('referencias_recogida', 255)->nullable()->change();
            $table->string('referencias_entrega', 255)->nullable()->change();
        });
    }
};

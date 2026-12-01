<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/039, D6: a cuántos metros del punto marcó el conductor la llegada. Nula en los
 * cambios que no son llegadas y en los que manda una App anterior a la 039.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedido_estados', function (Blueprint $table) {
            $table->unsignedInteger('distancia_metros')->nullable()->after('longitud');
        });
    }

    public function down(): void
    {
        Schema::table('pedido_estados', function (Blueprint $table) {
            $table->dropColumn('distancia_metros');
        });
    }
};

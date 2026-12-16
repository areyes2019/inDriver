<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Modificar la ruta con autorización del cliente (spec tenant/046, §8.2 y §8.4). Solo agrega: los
 * envíos de antes quedan en versión 0, sin tramos consolidados ni adicionales, y
 * `nombre_solicitante`/`telefono_solicitante` (los datos de quien recibe) no se tocan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->unsignedInteger('version_ruta')->default(0);
            $table->decimal('distancia_ruta_km', 8, 2)->nullable();
            $table->decimal('km_consolidados', 8, 2)->default(0);
            $table->json('punto_consolidado')->nullable();
            $table->unsignedInteger('minutos_estimados')->nullable();
            $table->string('nombre_contratante', 120)->nullable();
            $table->string('telefono_contratante', 20)->nullable();
            $table->decimal('adicional_receptor', 10, 2)->default(0);
            $table->decimal('adicional_acuerdo', 10, 2)->default(0);
        });

        Schema::table('conductores', function (Blueprint $table) {
            $table->unsignedSmallInteger('version_app')->nullable();
            $table->timestamp('version_app_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('conductores', function (Blueprint $table) {
            $table->dropColumn(['version_app', 'version_app_en']);
        });

        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropColumn([
                'version_ruta', 'distancia_ruta_km', 'km_consolidados', 'punto_consolidado', 'minutos_estimados',
                'nombre_contratante', 'telefono_contratante', 'adicional_receptor', 'adicional_acuerdo',
            ]);
        });
    }
};

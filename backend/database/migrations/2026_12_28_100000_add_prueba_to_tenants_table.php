<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Flotillas de prueba (spec 051, §11.1). Las flotillas que ya existen quedan `Cliente`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->enum('tipo', ['Cliente', 'Prueba'])->default('Cliente')->after('modo_estado');
            // T-04: por dónde llegó el prospecto ("Facebook", "Google", "Directo"…).
            $table->string('origen_registro', 60)->nullable()->after('tipo');
            $table->string('utm_campaign', 120)->nullable()->after('origen_registro');
            // Respuestas informativas del paso 2 (A-05, P-01, P-02).
            $table->string('prueba_repartidores_hoy', 30)->nullable()->after('utm_campaign');
            $table->string('prueba_numero_exclusivo', 30)->nullable()->after('prueba_repartidores_hoy');
            $table->string('prueba_quien_despacha', 30)->nullable()->after('prueba_numero_exclusivo');
            $table->index('tipo');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropIndex(['tipo']);
            $table->dropColumn([
                'tipo', 'origen_registro', 'utm_campaign',
                'prueba_repartidores_hoy', 'prueba_numero_exclusivo', 'prueba_quien_despacha',
            ]);
        });
    }
};

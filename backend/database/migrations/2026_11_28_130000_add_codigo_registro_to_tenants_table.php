<?php

use App\Support\CodigoRegistro;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Código de registro de cada flotilla (spec tenant/037, D1, RN-01 y RN-02). Nullable solo para
 * poder llenarlo después de crear la columna. Volver a correr el relleno no cambia los códigos que
 * ya existen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('codigo_registro', 6)->nullable()->unique()->after('slug');
        });

        DB::table('tenants')->whereNull('codigo_registro')->orderBy('id_tenant')
            ->get(['id_tenant', 'nombre_comercial'])
            ->each(function ($tenant) {
                DB::table('tenants')->where('id_tenant', $tenant->id_tenant)->update([
                    'codigo_registro' => CodigoRegistro::generarUnico((string) $tenant->nombre_comercial),
                ]);
            });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropUnique(['codigo_registro']);
            $table->dropColumn('codigo_registro');
        });
    }
};

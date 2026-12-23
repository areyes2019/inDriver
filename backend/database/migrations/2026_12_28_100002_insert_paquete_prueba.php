<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Paquete de los 100 envíos de la prueba (spec 051, RN-16 y §11.3). `Inactivo` para que no se
 * ofrezca a la venta; solo lo acredita la creación de una flotilla de prueba.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('paquetes_viajes')->where('codigo_paquete', 'PRUEBA-100')->exists()) {
            return;
        }

        DB::table('paquetes_viajes')->insert([
            'codigo_paquete' => 'PRUEBA-100',
            'nombre' => 'Prueba gratis',
            'descripcion' => '100 envíos sin costo para una flotilla de prueba (spec 051). No se vende.',
            'cantidad_viajes' => 100,
            'precio' => 0,
            'estado' => 'Inactivo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('paquetes_viajes')->where('codigo_paquete', 'PRUEBA-100')->delete();
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Autorregistro de conductores (spec tenant/037, D3 y §6): "pendiente" y "rechazado" son dos
 * valores más de `usuarios.estado`; no hay tabla de solicitudes. Los usuarios que ya existen se
 * quedan como están, con `origen = Panel`.
 */
return new class extends Migration
{
    private const BASE = ['Activo', 'Suspendido', 'Inactivo'];

    public function up(): void
    {
        $this->cambiarEnum([...self::BASE, 'Pendiente', 'Rechazado']);

        Schema::table('usuarios', function (Blueprint $table) {
            $table->enum('origen', ['Panel', 'App'])->default('Panel')->after('estado');
            $table->timestamp('autorizado_en')->nullable()->after('origen');
            $table->timestamp('bienvenida_enviada_en')->nullable()->after('autorizado_en');
            $table->index(['origen', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::table('usuarios', function (Blueprint $table) {
            $table->dropIndex(['origen', 'estado']);
            $table->dropColumn(['origen', 'autorizado_en', 'bienvenida_enviada_en']);
        });

        // Un pendiente o rechazado nunca operó: al volver al enum anterior queda inactivo.
        DB::table('usuarios')->whereIn('estado', ['Pendiente', 'Rechazado'])->update(['estado' => 'Inactivo']);

        $this->cambiarEnum(self::BASE);
    }

    /**
     * @param  array<int, string>  $estados
     */
    private function cambiarEnum(array $estados): void
    {
        Schema::table('usuarios', function (Blueprint $table) use ($estados) {
            $table->enum('estado', $estados)->default('Activo')->change();
        });
    }
};

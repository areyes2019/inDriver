<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Envío de comida por WhatsApp (spec tenant/048): la forma de pago en la que quien entrega paga el
 * envío y al que recibe se le cobra un producto (§7), el nombre del negocio del cliente (D-02) y,
 * en la hoja de la conversación, el negocio y la preparación de la comida (§11).
 */
return new class extends Migration
{
    private const MODALIDADES = ['RECEPTOR_PAGA_ENVIO', 'REMITENTE_PAGA_ENVIO', 'RECEPTOR_PAGA_ENVIO_PRODUCTOS'];

    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->enum('modalidad_pago', [...self::MODALIDADES, 'REMITENTE_PAGA_ENVIO_PRODUCTOS'])->change();
        });

        Schema::table('clientes', function (Blueprint $table) {
            $table->string('nombre_negocio', 120)->nullable()->after('nombre');
        });

        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->string('nombre_negocio', 120)->nullable();
            $table->unsignedSmallInteger('minutos_preparacion')->nullable();
            $table->dateTime('lista_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_solicitudes', function (Blueprint $table) {
            $table->dropColumn(['nombre_negocio', 'minutos_preparacion', 'lista_en']);
        });

        Schema::table('clientes', function (Blueprint $table) {
            $table->dropColumn('nombre_negocio');
        });

        // Sin la forma nueva, el pedido queda como contra entrega: el producto se sigue cobrando.
        DB::table('pedidos')->where('modalidad_pago', 'REMITENTE_PAGA_ENVIO_PRODUCTOS')
            ->update(['modalidad_pago' => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS']);

        Schema::table('pedidos', function (Blueprint $table) {
            $table->enum('modalidad_pago', self::MODALIDADES)->change();
        });
    }
};

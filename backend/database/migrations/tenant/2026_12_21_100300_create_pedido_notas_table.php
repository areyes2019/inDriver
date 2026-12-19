<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * spec tenant/006, RN-IN-03 (spec 031 v1.9, RN-126): lo que se agrega a un envío después de
 * crearlo. No se edita ni se borra; `visto_en` marca cuándo la vio alguien del Panel (spec 047).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedido_notas', function (Blueprint $table) {
            $table->id('id_nota');
            $table->foreignId('id_pedido')->constrained('pedidos', 'id_pedido')->cascadeOnDelete();
            $table->string('texto', 500);
            $table->string('origen', 15);
            $table->unsignedBigInteger('id_usuario')->nullable();
            $table->timestamp('visto_en')->nullable();
            $table->timestamps();

            $table->index(['id_pedido', 'id_nota']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_notas');
    }
};

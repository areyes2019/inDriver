<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solicitudes de código por WhatsApp del formulario "Quiero una prueba" (spec 051, §11.2). Las que
 * no se verifican se borran a las 24 horas (RN-01). El tope de 3 códigos al día se cuenta aquí.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('verificaciones_prueba', function (Blueprint $table) {
            $table->id('id_verificacion');
            // Público y difícil de adivinar: es lo que viaja en la URL de los pasos siguientes.
            $table->uuid('uuid')->unique();
            $table->string('telefono', 20)->index();
            $table->string('email', 160)->index();
            // Pasos 1-3, cifrados; la contraseña ya va con hash.
            $table->text('datos');
            $table->string('codigo_hash');
            $table->unsignedTinyInteger('intentos')->default(0);
            $table->unsignedTinyInteger('envios')->default(1);
            $table->timestamp('expira_en');
            $table->timestamp('enviado_en');
            $table->timestamp('verificado_en')->nullable();
            $table->string('slug_reservado')->nullable();
            $table->string('codigo_flotilla_reservado', 6)->nullable();
            $table->foreignId('id_tenant')->nullable()->constrained('tenants', 'id_tenant')->nullOnDelete();
            // RN-13: entrada única al Panel después de crear la flotilla.
            $table->string('entrada_hash')->nullable();
            $table->timestamp('entrada_usada_en')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('verificaciones_prueba');
    }
};

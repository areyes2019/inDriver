<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\VerificacionPrueba;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Borra las solicitudes del formulario de prueba que no se confirmaron en 24 horas (spec 051, A-22
 * y RN-01). Las confirmadas se quedan: dicen de qué solicitud nació cada flotilla de prueba.
 */
#[Signature('prueba:purgar-verificaciones')]
#[Description('Borra las solicitudes de código de prueba sin confirmar de más de 24 horas')]
class PurgarVerificacionesPrueba extends Command
{
    public function handle(): int
    {
        $borradas = VerificacionPrueba::whereNull('verificado_en')
            ->where('created_at', '<', now()->subDay())
            ->delete();

        $this->info("Solicitudes borradas: {$borradas}");

        return self::SUCCESS;
    }
}

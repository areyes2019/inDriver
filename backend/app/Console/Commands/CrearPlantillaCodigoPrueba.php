<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\WhatsappNumero;
use App\Services\Whatsapp\PlantillasWhatsapp;
use App\Services\Whatsapp\WhatsappClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Http\Client\RequestException;

/**
 * Da de alta en Meta la plantilla de Autenticación del código de la prueba gratis, en la cuenta del
 * número de `PRUEBA_WHATSAPP_PHONE_NUMBER_ID`, y muestra su estado (spec 051, PD-01). Se puede
 * correr las veces que haga falta.
 */
#[Signature('whatsapp:plantilla-codigo-prueba')]
#[Description('Crea en Meta la plantilla del código de "Quiero una prueba" y muestra su estado')]
class CrearPlantillaCodigoPrueba extends Command
{
    public function handle(WhatsappClient $cliente): int
    {
        $numero = WhatsappNumero::where('phone_number_id', (string) config('prueba.whatsapp_phone_number_id'))->first();

        if ($numero === null) {
            $this->error('Falta PRUEBA_WHATSAPP_PHONE_NUMBER_ID o ese número no está conectado (whatsapp:conectar-numero).');

            return self::FAILURE;
        }

        if ($numero->waba_id === null) {
            $this->error('El número no tiene guardada su cuenta de WhatsApp Business. Córrela una vez con whatsapp:crear-plantillas {slug} --waba=');

            return self::FAILURE;
        }

        try {
            if (! isset($cliente->estadoPlantillas($numero)[PlantillasWhatsapp::CODIGO_PRUEBA])) {
                $cliente->crearPlantillaCodigo($numero);
                $this->info('Plantilla '.PlantillasWhatsapp::CODIGO_PRUEBA.' enviada a revisión.');
            }

            $estado = $cliente->estadoPlantillas($numero)[PlantillasWhatsapp::CODIGO_PRUEBA] ?? 'NO ENCONTRADA';
        } catch (RequestException $e) {
            $this->error('Meta rechazó la petición: '.($e->response->json('error.message') ?? $e->getMessage()));

            return self::FAILURE;
        }

        $this->line(PlantillasWhatsapp::CODIGO_PRUEBA.': '.$estado);

        return self::SUCCESS;
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\Whatsapp\VentasWhatsappService;

/**
 * Las tarifas de la flotilla, en el mismo texto que ya manda el bot (spec tenant/050, §5.3; spec
 * tenant/049, RN-12 a RN-14 y D-04).
 */
class VerTarifas extends HerramientaDeConsulta
{
    public function __construct(private readonly VentasWhatsappService $ventas) {}

    public function nombre(): string
    {
        return 'ver_tarifas';
    }

    public function descripcion(): string
    {
        return 'Las tarifas de la flotilla (banderazo, kilómetro adicional y tarifa de noche) en un texto listo para el cliente. '
            .'Úsala cuando pregunten cuánto cobran en general; para un viaje concreto usa cotizar.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $texto = $this->ventas->textoDePrecios();

        if ($texto === null) {
            return ResultadoHerramienta::error('SIN_TARIFAS', 'La flotilla no tiene sus tarifas configuradas.', false, ['Pasa a una persona.']);
        }

        return ResultadoHerramienta::ok(
            ['texto_para_cliente' => $texto],
            ['Comparte el texto tal cual; no cambies ni calcules cifras (T-06).'],
        );
    }
}

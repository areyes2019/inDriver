<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\ModificacionRuta\ModificacionRechazada;
use App\Services\ModificacionRuta\ModificacionRutaService;

/**
 * Prepara un cambio de destino o de recogida y calcula el incremento autorizable, con el mismo
 * cálculo del Panel, que no guarda nada (spec tenant/050, §5.3 y E1-04; spec tenant/046).
 *
 * No manda la solicitud de autorización: eso lo hace el despachador desde el Panel. Del cálculo
 * se quitan la posición del repartidor, los teléfonos, la línea de la ruta y las tarifas (E1-03).
 */
class CalcularCambioDestino extends HerramientaDeConsulta
{
    public function __construct(private readonly ModificacionRutaService $modificaciones) {}

    public function nombre(): string
    {
        return 'calcular_cambio_destino';
    }

    public function descripcion(): string
    {
        return 'Calcula si un envío ya creado de la persona que escribe puede cambiar su punto de entrega o de recogida a un id_punto nuevo, '
            .'y cuánto subiría el precio. Solo calcula: la solicitud de autorización al cliente la manda el despachador.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'folio' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Folio del envío, como PED-000047.'],
                'punto' => ['type' => 'string', 'enum' => ['entrega', 'recogida'], 'description' => 'Qué punto cambia.'],
                'id_punto_nuevo' => ['type' => 'string', 'maxLength' => 10, 'description' => 'id_punto de la dirección nueva.'],
            ],
            'required' => ['folio', 'punto', 'id_punto_nuevo'],
            'additionalProperties' => false,
        ];
    }

    public function segundosLimite(): int
    {
        return 20;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $folio = strtoupper(trim((string) $entrada['folio']));
        $pedido = $contexto->pedidos()->where('numero_pedido', $folio)->first();

        if ($pedido === null) {
            return ResultadoHerramienta::error('ENVIO_NO_ENCONTRADO', "No hay un envío {$folio} de esta persona.", true);
        }

        $nuevo = $contexto->punto((string) $entrada['id_punto_nuevo']);
        if ($nuevo === null) {
            return ResultadoHerramienta::error('PUNTO_DESCONOCIDO', 'Usa un id_punto que haya devuelto ubicar_direccion o ver_cliente.', true);
        }

        $punto = ['direccion' => $nuevo['direccion'], 'lat' => $nuevo['lat'], 'lng' => $nuevo['lng']];

        try {
            $calculo = $this->modificaciones->calcular($pedido, [$entrada['punto'] => $punto]);
        } catch (ModificacionRechazada $e) {
            return ResultadoHerramienta::error($e->codigo, $e->getMessage(), false, ['Si el cliente insiste, pasa a una persona.']);
        }

        if (! $calculo['cambia_recogida'] && ! $calculo['cambia_entrega']) {
            return ResultadoHerramienta::error('SIN_CAMBIO', 'El punto nuevo es el mismo que ya tiene el envío.', true);
        }

        return ResultadoHerramienta::ok([
            'folio' => $folio,
            'punto' => $entrada['punto'],
            'direccion_nueva' => $nuevo['direccion'],
            'distancia_nueva_km' => $calculo['distancia_nueva_km'],
            'minutos_recorrido' => $calculo['minutos_estimados'],
            'importe_anterior' => $calculo['importe_anterior'],
            'incremento' => $calculo['adicional'],
            'importe_nuevo' => $calculo['importe_nuevo'],
            'sin_cambio_de_precio' => $calculo['sin_cambio_tarifa'],
        ], [
            'Solo es un cálculo: el envío no cambia. Pasa el caso al despachador con este cálculo; él manda la solicitud de autorización al cliente (E1-04).',
            'Las cifras son de este cálculo: no las cambies (T-06).',
        ]);
    }
}

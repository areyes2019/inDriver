<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\CotizacionPedidoService;
use App\Support\HoraOperacion;
use App\Support\Programacion;

/**
 * Distancia por calle, minutos de recorrido y precio del envío entre dos puntos ya ubicados, con el
 * motor único de cotización y la tarifa de noche (spec tenant/050, §5.3; spec tenant/035, RN-20;
 * spec tenant/045). La IA nunca calcula el precio: lo copia de aquí (T-06).
 */
class Cotizar extends HerramientaDeConsulta
{
    public function __construct(private readonly CotizacionPedidoService $cotizacion) {}

    public function nombre(): string
    {
        return 'cotizar';
    }

    public function descripcion(): string
    {
        return 'Calcula la distancia por calle, los minutos de recorrido y el precio del envío entre dos id_punto. '
            .'Para un envío programado manda fecha y hora; vacías es lo antes posible.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id_recogida' => ['type' => 'string', 'maxLength' => 10, 'description' => 'id_punto donde se recoge.'],
                'id_entrega' => ['type' => 'string', 'maxLength' => 10, 'description' => 'id_punto donde se entrega.'],
                'fecha' => ['type' => 'string', 'maxLength' => 10, 'description' => 'YYYY-MM-DD de un envío programado (hoy o mañana), o vacío.'],
                'hora' => ['type' => 'string', 'maxLength' => 5, 'description' => 'HH:MM de un envío programado, en múltiplos de 15 minutos, o vacío.'],
            ],
            'required' => ['id_recogida', 'id_entrega', 'fecha', 'hora'],
            'additionalProperties' => false,
        ];
    }

    public function segundosLimite(): int
    {
        return 20;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $recogida = $contexto->punto((string) $entrada['id_recogida']);
        $entrega = $contexto->punto((string) $entrada['id_entrega']);

        if ($recogida === null || $entrega === null) {
            return ResultadoHerramienta::error('PUNTO_DESCONOCIDO', 'Usa un id_punto que haya devuelto ubicar_direccion o ver_cliente.', true);
        }

        $fecha = trim((string) $entrada['fecha']);
        $hora = trim((string) $entrada['hora']);
        $momento = null;

        if ($fecha !== '' || $hora !== '') {
            $problema = Programacion::problema($fecha, $hora);

            if ($problema !== null) {
                return ResultadoHerramienta::error('HORA_NO_PROGRAMABLE', Programacion::mensaje($problema), true, ['Usa ver_restricciones para ver las horas que se pueden programar.']);
            }

            $momento = HoraOperacion::momento($fecha, $hora);
        }

        $resultado = $this->cotizacion->cotizar(
            ['lat' => $recogida['lat'], 'lng' => $recogida['lng']],
            ['lat' => $entrega['lat'], 'lng' => $entrega['lng']],
            momento: $momento,
        );

        if (! $resultado->ok()) {
            return match ($resultado->motivo) {
                CotizacionPedidoService::FUERA_DE_ZONA => ResultadoHerramienta::error('FUERA_DE_ZONA', "La {$resultado->punto} queda fuera de la zona de servicio.", true),
                CotizacionPedidoService::SIN_TARIFAS => ResultadoHerramienta::error('SIN_TARIFAS', 'La flotilla no tiene sus tarifas configuradas.', false, ['Pasa a una persona.']),
                default => ResultadoHerramienta::error('SIN_RUTA', 'No se pudo calcular la ruta entre esos puntos.', true),
            };
        }

        return ResultadoHerramienta::ok([
            'recogida' => $recogida['direccion'],
            'entrega' => $entrega['direccion'],
            'km' => $resultado->km,
            'minutos_recorrido' => $resultado->minutos,
            'importe_envio' => $resultado->importeEnvio,
            'precio_en_texto' => '$'.number_format((float) $resultado->importeEnvio, 2),
            'tarifa_nocturna' => $resultado->nocturna,
            'cuando' => $momento === null ? 'lo antes posible' : HoraOperacion::enPalabras($fecha, $hora),
        ], [
            'El precio es el de esta cotización: cópialo tal cual, no lo redondees ni lo cambies (T-06).',
            'Los minutos son de recorrido, no una promesa de llegada (C-06).',
            'Cotizar no crea el envío: se crea solo cuando el cliente toca Confirmar (E1-02).',
        ]);
    }
}

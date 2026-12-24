<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\CotizacionPedidoService;
use App\Services\Whatsapp\ResultadoUbicacion;
use App\Services\Whatsapp\UbicadorDirecciones;

/**
 * Busca, valida y desambigua una dirección con el mismo ubicador del bot (spec tenant/050, §5.3;
 * spec tenant/031, RN-117 a RN-132). No anota nada en el borrador.
 *
 * El modelo nunca recibe coordenadas: cada punto encontrado queda guardado en el contexto y el
 * modelo solo ve su id_punto.
 */
class UbicarDireccion extends HerramientaDeConsulta
{
    public function __construct(
        private readonly UbicadorDirecciones $ubicador,
        private readonly CotizacionPedidoService $cotizacion,
    ) {}

    public function nombre(): string
    {
        return 'ubicar_direccion';
    }

    public function descripcion(): string
    {
        return 'Busca una dirección o un negocio en el mapa con las palabras del cliente y dice si está dentro de la zona de servicio. '
            .'Devuelve un id_punto, o varias opciones si es ambigua. Copia las palabras del cliente, sin completarlas.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'direccion' => ['type' => 'string', 'maxLength' => 300, 'description' => 'Calle, número, colonia y ciudad, como las dijo el cliente. Vacío si solo nombró un negocio.'],
                'entre_calles' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Calles de cruce, si las dijo. Vacío si no.'],
                'lugar' => ['type' => 'string', 'maxLength' => 150, 'description' => 'Nombre de un negocio o lugar, si lo nombró. Vacío si no.'],
                'zona' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Pista de zona del negocio ("el del centro"), si la dijo. Vacío si no.'],
                'id_punto_cercano' => ['type' => 'string', 'maxLength' => 10, 'description' => 'id_punto de la otra dirección del envío, para preferir la sucursal más cercana. Vacío si no hay.'],
            ],
            'required' => ['direccion', 'entre_calles', 'lugar', 'zona', 'id_punto_cercano'],
            'additionalProperties' => false,
        ];
    }

    public function segundosLimite(): int
    {
        return 20;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $direccion = trim((string) $entrada['direccion']);
        $lugar = trim((string) $entrada['lugar']);

        if ($direccion === '' && $lugar === '') {
            return ResultadoHerramienta::error('SIN_DIRECCION', 'Hace falta una dirección o el nombre de un lugar.', true);
        }

        $cercano = $entrada['id_punto_cercano'] !== '' ? $contexto->punto((string) $entrada['id_punto_cercano']) : null;
        $cerca = $cercano !== null ? ['lat' => $cercano['lat'], 'lng' => $cercano['lng']] : null;

        $resultado = $this->ubicador->ubicar($direccion, trim((string) $entrada['entre_calles']), $lugar, trim((string) $entrada['zona']), $cerca);

        $restricciones = ['Si hay varias opciones, pregunta al cliente cuál es; no elijas tú.'];

        // spec tenant/050 §5.9, opción A: un lugar grande se acepta, y se pregunta en qué parte.
        if ($resultado->amplio) {
            $restricciones[] = 'Es un lugar amplio: pregunta en qué parte o una referencia, salvo que ya la dio, y anótala en las indicaciones de ese punto.';
        }

        return match ($resultado->tipo) {
            ResultadoUbicacion::UBICADO => ResultadoHerramienta::ok([
                'resultado' => 'ubicado',
                ...$this->punto($resultado->direccion, (float) $resultado->lat, (float) $resultado->lng, $contexto),
                'nombre' => $resultado->nombre,
                'lugar_amplio' => $resultado->amplio,
                'cerrado_ahora' => $resultado->cerradoAhora !== null,
                'abre' => $resultado->abre?->format('Y-m-d H:i'),
            ], $restricciones),
            ResultadoUbicacion::OPCIONES => ResultadoHerramienta::ok([
                'resultado' => 'opciones',
                'opciones' => array_map(fn (array $o) => [
                    'nombre' => $o['nombre'],
                    ...$this->punto($o['direccion'], (float) $o['lat'], (float) $o['lng'], $contexto),
                ], $resultado->opciones),
            ], $restricciones),
            ResultadoUbicacion::CERRADO_DEFINITIVO => ResultadoHerramienta::error('CERRADO_DEFINITIVO', 'Ese negocio cerró definitivamente según Google.', true),
            ResultadoUbicacion::IMPRECISO => ResultadoHerramienta::error('DIRECCION_GENERAL', 'Solo se encontró la zona (colonia o ciudad), no un domicilio. Pide calle y número, una referencia, o que comparta su ubicación desde WhatsApp.', true),
            default => ResultadoHerramienta::error('NO_ENCONTRADO', 'No se encontró en el mapa. Pide calle, número y colonia, o que comparta su ubicación desde WhatsApp.', true),
        };
    }

    /**
     * @return array{id_punto: string, direccion: string, en_zona: bool}
     */
    private function punto(string $direccion, float $lat, float $lng, ContextoAgente $contexto): array
    {
        return [
            'id_punto' => $contexto->registrarPunto($direccion, $lat, $lng, 'ubicar_direccion'),
            'direccion' => $direccion,
            'en_zona' => $this->cotizacion->cubre($lat, $lng),
        ];
    }
}

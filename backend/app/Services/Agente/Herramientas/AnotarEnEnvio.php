<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\PedidoEstadoService;
use App\Services\PedidoNotaService;

/**
 * Agrega una nota del cliente a uno de sus envíos, como el bot (031 RN-107), y así registra también
 * las incidencias (spec tenant/050, §8 y §5.3). Lo ven el despachador y, si ya tiene, el repartidor.
 */
class AnotarEnEnvio implements Herramienta
{
    public function __construct(private readonly PedidoNotaService $notas) {}

    public function nombre(): string
    {
        return 'anotar_en_envio';
    }

    public function descripcion(): string
    {
        return 'Agrega una nota a un envío de la persona que escribe (algo que deban saber el despachador o el repartidor, '
            .'o una incidencia). Con folio vacío usa su envío activo más reciente.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'folio' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Folio como PED-000047, o vacío para el envío activo más reciente.'],
                'nota' => ['type' => 'string', 'minLength' => 1, 'maxLength' => PedidoNota::MAX_TEXTO, 'description' => 'La nota, clara y breve, con lo que dijo el cliente.'],
            ],
            'required' => ['folio', 'nota'],
            'additionalProperties' => false,
        ];
    }

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Atencion;
    }

    public function segundosLimite(): int
    {
        return 15;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $pedido = self::envioDe($contexto, (string) $entrada['folio']);

        if ($pedido === null) {
            return ResultadoHerramienta::error('ENVIO_NO_ENCONTRADO', 'Esta persona no tiene ese envío ni uno en curso.', true);
        }

        $this->notas->agregar($pedido, trim((string) $entrada['nota']), PedidoNota::CLIENTE);
        $terminado = in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true);

        return ResultadoHerramienta::ok([
            'folio' => $pedido->numero_pedido,
            'anotada' => true,
            'la_ve_el_repartidor' => ! $terminado && $pedido->id_conductor !== null,
            'envio_terminado' => $terminado,
        ], ['Una nota no cambia el envío. Si pide cancelar o cambiar el destino, usa pasar_a_persona.']);
    }

    /**
     * Un envío de quien escribe por folio o, con folio vacío, el activo más reciente. Nunca de otro
     * cliente (§8).
     */
    public static function envioDe(ContextoAgente $contexto, string $folio): ?Pedido
    {
        $folio = strtoupper(trim($folio));

        return $folio === ''
            ? $contexto->pedidos()->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)->latest('id_pedido')->first()
            : $contexto->pedidos()->where('numero_pedido', $folio)->first();
    }
}

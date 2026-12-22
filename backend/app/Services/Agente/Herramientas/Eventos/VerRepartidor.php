<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas\Eventos;

use App\Models\Tenant\Conductor;
use App\Models\Tenant\Pedido;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\HerramientaDeEventos;
use App\Services\Agente\Herramientas\HerramientaDeConsulta;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\PedidoEstadoService;

/**
 * El repartidor del aviso en este momento (spec tenant/050, §5.8): si está en línea, hace cuánto
 * dio señal de vida y hace cuánto mandó ubicación, y qué envíos lleva. Sin coordenadas ni teléfono.
 */
class VerRepartidor extends HerramientaDeConsulta implements HerramientaDeEventos
{
    public function nombre(): string
    {
        return 'ver_repartidor';
    }

    public function descripcion(): string
    {
        return 'Lee en este momento al repartidor del aviso: si está en línea, minutos desde su última señal y desde su última ubicación, por qué se desconectó y qué envíos lleva.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $aviso = $contexto->aviso;
        $idConductor = $aviso?->id_conductor
            ?? ($aviso?->id_pedido !== null ? Pedido::whereKey($aviso->id_pedido)->value('id_conductor') : null);
        $conductor = $idConductor !== null ? Conductor::with(['usuario', 'estadoActual'])->find($idConductor) : null;

        if ($conductor === null) {
            return ResultadoHerramienta::error('SIN_REPARTIDOR', 'Este aviso no tiene un repartidor que leer.', false);
        }

        $estado = $conductor->estadoActual;
        $hace = fn ($fecha) => $fecha !== null ? (int) $fecha->diffInMinutes(now()) : null;

        return ResultadoHerramienta::ok([
            'nombre' => trim("{$conductor->usuario?->nombre} {$conductor->usuario?->apellido_paterno}"),
            'en_linea' => $estado?->estado === 'ONLINE',
            'disponibilidad' => $conductor->disponibilidad,
            'minutos_desde_ultima_senal' => $hace($estado?->ultima_actualizacion),
            'minutos_desde_ultima_ubicacion' => $hace($estado?->ultima_posicion_en),
            'motivo_de_desconexion' => $estado?->motivo_desconexion,
            'envios_en_curso' => Pedido::where('id_conductor', $conductor->id_conductor)
                ->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)
                ->get(['numero_pedido', 'estado'])
                ->map(fn (Pedido $p) => ['folio' => $p->numero_pedido, 'estado' => $p->estado])
                ->all(),
        ]);
    }
}

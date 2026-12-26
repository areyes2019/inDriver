<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas\Eventos;

use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant\AutomaticoBitacora;
use App\Models\Tenant\ConductorMensaje;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoEstado;
use App\Models\Tenant\PedidoModificacion;
use App\Models\Tenant\PedidoNota;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\HerramientaDeEventos;
use App\Services\Agente\Herramientas\HerramientaDeConsulta;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\ModoAutomaticoService;
use App\Support\HoraOperacion;

/**
 * El envío del aviso como lo ve el despacho, leído en este momento (spec tenant/050, §5.8): estado,
 * hace cuánto, sus cambios de estado, las notas recientes, el cambio de ruta, lo que hizo el modo
 * automático (E5-04) y los otros avisos del mismo envío. Sin teléfonos.
 */
class VerEnvioOperativo extends HerramientaDeConsulta implements HerramientaDeEventos
{
    public function __construct(private readonly ModoAutomaticoService $automatico) {}

    public function nombre(): string
    {
        return 'ver_envio_operativo';
    }

    public function descripcion(): string
    {
        return 'Lee en este momento el envío del aviso: estado y hace cuántos minutos, cambios de estado, notas recientes, cambio de ruta, lo que hizo el modo automático y otros avisos del mismo envío.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $pedido = $contexto->aviso?->id_pedido !== null
            ? Pedido::with('conductor.usuario')->find($contexto->aviso->id_pedido)
            : null;

        if ($pedido === null) {
            return ResultadoHerramienta::error('SIN_ENVIO', 'Este aviso no tiene un envío que leer.', false);
        }

        $zona = HoraOperacion::zona();
        $hace = fn ($fecha) => $fecha !== null ? (int) $fecha->diffInMinutes(now()) : null;
        $usuario = $pedido->conductor?->usuario;

        return ResultadoHerramienta::ok([
            'folio' => $pedido->numero_pedido,
            'estado' => $pedido->estado,
            'minutos_en_este_estado' => $hace($pedido->estado_cambiado_en ?? $pedido->updated_at),
            'programado' => $pedido->lo_antes_posible ? null : trim($pedido->fecha_servicio?->toDateString().' '.substr((string) $pedido->hora_desde, 0, 5).'-'.substr((string) $pedido->hora_hasta, 0, 5)),
            'recogida' => $pedido->direccion_recogida,
            'entrega' => $pedido->direccion_entrega,
            'repartidor' => $usuario !== null ? ['id' => $pedido->id_conductor, 'nombre' => trim("{$usuario->nombre} {$usuario->apellido_paterno}")] : null,
            'minutos_desde_publicado' => $hace($pedido->fecha_publicacion),
            'veces_ofrecido' => (int) $pedido->veces_ofertado,
            'cambios_de_estado' => PedidoEstado::where('id_pedido', $pedido->id_pedido)->latest('id_estado')->limit(8)->get()
                ->map(fn (PedidoEstado $e) => ['de' => $e->estado_anterior, 'a' => $e->estado_nuevo, 'hace_min' => $hace($e->created_at)])->reverse()->values()->all(),
            'notas_recientes' => $this->notasRecientes($pedido, $hace),
            'cambio_de_ruta' => ($m = PedidoModificacion::where('id_pedido', $pedido->id_pedido)->latest('id_modificacion')->first()) !== null
                ? ['estado' => $m->estado, 'cierre' => $m->motivo_cierre, 'hace_min' => $hace($m->created_at)] : null,
            'modo_automatico' => [
                'prendido' => $this->automatico->activo(),
                'bitacora' => AutomaticoBitacora::where('id_pedido', $pedido->id_pedido)->latest('id_bitacora')->limit(6)->get()
                    ->map(fn (AutomaticoBitacora $b) => ['accion' => $b->accion, 'detalle' => mb_substr((string) $b->detalle, 0, 200), 'hace_min' => $hace($b->created_at)])->reverse()->values()->all(),
                'cancela_sin_repartidor_a_los_min' => ModoAutomaticoService::MINUTOS_PARA_CANCELAR,
            ],
            'otros_avisos' => AgenteAviso::where('id_pedido', $pedido->id_pedido)->whereKeyNot($contexto->aviso->id_aviso)->latest('id_aviso')->limit(5)->get()
                ->map(fn (AgenteAviso $a) => ['tipo' => $a->tipo, 'estado' => $a->estado])->all(),
            'hora_local' => now($zona)->format('H:i'),
        ], ['Son datos de este momento: si el problema ya no se ve, dilo así en el aviso.']);
    }

    /**
     * Las 5 más recientes, de la más vieja a la más nueva: las notas del cliente y, desde la spec 047
     * v1.12 (§5.8 de la 050), los mensajes del chat único ligados a este envío (RN-MD-50).
     *
     * @return list<array{de: string, texto: string, hace_min: int|null}>
     */
    private function notasRecientes(Pedido $pedido, callable $hace): array
    {
        $notas = $pedido->notas()->reorder()->latest('id_nota')->limit(5)->get()
            ->map(fn (PedidoNota $n) => ['de' => strtolower($n->origen), 'texto' => (string) $n->texto, 'en' => $n->created_at]);

        $mensajes = ConductorMensaje::where('id_pedido', $pedido->id_pedido)->latest('id_mensaje')->limit(5)->get()
            ->map(fn (ConductorMensaje $m) => ['de' => strtolower($m->origen), 'texto' => (string) $m->texto, 'en' => $m->created_at]);

        return $notas->concat($mensajes)
            ->sortBy(fn (array $n) => $n['en']?->getTimestamp() ?? 0)
            ->slice(-5)
            ->map(fn (array $n) => ['de' => $n['de'], 'texto' => mb_substr($n['texto'], 0, 200), 'hace_min' => $hace($n['en'])])
            ->values()
            ->all();
    }
}

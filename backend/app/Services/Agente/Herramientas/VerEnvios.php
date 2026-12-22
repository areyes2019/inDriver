<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\Pedido;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\PedidoEstadoService;
use Illuminate\Support\Collection;

/**
 * Envíos activos y los últimos envíos de quien escribe (spec tenant/050, §5.3: historial y envíos
 * activos). Solo los suyos. Los últimos traen sus puntos ya ubicados para repetir uno ("otro igual")
 * y quién pagó; si sus últimos envíos coinciden en quién paga, se le da como costumbre (E4-02).
 */
class VerEnvios extends HerramientaDeConsulta
{
    public const ULTIMOS = 5;

    /** E4-02: cuántos de sus últimos envíos deben coincidir en quién paga para proponerlo. */
    public const PARA_COSTUMBRE = 2;

    public function __construct(private readonly ResumenDeEnvio $resumen) {}

    public function nombre(): string
    {
        return 'ver_envios';
    }

    public function descripcion(): string
    {
        return 'Envíos de la persona que escribe: los que siguen en curso y sus últimos '.self::ULTIMOS.' envíos, con folio, estado y cuándo. '
            .'Úsala para saber si tiene un envío activo o para repetir uno anterior.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        if ($contexto->cliente === null && $contexto->conversacion === null) {
            return ResultadoHerramienta::sinDatos('La persona que escribe no tiene envíos con la flotilla.');
        }

        $activos = $contexto->pedidos()
            ->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)
            ->latest('id_pedido')
            ->get();

        $ultimos = $contexto->pedidos()
            ->latest('id_pedido')
            ->limit(self::ULTIMOS)
            ->get();

        if ($ultimos->isEmpty()) {
            return ResultadoHerramienta::sinDatos('La persona que escribe no tiene envíos con la flotilla.');
        }

        $costumbre = $this->costumbre($ultimos);

        return ResultadoHerramienta::ok(array_filter([
            'activos' => $activos->map(fn (Pedido $p) => $this->resumen->corto($p))->all(),
            'ultimos' => $ultimos->map(fn (Pedido $p) => $this->conPuntos($p, $contexto))->all(),
            'costumbre' => $costumbre,
        ], fn ($valor) => $valor !== null), array_values(array_filter([
            'Para cancelar o cambiar un envío ya creado, pasa a una persona: el despachador lo hace desde el Panel (T-07).',
            'No prometas tiempos de llegada (C-06).',
            $costumbre !== null ? 'La costumbre es solo una propuesta: pregúntala ("¿lo pagas tú como las otras veces?") y anótala solo si el cliente la confirma.' : null,
            'Si el cliente pide repetir un envío y más de uno encaja, pregunta cuál, diciendo las opciones.',
        ])));
    }

    /**
     * El envío corto con sus puntos ya ubicados y quién pagó.
     *
     * @return array<string, mixed>
     */
    private function conPuntos(Pedido $pedido, ContextoAgente $contexto): array
    {
        $punto = fn (?string $direccion, mixed $lat, mixed $lng) => $lat !== null && $lng !== null && trim((string) $direccion) !== ''
            ? $contexto->registrarPunto((string) $direccion, (float) $lat, (float) $lng, 'envio_anterior')
            : null;

        return [
            ...$this->resumen->corto($pedido),
            'id_recogida' => $punto($pedido->direccion_recogida, $pedido->latitud_recogida, $pedido->longitud_recogida),
            'id_entrega' => $punto($pedido->direccion_entrega, $pedido->latitud_entrega, $pedido->longitud_entrega),
            'paga_el_envio' => $this->paga($pedido),
        ];
    }

    private function paga(Pedido $pedido): ?string
    {
        if ($pedido->modalidad_pago === null) {
            return null;
        }

        return $pedido->remitentePagaEnvio() ? 'el lado de la recogida' : 'el lado de la entrega';
    }

    /**
     * E4-02: si sus últimos envíos no cancelados coinciden en quién paga, eso es su costumbre.
     *
     * @param  Collection<int, Pedido>  $ultimos
     * @return array{paga_el_envio: string, en_sus_ultimos: int}|null
     */
    private function costumbre(Collection $ultimos): ?array
    {
        $pagos = $ultimos->reject(fn (Pedido $p) => $p->estado === 'CANCELADO')
            ->take(self::PARA_COSTUMBRE)
            ->map(fn (Pedido $p) => $this->paga($p));

        if ($pagos->count() < self::PARA_COSTUMBRE || $pagos->contains(null) || $pagos->unique()->count() !== 1) {
            return null;
        }

        return ['paga_el_envio' => (string) $pagos->first(), 'en_sus_ultimos' => $pagos->count()];
    }
}

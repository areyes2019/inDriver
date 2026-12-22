<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\DireccionCliente;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoHerramienta;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Quita una dirección guardada del cliente que está mal o que ya no usa (spec tenant/050, §5.7, E4-05).
 *
 * Solo con el sí del cliente, y el servidor lo asegura en dos pasos: la primera llamada deja la
 * pregunta pendiente; la dirección se borra solo si se vuelve a pedir en un mensaje posterior del
 * cliente. Los envíos anteriores guardan su propia copia de la dirección: borrarla no los cambia.
 */
class QuitarDireccionGuardada implements Herramienta
{
    /** Lo que dura la pregunta pendiente. */
    public const MINUTOS_PARA_CONTESTAR = 120;

    /** La tolerancia al comparar las coordenadas del punto con las de la dirección guardada. */
    private const TOLERANCIA = 0.00001;

    public function nombre(): string
    {
        return 'quitar_direccion_guardada';
    }

    public function descripcion(): string
    {
        return 'Quita de las direcciones guardadas del cliente una que dice que está mal o que ya no usa. La primera vez solo deja '
            .'la pregunta pendiente: pregúntale "¿La quito de tus direcciones guardadas?" y, solo si en su siguiente mensaje dice que sí, '
            .'vuelve a usarla con el mismo id_punto.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id_punto' => ['type' => 'string', 'maxLength' => 10, 'description' => 'El id_punto de la dirección guardada, de <cliente>.'],
            ],
            'required' => ['id_punto'],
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
        if ($contexto->cliente === null || $contexto->conversacion === null) {
            return ResultadoHerramienta::sinDatos('La persona que escribe no tiene direcciones guardadas.');
        }

        $idPunto = trim((string) $entrada['id_punto']);
        $punto = $contexto->punto($idPunto);
        $direccion = $punto !== null && $punto['origen'] === 'direccion_guardada' ? $this->guardada($contexto, $punto['lat'], $punto['lng']) : null;

        if ($direccion === null) {
            return ResultadoHerramienta::error('NO_ES_GUARDADA', "El id_punto {$idPunto} no es una dirección guardada del cliente: usa uno de <cliente>.", true);
        }

        $llave = 'agente:'.tenant()?->getTenantKey().':quitar_direccion:'.$contexto->conversacion->id_conversacion;
        $pendiente = $this->cache()->get($llave);

        if (! is_array($pendiente) || ($pendiente['id_direccion'] ?? null) !== $direccion->id_direccion || ($pendiente['turno'] ?? null) === $contexto->turno) {
            $this->cache()->put($llave, ['id_direccion' => $direccion->id_direccion, 'turno' => $contexto->turno], now()->addMinutes(self::MINUTOS_PARA_CONTESTAR));

            return ResultadoHerramienta::ok(['pendiente_de_confirmar' => true, 'direccion' => $punto['direccion']], [
                'Todavía no se quitó. Pregunta al cliente si la quitas de sus direcciones guardadas y espera su respuesta.',
                'Solo si en su siguiente mensaje dice que sí, vuelve a usar esta herramienta con el mismo id_punto.',
            ]);
        }

        $this->cache()->forget($llave);
        $direccion->delete();

        return ResultadoHerramienta::ok(['quitada' => true, 'direccion' => $punto['direccion']], [
            'Solo se quitó de sus direcciones guardadas: sus envíos anteriores no cambian.',
        ]);
    }

    private function guardada(ContextoAgente $contexto, float $lat, float $lng): ?DireccionCliente
    {
        return $contexto->cliente?->direcciones()
            ->whereBetween('latitud', [$lat - self::TOLERANCIA, $lat + self::TOLERANCIA])
            ->whereBetween('longitud', [$lng - self::TOLERANCIA, $lng + self::TOLERANCIA])
            ->first();
    }

    /** La caché por defecto: con la tenencia iniciada, la fachada a secas pide etiquetas (ver `AgenteLogisticaService`). */
    private function cache(): Repository
    {
        return Cache::store(config('cache.default'));
    }
}

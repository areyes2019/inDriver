<?php

declare(strict_types=1);

namespace App\Services\Agente;

use App\Models\Tenant\Cliente;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappSolicitud;
use App\Support\TelefonoMexicano;
use Illuminate\Database\Eloquent\Builder;

/**
 * Quién pide y dentro de qué flotilla, decidido por el servidor (spec tenant/050, §8 y §5.3).
 *
 * La flotilla es la que tiene inicializada la tenencia; el cliente sale del teléfono de la
 * conversación. El modelo nunca manda identificadores de clientes, conversaciones ni flotillas, y
 * nunca coordenadas: los puntos ubicados se guardan aquí y el modelo solo ve su identificador.
 */
class ContextoAgente
{
    /** @var array<string, array{direccion: string, lat: float, lng: float, origen: string}> */
    private array $puntos = [];

    /** @var array<string, true> */
    private array $llamadasAtendidas = [];

    /** @var array<string, ResultadoHerramienta> */
    private array $consultasHechas = [];

    public function __construct(
        public readonly string $slug,
        public readonly ?string $telefono,
        public readonly ?Cliente $cliente,
        public readonly ?WhatsappConversacion $conversacion,
        public readonly ?string $telefonoFlotilla = null,
    ) {}

    /**
     * Solo lee: a diferencia del bot, no liga el cliente a la conversación.
     */
    public static function paraTelefono(string $telefono, ?string $telefonoFlotilla = null): self
    {
        $diez = TelefonoMexicano::diezDigitos($telefono);

        $conversacion = $diez === null ? null : WhatsappConversacion::where('telefono', 'like', '%'.$diez)
            ->latest('id_conversacion')
            ->first();

        $cliente = $conversacion?->cliente ?? ($diez !== null ? Cliente::porTelefono($diez) : null);

        return new self((string) tenant()?->slug, $diez, $cliente, $conversacion, $telefonoFlotilla);
    }

    /**
     * Los envíos de quien escribe: los de su cliente y los que pidió desde esta conversación. Sin
     * cliente ni conversación no hay ninguno.
     *
     * @return Builder<Pedido>
     */
    public function pedidos(): Builder
    {
        $idCliente = $this->cliente?->id_cliente;
        $idConversacion = $this->conversacion?->id_conversacion;

        return Pedido::query()->where(function (Builder $q) use ($idCliente, $idConversacion) {
            $q->whereRaw('1 = 0');

            if ($idCliente !== null) {
                $q->orWhere('id_cliente', $idCliente);
            }

            if ($idConversacion !== null) {
                $q->orWhereIn('id_pedido', WhatsappSolicitud::where('id_conversacion', $idConversacion)
                    ->whereNotNull('id_pedido')
                    ->select('id_pedido'));
            }
        });
    }

    /** Guarda un punto ubicado por el servidor y devuelve el identificador que verá el modelo. */
    public function registrarPunto(string $direccion, float $lat, float $lng, string $origen): string
    {
        foreach ($this->puntos as $id => $punto) {
            if ($punto['lat'] === $lat && $punto['lng'] === $lng) {
                return $id;
            }
        }

        $id = 'p'.(count($this->puntos) + 1);
        $this->puntos[$id] = ['direccion' => $direccion, 'lat' => $lat, 'lng' => $lng, 'origen' => $origen];

        return $id;
    }

    /**
     * @return array{direccion: string, lat: float, lng: float, origen: string}|null
     */
    public function punto(string $id): ?array
    {
        return $this->puntos[$id] ?? null;
    }

    /** Idempotencia: una misma llamada del modelo (por su id) se atiende una sola vez. */
    public function marcarLlamada(string $idLlamada): bool
    {
        if (isset($this->llamadasAtendidas[$idLlamada])) {
            return false;
        }

        $this->llamadasAtendidas[$idLlamada] = true;

        return true;
    }

    /** La misma consulta con la misma entrada, dentro de la tarea, no vuelve a pagar a Google. */
    public function consultaHecha(string $llave): ?ResultadoHerramienta
    {
        return $this->consultasHechas[$llave] ?? null;
    }

    public function guardarConsulta(string $llave, ResultadoHerramienta $resultado): void
    {
        $this->consultasHechas[$llave] = $resultado;
    }
}

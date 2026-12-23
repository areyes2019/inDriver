<?php

declare(strict_types=1);

namespace App\Services\Agente;

use App\Models\Tenant\AgenteAviso;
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

    /** @var array<int, true> */
    private array $objetivosTocados = [];

    /** Por qué este mensaje lo contesta el bot de siempre, si una herramienta lo decidió (031 RN-177). */
    private ?string $cedidoAlBot = null;

    /**
     * Lo que el servidor le mandaría al cliente además de la respuesta del agente (el resumen con
     * sus botones). En la Fase 2 nadie lo envía: el comando de prueba lo muestra (F2-02).
     *
     * @var list<array{texto: string, botones: array<string, string>}>
     */
    private array $salidas = [];

    /** Distingue este mensaje de los anteriores (E4-05: preguntar y borrar no pasan en el mismo). */
    /** @var array<string, string> */
    private array $botones = [];

    public readonly string $turno;

    /** §5.8: el aviso que se investiga, si la tarea es un evento y no un mensaje. */
    public ?AgenteAviso $aviso = null;

    /**
     * §5.8: lo que el agente deja para el despachador con `dejar_aviso`.
     *
     * @var array{que_pasa: string, que_revise: string, opciones: list<string>}|null
     */
    private ?array $avisoRedactado = null;

    /** Un evento no tiene cliente ni conversación: solo la flotilla y el aviso. */
    public static function paraAviso(AgenteAviso $aviso): self
    {
        $contexto = new self((string) tenant()?->slug, null, null, null);
        $contexto->aviso = $aviso;

        return $contexto;
    }

    /** @param  array{que_pasa: string, que_revise: string, opciones: list<string>}  $aviso */
    public function redactarAviso(array $aviso): void
    {
        $this->avisoRedactado = $aviso;
    }

    /** @return array{que_pasa: string, que_revise: string, opciones: list<string>}|null */
    public function avisoRedactado(): ?array
    {
        return $this->avisoRedactado;
    }

    public function __construct(
        public readonly string $slug,
        public readonly ?string $telefono,
        public readonly ?Cliente $cliente,
        public readonly ?WhatsappConversacion $conversacion,
        public readonly ?string $telefonoFlotilla = null,
    ) {
        $this->turno = bin2hex(random_bytes(8));
    }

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

    /**
     * La hoja abierta de la conversación, como `solicitudVigente` del bot: una sin actividad en sus
     * horas de vida se descarta (031 RN-45). Las de comida, prueba o cotización las sigue atendiendo
     * el bot (T-11) y se devuelven tal cual para que la herramienta las rechace.
     */
    public function hojaAbierta(): ?WhatsappSolicitud
    {
        if ($this->conversacion === null) {
            return null;
        }

        $hoja = WhatsappSolicitud::where('id_conversacion', $this->conversacion->id_conversacion)
            ->whereIn('estado', [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO])
            ->latest('id_solicitud')
            ->first();

        if ($hoja !== null && ! $hoja->esComercial() && ! $hoja->esComida()
            && $hoja->updated_at->lt(now()->subHours($hoja->horasDeVida()))) {
            // E4-03: sin tocar updated_at, que sigue diciendo su último movimiento.
            WhatsappSolicitud::withoutTimestamps(fn () => $hoja->update(['estado' => WhatsappSolicitud::DESCARTADA]));

            return null;
        }

        return $hoja;
    }

    /** spec tenant/044, RN-09 de las asunciones: el teléfono con el que se cuentan las promociones. */
    public function telefonoDePromociones(): string
    {
        return TelefonoMexicano::e164((string) $this->conversacion?->telefono) ?? 'wa:'.$this->conversacion?->usuario_whatsapp;
    }

    /**
     * @param  array<string, string>  $botones
     */
    public function agregarSalida(string $texto, array $botones = []): void
    {
        $this->salidas[] = ['texto' => $texto, 'botones' => $botones];
    }

    /**
     * @return list<array{texto: string, botones: array<string, string>}>
     */
    public function salidas(): array
    {
        return $this->salidas;
    }

    /**
     * §5.9, E6-06: los botones que el agente pone en su respuesta (id => título). Los últimos mandan.
     *
     * @param  array<string, string>  $botones
     */
    public function ofrecerBotones(array $botones): void
    {
        $this->botones = $botones;
    }

    /**
     * @return array<string, string>
     */
    public function botones(): array
    {
        return $this->botones;
    }

    /** Guarda un punto ubicado por el servidor y devuelve el identificador que verá el modelo. */
    public function registrarPunto(string $direccion, float $lat, float $lng, string $origen): string
    {
        foreach ($this->puntos as $id => $punto) {
            if ($punto['lat'] === $lat && $punto['lng'] === $lng) {
                return $id;
            }
        }

        $id = 'p'.(max([0, ...array_map(fn (string $k) => (int) substr($k, 1), array_keys($this->puntos))]) + 1);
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

    /**
     * Todos los puntos de la tarea, para guardarlos con los objetivos (§5.6, E3-01).
     *
     * @return array<string, array{direccion: string, lat: float, lng: float, origen: string}>
     */
    public function puntos(): array
    {
        return $this->puntos;
    }

    /**
     * Los puntos que el servidor ubicó en mensajes anteriores: el modelo los sigue viendo con el mismo
     * identificador. Solo se aceptan con sus cuatro datos.
     *
     * @param  array<string, mixed>  $puntos
     */
    public function restaurarPuntos(array $puntos): void
    {
        foreach ($puntos as $id => $punto) {
            if (is_string($id) && preg_match('/^p\d+$/', $id) === 1 && is_array($punto)
                && isset($punto['direccion'], $punto['lat'], $punto['lng'], $punto['origen'])) {
                $this->puntos[$id] = [
                    'direccion' => (string) $punto['direccion'],
                    'lat' => (float) $punto['lat'],
                    'lng' => (float) $punto['lng'],
                    'origen' => (string) $punto['origen'],
                ];
            }
        }
    }

    public function cederAlBot(string $motivo): void
    {
        $this->cedidoAlBot = $motivo;
    }

    public function cedidoAlBot(): ?string
    {
        return $this->cedidoAlBot;
    }

    public function marcarObjetivo(int $idObjetivo): void
    {
        $this->objetivosTocados[$idObjetivo] = true;
    }

    /**
     * @return list<int>
     */
    public function objetivosTocados(): array
    {
        return array_keys($this->objetivosTocados);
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

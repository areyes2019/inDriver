<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Tenant as TenantModel;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\WhatsappNumero;
use App\Services\ModificacionRuta\ModificacionRutaService;
use App\Services\Whatsapp\AudiosWhatsapp;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\DetectorRespuestaAutomatica;
use App\Services\Whatsapp\FrasesBot;
use App\Services\Whatsapp\RespuestaBot;
use App\Services\Whatsapp\WhatsappClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Atiende un mensaje recibido (spec tenant/031). Desde la etapa 6 lleva la conversación con la que
 * el cliente arma, confirma y crea su envío (`ConversacionWhatsappService`).
 *
 * Va en su propia cola para que una respuesta lenta no retrase `ExpirarOfertaPedido`.
 */
class ProcesarMensajeWhatsapp implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const COLA = 'whatsapp';

    /** Fuera de esta ventana, Meta solo admite plantillas (RN-27). */
    private const VENTANA_HORAS = 24;

    /** spec tenant/031 v1.21, RN-187: una sola despedida a las respuestas automáticas en este tiempo. */
    private const HORAS_ENTRE_DESPEDIDAS = 24;

    public int $tries = 3;

    /**
     * La IA (hasta ~30 s con su reintento), dos geocodificaciones, la ruta y, desde la spec 031 v1.10
     * (D33), un audio que Gemini pasa a texto (hasta 20 s) caben aquí. Va junto con `--timeout` del
     * worker en `routes/console.php`, y `retry_after` de la cola es mayor.
     */
    public int $timeout = 120;

    /** @var array<int, int> */
    public array $backoff = [10, 30];

    /** T-12: lo más que espera un mensaje a que termine el anterior; con lo que tarda el suyo cabe en `$timeout`. */
    private const SEGUNDOS_DE_ESPERA = 45;

    /**
     * @param  bool  $retomar  spec tenant/031 v1.9, RN-137 y RN-138: el bot vuelve tras una pausa y
     *                         contesta lo que llegó mientras tanto, aunque ya esté marcado como atendido.
     */
    public function __construct(
        private readonly TenantModel $tenant,
        private readonly int $idNumero,
        private readonly int $idMensaje,
        private readonly bool $retomar = false,
    ) {
        $this->onQueue(self::COLA);
    }

    public function handle(WhatsappClient $cliente, ConversacionWhatsappService $conversacion): void
    {
        // Mismo cuidado que `ExpirarOfertaPedido`: con `sync` corre dentro de la petición que ya abrió
        // el tenant, y cerrarlo aquí le cortaría el piso.
        $yaInicializado = tenancy()->initialized && tenancy()->tenant?->getTenantKey() === $this->tenant->getTenantKey();

        if (! $yaInicializado) {
            tenancy()->initialize($this->tenant);
        }

        try {
            $this->conCandado(fn () => $this->atender($cliente, $conversacion));
        } finally {
            if (! $yaInicializado) {
                tenancy()->end();
            }
        }
    }

    /**
     * spec tenant/050, T-12: con el agente de logística encendido, dos mensajes seguidos del mismo
     * cliente se atienden uno tras otro. Si el candado no se libera a tiempo, el job se reintenta.
     * Apagado, todo sigue como antes.
     */
    private function conCandado(callable $atender): void
    {
        if (! ConfiguracionTenant::agenteLogistica()) {
            $atender();

            return;
        }

        $idConversacion = WhatsappMensaje::whereKey($this->idMensaje)->value('id_conversacion');

        // La caché por defecto y no la fachada a secas: con la tenencia iniciada, esa pide etiquetas.
        Cache::store(config('cache.default'))
            ->lock('whatsapp:conversacion:'.$this->tenant->getTenantKey().':'.$idConversacion, $this->timeout + self::SEGUNDOS_DE_ESPERA)
            ->block(self::SEGUNDOS_DE_ESPERA, $atender);
    }

    public function failed(\Throwable $e): void
    {
        Log::error('WhatsApp: no se pudo responder un mensaje.', [
            'id_tenant' => $this->tenant->getTenantKey(),
            'id_mensaje' => $this->idMensaje,
            'error' => $e->getMessage(),
        ]);
    }

    private function atender(WhatsappClient $cliente, ConversacionWhatsappService $conversacion): void
    {
        $mensaje = WhatsappMensaje::with('conversacion')->find($this->idMensaje);
        $numero = WhatsappNumero::find($this->idNumero);

        // `respondido_en` evita contestar dos veces si un reintento llega después de un envío correcto.
        // Al retomar (RN-137, RN-138) cuenta, en cambio, que nadie haya contestado después.
        if ($mensaje === null || $numero === null
            || ($this->retomar ? $this->yaSeContesto($mensaje) : $mensaje->respondido_en !== null)) {
            return;
        }

        // Meta reintenta hasta 7 días: un mensaje que llegó tarde ya no se puede contestar con texto.
        if ($mensaje->enviado_en->lt(now()->subHours(self::VENTANA_HORAS))) {
            Log::info('WhatsApp: mensaje fuera de la ventana de 24 horas, no se responde.', ['id_mensaje' => $mensaje->id_mensaje]);

            return;
        }

        // spec tenant/031 v1.21, RN-192: la respuesta automática de un negocio se aparta antes que todo.
        $detector = app(DetectorRespuestaAutomatica::class);
        $esAutomatico = $detector->revisar($mensaje);

        // spec tenant/046, RN-38 y RN-39: los botones de un cambio de ruta no pasan por el bot, y con
        // una solicitud esperando a este teléfono el texto libre no cuenta como respuesta.
        if (! $esAutomatico && $this->atenderCambioDeRuta($cliente, $numero, $mensaje)) {
            return;
        }

        // RN-34: si el cliente ya escribió algo más que sigue sin respuesta, ese job contesta todo
        // junto con la conversación completa. Este no envía nada ni marca su mensaje: lo marca el
        // job que de verdad lo lee, para que no quede fuera de `pendientes()`.
        if ($this->hayMensajeMasNuevoSinResponder($mensaje)) {
            return;
        }

        // RN-189: cada mensaje se revisa por separado; si hay uno de una persona, se contesta solo ese.
        $leidos = $this->pendientes($mensaje);

        $leidos->each(function (WhatsappMensaje $m) use ($detector): void {
            $detector->revisar($m);
        });

        if ($this->sinAutomaticos($leidos)->isEmpty()) {
            $this->atenderRespuestaAutomatica($cliente, $numero, $mensaje, $leidos);

            return;
        }

        // Los tres puntitos mientras la IA piensa. Con una persona atendiendo (RN-58) no, porque
        // el bot no va a contestar.
        if (! $mensaje->conversacion->botPausado()) {
            $cliente->mostrarEscribiendo($numero, $mensaje->wamid);
        }

        // spec tenant/031 v1.10, D33: los audios se pasan a texto antes de que el bot lea la
        // conversación; también con una persona atendiendo, para que lo lea en el Panel (RN-147).
        app(AudiosWhatsapp::class)->preparar($this->sinAutomaticos($leidos), $numero);

        $pendientes = $this->sinAutomaticos($this->pendientes($mensaje));
        $respuesta = $conversacion->atender($mensaje->conversacion, $pendientes, $this->tenant->telefono);

        // RN-58: una persona atiende; el mensaje queda en la bandeja y el bot no contesta.
        if ($respuesta === null) {
            $mensaje->update(['respondido_en' => now()]);

            // spec tenant/031 v1.9, RN-138: si en 10 minutos ninguna persona contesta, el bot retoma.
            if ($mensaje->conversacion->botPausado()) {
                RetomarBotWhatsapp::dispatch($this->tenant, $this->idNumero, $mensaje->id_mensaje)
                    ->delay(now()->addMinutes(RetomarBotWhatsapp::MINUTOS));
            }

            return;
        }

        // spec tenant/031 v1.9, RN-101 y RN-140: el saludo (y el aviso) salen antes, cada uno en su mensaje.
        foreach ($respuesta->previos as $previo) {
            $wamidPrevio = $cliente->enviarTexto($numero, $mensaje->conversacion, $previo);

            WhatsappMensaje::create([
                'id_conversacion' => $mensaje->id_conversacion,
                'wamid' => $wamidPrevio,
                'direccion' => WhatsappMensaje::SALIENTE,
                'tipo' => 'text',
                'texto' => $previo,
                'enviado_en' => now(),
            ]);
        }

        $wamid = match (true) {
            count($respuesta->botones) > WhatsappClient::MAX_BOTONES => $cliente->enviarLista($numero, $mensaje->conversacion, $respuesta->texto, $respuesta->botones),
            $respuesta->botones !== [] => $cliente->enviarBotones($numero, $mensaje->conversacion, $respuesta->texto, $respuesta->botones),
            $respuesta->enlace !== null => $cliente->enviarEnlace($numero, $mensaje->conversacion, $respuesta->texto, RespuestaBot::TITULO_ENLACE, $respuesta->enlace),
            default => $cliente->enviarTexto($numero, $mensaje->conversacion, $respuesta->texto),
        };

        // Todo lo que se leyó queda contestado, no solo el mensaje de este job.
        WhatsappMensaje::whereIn('id_mensaje', $leidos->pluck('id_mensaje'))
            ->update(['respondido_en' => now()]);

        WhatsappMensaje::create([
            'id_conversacion' => $mensaje->id_conversacion,
            'wamid' => $wamid,
            'direccion' => WhatsappMensaje::SALIENTE,
            'tipo' => $respuesta->botones === [] && $respuesta->enlace === null ? 'text' : 'interactive',
            'texto' => $respuesta->texto,
            'enviado_en' => now(),
        ]);
    }

    /**
     * spec tenant/031 v1.21, RN-186, RN-187 y RN-193: solo una despedida, una vez cada 24 horas, para
     * que los dos sistemas no se contesten sin fin. Con una persona atendiendo, o al retomar después de
     * una pausa, ni eso. No toca la hoja, el cliente ni el envío (RN-190).
     *
     * @param  Collection<int, WhatsappMensaje>  $leidos
     */
    private function atenderRespuestaAutomatica(WhatsappClient $cliente, WhatsappNumero $numero, WhatsappMensaje $mensaje, Collection $leidos): void
    {
        $yaSeDespidio = WhatsappMensaje::where('id_conversacion', $mensaje->id_conversacion)
            ->where('direccion', WhatsappMensaje::SALIENTE)
            ->where('automatico', true)
            ->where('enviado_en', '>=', now()->subHours(self::HORAS_ENTRE_DESPEDIDAS))
            ->exists();
        $wamid = null;
        $texto = '';

        if (! $yaSeDespidio && ! $this->retomar && ! $mensaje->conversacion->botPausado()) {
            $texto = app(FrasesBot::class)->decir('despedida_automatica');
            $wamid = $cliente->enviarTexto($numero, $mensaje->conversacion, $texto);
        }

        WhatsappMensaje::whereIn('id_mensaje', $leidos->pluck('id_mensaje'))->update(['respondido_en' => now()]);

        if ($wamid !== null) {
            WhatsappMensaje::create([
                'id_conversacion' => $mensaje->id_conversacion,
                'wamid' => $wamid,
                'direccion' => WhatsappMensaje::SALIENTE,
                'tipo' => 'text',
                'texto' => $texto,
                'automatico' => true,
                'enviado_en' => now(),
            ]);
        }
    }

    /**
     * @param  Collection<int, WhatsappMensaje>  $mensajes
     * @return Collection<int, WhatsappMensaje>
     */
    private function sinAutomaticos(Collection $mensajes): Collection
    {
        return $mensajes->reject(fn (WhatsappMensaje $m) => $m->automatico === true)->values();
    }

    /**
     * Contesta lo que toca a un cambio de ruta. Devuelve si lo atendió; si no, sigue el bot.
     */
    private function atenderCambioDeRuta(WhatsappClient $cliente, WhatsappNumero $numero, WhatsappMensaje $mensaje): bool
    {
        $modificaciones = app(ModificacionRutaService::class);
        $telefono = $mensaje->conversacion->telefono;

        if ($modificaciones->esRespuesta($mensaje->boton)) {
            $texto = $modificaciones->responder((string) $mensaje->boton, $telefono, $mensaje->wamid);
        } elseif ($mensaje->boton === null && ! $mensaje->conversacion->botPausado()) {
            $texto = $modificaciones->textoSinBoton($telefono);
        } else {
            $texto = null;
        }

        if ($texto === null) {
            return false;
        }

        // Se marca antes de enviar: el botón ya se procesó, y un reintento contestaría "ya no está
        // vigente" sobre un cambio que sí se aplicó.
        $mensaje->update(['respondido_en' => now()]);
        $wamid = $cliente->enviarTexto($numero, $mensaje->conversacion, $texto);

        WhatsappMensaje::create([
            'id_conversacion' => $mensaje->id_conversacion,
            'wamid' => $wamid,
            'direccion' => WhatsappMensaje::SALIENTE,
            'tipo' => 'text',
            'texto' => $texto,
            'enviado_en' => now(),
        ]);

        return true;
    }

    /**
     * RN-34: lo que el cliente mandó desde la última respuesta anterior a este mensaje y que nadie
     * ha leído todavía, más este mensaje.
     *
     * El límite es la última respuesta *anterior* y no la última a secas: si el cliente escribe dos
     * mensajes seguidos y el primero se contesta cuando el segundo ya llegó, esa respuesta es más
     * nueva que el segundo y lo dejaría fuera sin que nadie lo leyera.
     *
     * @return Collection<int, WhatsappMensaje>
     */
    private function pendientes(WhatsappMensaje $mensaje): Collection
    {
        // Un aviso de estado (etapa 7a) no contesta lo que el cliente escribió.
        $ultimaRespuesta = WhatsappMensaje::where('id_conversacion', $mensaje->id_conversacion)
            ->where('direccion', WhatsappMensaje::SALIENTE)
            ->where('tipo', '!=', WhatsappMensaje::TIPO_AVISO)
            ->where('id_mensaje', '<', $mensaje->id_mensaje)
            ->max('id_mensaje') ?? 0;

        // El propio mensaje siempre cuenta: al retomar (RN-137, RN-138) ya viene marcado.
        return WhatsappMensaje::where('id_conversacion', $mensaje->id_conversacion)
            ->where('direccion', WhatsappMensaje::ENTRANTE)
            ->where('id_mensaje', '>', $ultimaRespuesta)
            ->where('id_mensaje', '<=', $mensaje->id_mensaje)
            ->where(fn ($q) => $q->whereNull('respondido_en')->orWhere('id_mensaje', $mensaje->id_mensaje))
            ->orderBy('id_mensaje')
            ->get();
    }

    /** RN-137 y RN-138: después de este mensaje ya salió una respuesta (de una persona o del bot). */
    private function yaSeContesto(WhatsappMensaje $mensaje): bool
    {
        return WhatsappMensaje::where('id_conversacion', $mensaje->id_conversacion)
            ->where('direccion', WhatsappMensaje::SALIENTE)
            ->where('tipo', '!=', WhatsappMensaje::TIPO_AVISO)
            ->where('id_mensaje', '>', $mensaje->id_mensaje)
            ->exists();
    }

    private function hayMensajeMasNuevoSinResponder(WhatsappMensaje $mensaje): bool
    {
        return WhatsappMensaje::where('id_conversacion', $mensaje->id_conversacion)
            ->where('direccion', WhatsappMensaje::ENTRANTE)
            ->where('id_mensaje', '>', $mensaje->id_mensaje)
            ->whereNull('respondido_en')
            ->exists();
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Agente;

use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Services\Agente\Herramientas\HerramientaDeHoja;
use App\Services\Agente\Herramientas\VerCliente;
use App\Services\Agente\Herramientas\VerEnvios;
use App\Services\Whatsapp\HojaEnvioService;
use App\Services\Whatsapp\RespuestaBot;
use App\Support\TelefonoMexicano;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * El orquestador del agente de logística (spec tenant/050, §6.3, §7 y §5.6).
 *
 * Por cada mensaje de texto libre que le pasa el enrutador del bot: observa (el mensaje y el
 * historial de la visita, C-04), recupera el contexto (el cliente, la hoja y los objetivos abiertos,
 * E3-01), deja que el ciclo investigue, planee y use las herramientas permitidas, revisa la respuesta
 * con los filtros y guarda la traza. No espera a nadie: lo pendiente queda en los objetivos y se
 * retoma cuando el cliente vuelve a escribir (E3-02).
 *
 * Devuelve `null` cuando no debe o no pudo contestar; entonces el bot de siempre atiende el mismo
 * mensaje (T-08): nunca silencio ni doble respuesta.
 */
class AgenteLogisticaService
{
    /** §7.2: 3 fallas de la API en 5 minutos pausan el agente 15 minutos. */
    public const FALLAS_PARA_PAUSA = 3;

    public const MINUTOS_DE_FALLAS = 5;

    public const MINUTOS_DE_PAUSA = 15;

    /** C-04: los mensajes de la visita que ve el agente. */
    public const MENSAJES_DE_HISTORIAL = 20;

    public const HORAS_DE_HISTORIAL = 24;

    /** §6.3, paso 5, y §5.9, E6-05: hasta ~800 al explicar; más de esto pasa al bot de siempre. */
    public const MAX_CARACTERES = 1000;

    /** Las etiquetas del contexto que nunca deben salir al cliente. */
    private const ETIQUETAS = ['ahora', 'historial', 'cliente', 'envios', 'hoja', 'objetivos', 'pendiente_anterior', 'platicas_anteriores', 'puntos_ubicados', 'mensaje'];

    public function __construct(
        private readonly CicloAgente $ciclo,
        private readonly ObjetivosAgente $objetivos,
        private readonly HojaEnvioService $hojas,
        private readonly VerCliente $verCliente,
        private readonly VerEnvios $verEnvios,
        private readonly InstruccionesAgente $instrucciones,
    ) {}

    /**
     * Por qué el agente no atiende ahora (§7.2), o `null` si puede. El interruptor lo revisa el
     * enrutador antes de llamar.
     */
    public function motivoParaNoAtender(): ?string
    {
        if ($this->cache()->has($this->llave('pausa'))) {
            return 'pausa_api';
        }

        if (AgenteEjecucion::gastoDeHoy() >= ConfiguracionTenant::agenteTopeUsdDia()) {
            return 'tope_del_dia';
        }

        return null;
    }

    /**
     * @param  Collection<int, WhatsappMensaje>  $pendientes  Lo que el cliente mandó desde la última respuesta.
     */
    public function atender(WhatsappConversacion $conversacion, ?Cliente $cliente, string $texto, ?string $telefonoFlotilla, Collection $pendientes): ?RespuestaBot
    {
        $idMensaje = $pendientes->last()?->id_mensaje;
        $motivo = $this->motivoParaNoAtender();

        if ($motivo !== null) {
            $this->anotarUnaVezAlDia($conversacion, $idMensaje, $motivo);

            return null;
        }

        $contexto = new ContextoAgente(
            (string) tenant()?->slug,
            TelefonoMexicano::diezDigitos((string) $conversacion->telefono),
            $cliente,
            $conversacion,
            $telefonoFlotilla,
        );

        try {
            $abiertos = $this->objetivos->abiertos($contexto);
            $this->objetivos->restaurarPuntos($contexto, $abiertos);
            $situacion = $this->situacion($conversacion, $contexto, $abiertos, $pendientes);
            // §5.9: la identidad común con el papel con el cliente, en la versión que atiende hoy.
            $instrucciones = $this->instrucciones->armar(InstruccionesAgente::CLIENTE);
            $resultado = $this->ciclo->atender($texto, $contexto, PoliticaAutonomia::conversacion(), [], $situacion, $instrucciones['texto']);
        } catch (Throwable $e) {
            Log::error('Agente: falla inesperada; contesta el bot de siempre.', ['error' => $e->getMessage()]);
            $this->anotar($conversacion, $idMensaje, AgenteEjecucion::RESPALDO, 'excepcion', [], null);

            return null;
        }

        if ($resultado->final === ResultadoCiclo::FALLA_API) {
            $this->contarFallaDeApi();
        } else {
            $this->cache()->forget($this->llave('fallas'));
        }

        $respuesta = $resultado->usable() ? $this->filtrar((string) $resultado->respuesta) : null;
        $final = match (true) {
            ! $resultado->usable() => $resultado->final,
            $respuesta === null => 'filtro_salida',
            default => null,
        };

        $this->objetivos->guardarPuntos($contexto);

        if ($final !== null) {
            $this->anotar($conversacion, $idMensaje, AgenteEjecucion::RESPALDO, $final, $this->pasos($resultado, $contexto, $instrucciones['partes']), $resultado);

            return null;
        }

        $this->anotar($conversacion, $idMensaje, AgenteEjecucion::RESPONDIO, null, $this->pasos($resultado, $contexto, $instrucciones['partes']), $resultado);

        return $this->respuesta((string) $respuesta, $contexto->salidas(), $contexto->botones());
    }

    /**
     * §6.3, paso 6: si el servidor armó un mensaje (el resumen con sus botones), sale ese, y lo del
     * agente va antes como frase breve. Los botones del agente (E6-06) solo salen sin resumen: los del
     * sistema mandan.
     *
     * @param  list<array{texto: string, botones: array<string, string>}>  $salidas
     * @param  array<string, string>  $botones
     */
    private function respuesta(string $texto, array $salidas, array $botones = []): RespuestaBot
    {
        if ($salidas === []) {
            return new RespuestaBot($texto, $botones);
        }

        $ultima = array_pop($salidas);

        return new RespuestaBot($ultima['texto'], $ultima['botones'], null, [$texto, ...array_column($salidas, 'texto')]);
    }

    /**
     * §6.3, paso 5: sin "usted", sin etiquetas internas y hasta 1,000 caracteres (E6-05). Las cifras ya las
     * revisó el ciclo (T-06). `null` si no pasa.
     */
    private function filtrar(string $respuesta): ?string
    {
        $respuesta = trim($respuesta);
        $etiquetas = '/<\/?('.implode('|', self::ETIQUETAS).')\b[^>]*>/iu';

        if ($respuesta === ''
            || mb_strlen($respuesta) > self::MAX_CARACTERES
            || preg_match('/\busted(es)?\b/iu', $respuesta) === 1
            || preg_match($etiquetas, $respuesta) === 1) {
            return null;
        }

        return $respuesta;
    }

    /**
     * Los bloques que el servidor pone antes del mensaje (§6.3, paso 1).
     *
     * @param  Collection<int, AgenteObjetivo>  $abiertos
     * @param  Collection<int, WhatsappMensaje>  $pendientes
     */
    private function situacion(WhatsappConversacion $conversacion, ContextoAgente $contexto, Collection $abiertos, Collection $pendientes): string
    {
        $bloques = [];
        $historial = $this->historial($conversacion, $pendientes);

        if ($historial !== '') {
            $bloques[] = "<historial>\n{$historial}\n</historial>";
        }

        // Las mismas consultas de ver_cliente y ver_envios, hechas por el servidor en cada mensaje: así el
        // modelo no gasta una vuelta en pedirlas (y las direcciones guardadas ya traen su id_punto).
        $bloques[] = '<cliente>'.($contexto->cliente !== null
            ? 'registrado, se llama '.$contexto->cliente->nombre.'. '.json_encode($this->verCliente->ejecutar([], $contexto)->datos['direcciones'] ?? [], JSON_UNESCAPED_UNICODE)
            : 'no registrado').'</cliente>';
        $envios = $this->verEnvios->ejecutar([], $contexto);
        $bloques[] = '<envios>'.($envios->estado === ResultadoHerramienta::OK ? json_encode($envios->datos, JSON_UNESCAPED_UNICODE) : 'ninguno').'</envios>';

        $hoja = $contexto->hojaAbierta();

        if ($hoja !== null && ! $hoja->esComida() && ! $hoja->esComercial()) {
            $faltan = array_map(fn (string $dato) => HerramientaDeHoja::FALTANTES[$dato] ?? $dato, $this->hojas->faltantes($hoja, $contexto->cliente));
            $bloques[] = '<hoja>'.json_encode(['anotado' => HerramientaDeHoja::vista($hoja), 'faltan' => $faltan], JSON_UNESCAPED_UNICODE).'</hoja>';
        }

        $vistas = $abiertos->map(fn ($objetivo) => $this->objetivos->vista($objetivo, $contexto))->all();
        $bloques[] = '<objetivos>'.($vistas === [] ? 'ninguno abierto' : json_encode($vistas, JSON_UNESCAPED_UNICODE)).'</objetivos>';

        // E4-03: el envío que dejó a medias, para preguntarle si lo siguen.
        $pausado = $hoja === null ? $this->objetivos->pausado($contexto) : null;

        if ($pausado !== null && $pausado->hoja !== null) {
            $bloques[] = '<pendiente_anterior>'.json_encode([
                'id_objetivo' => $pausado->id_objetivo,
                'dejado' => $pausado->hoja->updated_at->diffForHumans(),
                'anotado' => HerramientaDeHoja::vista($pausado->hoja),
            ], JSON_UNESCAPED_UNICODE).'</pendiente_anterior>';
        }

        // E4-04: cómo terminaron sus últimas pláticas, sin IA.
        $platicas = $this->objetivos->platicasAnteriores($contexto);

        if ($platicas !== []) {
            $bloques[] = "<platicas_anteriores>\n".implode("\n", $platicas)."\n</platicas_anteriores>";
        }

        if ($contexto->puntos() !== []) {
            $bloques[] = '<puntos_ubicados>'.json_encode(array_map(fn (array $p) => $p['direccion'], $contexto->puntos()), JSON_UNESCAPED_UNICODE).'</puntos_ubicados>';
        }

        return implode("\n", $bloques);
    }

    /**
     * C-04: los mensajes anteriores de la visita, hasta 20 y de las últimas 24 horas, sin los que
     * llegaron en este turno (van en `<mensaje>`).
     *
     * @param  Collection<int, WhatsappMensaje>  $pendientes
     */
    private function historial(WhatsappConversacion $conversacion, Collection $pendientes): string
    {
        // Lo pendiente va aparte, en <mensaje>. Una respuesta que salió después de un pendiente sí
        // entra: el cliente escribió dos veces seguidas y el primero ya se contestó.
        $ultimo = $pendientes->max('id_mensaje');

        $mensajes = $conversacion->mensajes()
            ->where('created_at', '>=', now()->subHours(self::HORAS_DE_HISTORIAL))
            ->whereNotIn('id_mensaje', $pendientes->pluck('id_mensaje'))
            ->when($ultimo !== null, fn ($q) => $q->where(fn ($q) => $q->where('id_mensaje', '<', $ultimo)->orWhere('direccion', WhatsappMensaje::SALIENTE)))
            ->whereNotNull('texto')
            // spec 031 v1.21, RN-191.
            ->sinAutomaticos()
            ->latest('id_mensaje')
            ->limit(self::MENSAJES_DE_HISTORIAL)
            ->get()
            ->reverse();

        return $mensajes->map(function (WhatsappMensaje $m) {
            $quien = match (true) {
                $m->direccion === WhatsappMensaje::ENTRANTE => 'Cliente',
                $m->tipo === WhatsappMensaje::TIPO_AVISO => 'Aviso del sistema',
                $m->id_usuario !== null => 'Despachador',
                default => 'Asistente',
            };

            return $quien.': '.mb_substr(trim((string) $m->texto), 0, 300);
        })->filter(fn (string $linea) => ! str_ends_with($linea, ': '))->implode("\n");
    }

    /**
     * Lo que queda en la traza: las herramientas con su entrada, estado y código, y los objetivos
     * tocados. Nunca el razonamiento del modelo.
     *
     * @return array<string, mixed>
     */
    private function pasos(ResultadoCiclo $resultado, ContextoAgente $contexto, string $instrucciones): array
    {
        return [
            'herramientas' => array_map(fn (EjecucionHerramienta $e) => array_filter([
                'herramienta' => $e->herramienta,
                'entrada' => $e->entrada === [] ? null : $e->entrada,
                'estado' => $e->resultado->estado,
                'codigo' => $e->resultado->errores[0]['codigo'] ?? null,
                'ms' => $e->milisegundos,
                'de_memoria' => $e->deMemoria ?: null,
            ], fn ($v) => $v !== null), $resultado->ejecuciones),
            'objetivos' => $contexto->objetivosTocados(),
            'vueltas' => $resultado->vueltas,
            'salidas' => count($contexto->salidas()),
            'cifras_sin_respaldo' => $resultado->cifrasInventadas ?: null,
            'botones' => $contexto->botones() === [] ? null : array_values($contexto->botones()),
            'instrucciones' => $instrucciones,
        ];
    }

    /**
     * @param  array<string, mixed>  $pasos
     */
    private function anotar(WhatsappConversacion $conversacion, ?int $idMensaje, string $resultado, ?string $detalle, array $pasos, ?ResultadoCiclo $ciclo): void
    {
        AgenteEjecucion::create([
            'id_conversacion' => $conversacion->id_conversacion,
            'id_mensaje' => $idMensaje,
            'origen' => 'whatsapp',
            'modelo' => (string) config('services.anthropic.modelo_agente'),
            'resultado' => $resultado,
            'detalle' => $detalle !== null ? mb_substr($detalle, 0, 255) : null,
            'pasos' => $pasos === [] ? null : $pasos,
            'tokens_entrada' => $ciclo?->tokens['entrada'] ?? 0,
            'tokens_cache' => ($ciclo?->tokens['cache_leida'] ?? 0) + ($ciclo?->tokens['cache_escrita'] ?? 0),
            'tokens_salida' => $ciclo?->tokens['salida'] ?? 0,
            'costo_usd' => $ciclo?->costoUsd() ?? 0,
            'ms' => $ciclo?->milisegundos ?? 0,
        ]);
    }

    /** §7.2: el tope del día y la pausa se anotan una vez por día, no en cada mensaje. */
    private function anotarUnaVezAlDia(WhatsappConversacion $conversacion, ?int $idMensaje, string $motivo): void
    {
        if ($this->cache()->add($this->llave('anotado:'.$motivo.':'.now()->toDateString()), true, now()->addDay())) {
            $this->anotar($conversacion, $idMensaje, AgenteEjecucion::RESPALDO, $motivo, [], null);
        }
    }

    private function contarFallaDeApi(): void
    {
        $limite = now()->subMinutes(self::MINUTOS_DE_FALLAS)->getTimestamp();
        $fallas = array_values(array_filter((array) $this->cache()->get($this->llave('fallas'), []), fn ($t) => (int) $t > $limite));
        $fallas[] = now()->getTimestamp();

        if (count($fallas) >= self::FALLAS_PARA_PAUSA) {
            $this->cache()->put($this->llave('pausa'), true, now()->addMinutes(self::MINUTOS_DE_PAUSA));
            Log::warning('Agente: pausa por fallas de la API.', ['minutos' => self::MINUTOS_DE_PAUSA]);
            $fallas = [];
        }

        $this->cache()->put($this->llave('fallas'), $fallas, now()->addMinutes(self::MINUTOS_DE_FALLAS));
    }

    /**
     * La caché por defecto y no la fachada a secas: con la tenencia iniciada, esa pide etiquetas que
     * la caché de base de datos no tiene (ver `FcmSender`). Las llaves ya llevan la flotilla.
     */
    private function cache(): Repository
    {
        return Cache::store(config('cache.default'));
    }

    private function llave(string $que): string
    {
        return 'agente:'.tenant()?->getTenantKey().':'.$que;
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\AgenteEjecucionResource;
use App\Http\Resources\Tenant\WhatsappConversacionResource;
use App\Http\Resources\Tenant\WhatsappMensajeResource;
use App\Jobs\ProcesarMensajeWhatsapp;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\WhatsappAviso;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Models\WhatsappNumero;
use App\Services\Whatsapp\ArchivosWhatsapp;
use App\Services\Whatsapp\WhatsappClient;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * La bandeja de conversaciones de WhatsApp del Panel (spec tenant/031, etapa 7b, RN-54 a RN-60).
 */
class WhatsappBandejaController extends Controller
{
    /** Lo que cabe en la lista; las conversaciones más viejas no se atienden desde aquí. */
    private const LIMITE_LISTA = 50;

    /** El historial que se pinta al abrir una conversación. */
    private const LIMITE_MENSAJES = 200;

    /**
     * RN-55: primero la que tuvo movimiento más reciente, de quien sea. spec tenant/047, D-41 y
     * spec 031, RN-91: `pestana` separa Activos (ventana abierta), En espera (piden una persona) y
     * Cerradas (ventana vencida); "En espera" gana a "Activos". Sin `pestana` vienen todas. El `meta`
     * trae cuántas hay en cada pestaña.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $pestana = $request->validate([
            'pestana' => ['nullable', Rule::in(['activos', 'espera', 'cerradas'])],
        ])['pestana'] ?? null;

        $conversaciones = $this->dePestana($pestana)
            ->with(['cliente', 'ultimoMensaje'])
            ->withMax(['mensajes as ultima_entrada' => fn (Builder $q) => $q->where('direccion', WhatsappMensaje::ENTRANTE)], 'enviado_en')
            // RN-92: los mensajes del cliente posteriores al último que alguien del Panel tuvo a la vista.
            ->withCount(['mensajes as no_leidos' => fn (Builder $q) => $q
                ->where('direccion', WhatsappMensaje::ENTRANTE)
                ->whereRaw('whatsapp_mensajes.id_mensaje > COALESCE(whatsapp_conversaciones.id_ultimo_mensaje_leido, 0)')])
            // spec tenant/049, RN-56: la etiqueta "🧪 Simulación" o "Cotización" de la hoja abierta.
            ->addSelect(['hoja_comercial' => $this->hojaComercial()])
            ->orderByDesc(WhatsappMensaje::select('id_mensaje')
                ->whereColumn('whatsapp_mensajes.id_conversacion', 'whatsapp_conversaciones.id_conversacion')
                ->orderByDesc('id_mensaje')
                ->limit(1))
            ->limit(self::LIMITE_LISTA)
            ->get();

        return WhatsappConversacionResource::collection($conversaciones)
            ->additional(['meta' => ['pestanas' => [
                'activos' => $this->dePestana('activos')->count(),
                'espera' => $this->dePestana('espera')->count(),
                'cerradas' => $this->dePestana('cerradas')->count(),
            ]]]);
    }

    /**
     * spec tenant/049, RN-56: el modo de la hoja de prueba o de cotización abierta, si la hay.
     *
     * @return Builder<WhatsappSolicitud>
     */
    private function hojaComercial(): Builder
    {
        return WhatsappSolicitud::query()
            ->select('modo')
            ->whereColumn('whatsapp_solicitudes.id_conversacion', 'whatsapp_conversaciones.id_conversacion')
            ->whereIn('estado', [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO])
            ->where('modo', '!=', WhatsappSolicitud::REAL)
            ->orderByDesc('id_solicitud')
            ->limit(1);
    }

    /**
     * @return Builder<WhatsappConversacion>
     */
    private function dePestana(?string $pestana): Builder
    {
        $ventanaAbierta = fn (Builder $q) => $q
            ->where('direccion', WhatsappMensaje::ENTRANTE)
            ->where('enviado_en', '>', now()->subHours(WhatsappConversacion::VENTANA_HORAS));

        return WhatsappConversacion::query()
            ->whereHas('mensajes')
            ->when($pestana === 'espera', fn (Builder $q) => $q->whereNotNull('pide_persona_en'))
            ->when($pestana === 'activos', fn (Builder $q) => $q->whereNull('pide_persona_en')->whereHas('mensajes', $ventanaAbierta))
            ->when($pestana === 'cerradas', fn (Builder $q) => $q->whereNull('pide_persona_en')->whereDoesntHave('mensajes', $ventanaAbierta));
    }

    /**
     * spec tenant/047, RN-11 y spec 031, RN-92: el mensaje más nuevo que estuvo a la vista en una
     * conversación abierta. Cuenta para toda la flotilla y nunca retrocede.
     */
    public function marcarLeida(Request $request, WhatsappConversacion $conversacion): JsonResponse
    {
        $idMensaje = (int) $request->validate([
            'id_mensaje' => ['required', 'integer', 'min:1'],
        ])['id_mensaje'];

        $existe = $conversacion->mensajes()->where('id_mensaje', $idMensaje)->exists();

        if ($existe && $idMensaje > (int) $conversacion->id_ultimo_mensaje_leido) {
            $conversacion->id_ultimo_mensaje_leido = $idMensaje;
            $conversacion->save();
        }

        return response()->json(['id_ultimo_mensaje_leido' => $conversacion->id_ultimo_mensaje_leido]);
    }

    /** RN-55: el contador del menú. */
    public function esperando(): JsonResponse
    {
        return response()->json(['esperando' => WhatsappConversacion::whereNotNull('pide_persona_en')->count()]);
    }

    /** RN-56 y RN-57: el historial, los folios y si todavía se le puede escribir. */
    public function show(WhatsappConversacion $conversacion): JsonResponse
    {
        $mensajes = $conversacion->mensajes()
            ->with('usuario')
            ->orderByDesc('id_mensaje')
            ->limit(self::LIMITE_MENSAJES)
            ->get()
            ->reverse()
            ->values();

        $folios = WhatsappAviso::query()
            ->join('pedidos', 'pedidos.id_pedido', '=', 'whatsapp_avisos.id_pedido')
            ->whereIn('whatsapp_avisos.wamid', $mensajes->where('tipo', WhatsappMensaje::TIPO_AVISO)->pluck('wamid'))
            ->pluck('pedidos.numero_pedido', 'whatsapp_avisos.wamid')
            ->all();

        $pedidos = WhatsappSolicitud::query()
            ->with('pedido')
            ->where('id_conversacion', $conversacion->id_conversacion)
            ->whereNotNull('id_pedido')
            ->orderByDesc('id_solicitud')
            ->get()
            ->map(fn (WhatsappSolicitud $s) => $s->pedido)
            ->filter()
            ->map(fn ($pedido) => [
                'id_pedido' => $pedido->id_pedido,
                'numero_pedido' => $pedido->numero_pedido,
                'estado' => $pedido->estado,
            ])
            ->values();

        $cierra = $conversacion->ventanaCierraEn();
        $delAgente = $this->delAgente($conversacion, $mensajes);

        return response()->json([
            ...(new WhatsappConversacionResource($conversacion->load('cliente')))->resolve(),
            'hoja_comercial' => WhatsappSolicitud::query()
                ->where('id_conversacion', $conversacion->id_conversacion)
                ->whereIn('estado', [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO])
                ->where('modo', '!=', WhatsappSolicitud::REAL)
                ->orderByDesc('id_solicitud')
                ->value('modo'),
            'ventana_abierta' => $cierra !== null && $cierra->isFuture(),
            'ventana_cierra_en' => $cierra,
            'id_ultimo_mensaje_leido' => $conversacion->id_ultimo_mensaje_leido,
            'pedidos' => $pedidos,
            'mensajes' => $mensajes->map(fn (WhatsappMensaje $m) => (new WhatsappMensajeResource($m, $folios, $delAgente[$m->id_mensaje] ?? null))->resolve()),
        ]);
    }

    /**
     * spec tenant/047 v1.4: las respuestas del bot que contestan un mensaje que atendió el agente de
     * logística. La traza apunta al último mensaje del cliente del turno; las respuestas del bot que
     * siguen, hasta que el cliente vuelve a escribir, son de ese turno. Solo la primera lleva el
     * detalle completo.
     *
     * @param  Collection<int, WhatsappMensaje>  $mensajes
     * @return array<int, array<string, mixed>> id_mensaje de la respuesta => detalle
     */
    private function delAgente(WhatsappConversacion $conversacion, Collection $mensajes): array
    {
        $trazas = AgenteEjecucion::query()
            ->where('id_conversacion', $conversacion->id_conversacion)
            ->whereIn('id_mensaje', $mensajes->where('direccion', WhatsappMensaje::ENTRANTE)->pluck('id_mensaje'))
            ->get()
            ->keyBy('id_mensaje');

        if ($trazas->isEmpty()) {
            return [];
        }

        $objetivos = AgenteObjetivo::where('id_conversacion', $conversacion->id_conversacion)->get()->keyBy('id_objetivo')->all();
        $resultado = [];
        $actual = null;

        foreach ($mensajes as $mensaje) {
            if ($mensaje->direccion === WhatsappMensaje::ENTRANTE) {
                $actual = isset($trazas[$mensaje->id_mensaje])
                    ? [...(new AgenteEjecucionResource($trazas[$mensaje->id_mensaje], $objetivos))->resolve(), 'primero' => true]
                    : null;

                continue;
            }

            if ($actual === null || $mensaje->tipo === WhatsappMensaje::TIPO_AVISO || $mensaje->id_usuario !== null) {
                continue;
            }

            $resultado[$mensaje->id_mensaje] = $actual;
            $actual['primero'] = false;
        }

        return $resultado;
    }

    /**
     * RN-57 y RN-58: una persona contesta dentro de las 24 horas, y con eso el bot se calla dos horas
     * y la conversación deja de esperar. spec tenant/047, D-45 y D-46 (spec 031, RN-95): también con
     * un archivo; se sube a Meta y sale como imagen o documento, con el texto como pie.
     */
    public function responder(Request $request, WhatsappConversacion $conversacion, WhatsappClient $cliente, ArchivosWhatsapp $archivos): JsonResponse
    {
        $datos = $request->validate([
            'texto' => ['nullable', 'required_without:archivo', 'string', 'max:4096'],
            'archivo' => ['nullable', 'file'],
        ]);

        $archivo = $request->file('archivo');
        $tipo = $archivo instanceof UploadedFile ? $this->validarArchivo($archivo) : 'text';

        $cierra = $conversacion->ventanaCierraEn();

        if ($cierra === null || $cierra->isPast()) {
            return response()->json([
                'message' => 'Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp no deja escribirle hasta que vuelva a escribir.',
            ], 422);
        }

        $numero = WhatsappNumero::where('id_tenant', tenant()->getTenantKey())->where('estado', 'Activo')->oldest('id_numero')->first();

        if ($numero === null) {
            return response()->json(['message' => 'La flotilla no tiene un número de WhatsApp conectado.'], 422);
        }

        $texto = trim((string) ($datos['texto'] ?? ''));

        try {
            if ($archivo instanceof UploadedFile) {
                $contenido = (string) $archivo->get();
                $nombre = $archivo->getClientOriginalName();
                $mime = (string) $archivo->getMimeType();
                $idArchivo = $cliente->subirArchivo($numero, $contenido, $nombre, $mime);
                $wamid = $cliente->enviarArchivo($numero, $conversacion, $tipo, $idArchivo, $nombre, $texto !== '' ? $texto : null);
            } else {
                $wamid = $cliente->enviarTexto($numero, $conversacion, $texto);
            }
        } catch (RequestException|ConnectionException $e) {
            Log::warning('WhatsApp: no se pudo enviar la respuesta del Panel.', [
                'id_conversacion' => $conversacion->id_conversacion,
                'tipo' => $tipo,
                'error' => $e instanceof RequestException ? ($e->response->json('error.message') ?? $e->getMessage()) : $e->getMessage(),
            ]);

            // RN-13: el despachador sabe que no salió y no pierde lo que escribió.
            return response()->json([
                'message' => $tipo === 'text'
                    ? 'WhatsApp no aceptó el mensaje. Intenta de nuevo en un momento.'
                    : 'WhatsApp no aceptó el archivo. Revisa su tipo y su tamaño, o intenta de nuevo.',
            ], 502);
        }

        $mensaje = WhatsappMensaje::create([
            'id_conversacion' => $conversacion->id_conversacion,
            'wamid' => $wamid,
            'direccion' => WhatsappMensaje::SALIENTE,
            'tipo' => $tipo,
            'texto' => $texto !== '' ? $texto : null,
            'id_usuario' => $request->user('usuario')->id_usuario,
            'enviado_en' => now(),
        ]);

        if ($archivo instanceof UploadedFile) {
            $archivos->guardar($mensaje, $contenido, $nombre, $mime);
        }

        $conversacion->pide_persona_en = null;
        $conversacion->motivo_persona = null;
        // spec 031 v1.9, RN-111: quien atiende la conversación también atiende la llamada pedida.
        $conversacion->pide_llamada_en = null;
        $conversacion->pausarBot();
        $conversacion->save();

        return response()->json((new WhatsappMensajeResource($mensaje->fresh()->load('usuario')))->resolve(), 201);
    }

    /**
     * spec 031, RN-95: imágenes JPG o PNG de hasta 5 MB y documentos de oficina de hasta 20 MB.
     *
     * @return 'image'|'document'
     */
    private function validarArchivo(UploadedFile $archivo): string
    {
        $extension = strtolower($archivo->getClientOriginalExtension());
        $esImagen = in_array($extension, ArchivosWhatsapp::EXTENSIONES_IMAGEN, true);

        $reglas = $esImagen
            ? ['mimes:'.implode(',', ArchivosWhatsapp::EXTENSIONES_IMAGEN), 'max:'.ArchivosWhatsapp::MAX_IMAGEN_KB]
            : ['mimes:'.implode(',', ArchivosWhatsapp::EXTENSIONES_DOCUMENTO), 'max:'.ArchivosWhatsapp::MAX_DOCUMENTO_KB];

        validator(['archivo' => $archivo], ['archivo' => $reglas], [
            'archivo.mimes' => 'Solo se mandan imágenes (JPG, PNG) y documentos (PDF, Word, Excel, PowerPoint, TXT).',
            'archivo.max' => $esImagen ? 'La imagen pasa de 5 MB.' : 'El documento pasa de 20 MB.',
        ])->validate();

        return $esImagen ? WhatsappMensaje::TIPO_IMAGEN : WhatsappMensaje::TIPO_DOCUMENTO;
    }

    /**
     * spec 031, RN-97: el archivo solo sale con la sesión de un usuario de la flotilla. Las imágenes
     * se muestran en el chat; con `descargar` el navegador lo guarda con su nombre.
     */
    public function archivo(Request $request, WhatsappMensaje $mensaje): StreamedResponse
    {
        abort_if($mensaje->archivo_ruta === null || ! Storage::disk('local')->exists($mensaje->archivo_ruta), 404);

        $nombre = $mensaje->archivo_nombre ?? basename($mensaje->archivo_ruta);
        $cabeceras = array_filter(['Content-Type' => $mensaje->archivo_mime, 'Cache-Control' => 'private, max-age=86400']);

        return $request->boolean('descargar')
            ? Storage::disk('local')->download($mensaje->archivo_ruta, $nombre, $cabeceras)
            : Storage::disk('local')->response($mensaje->archivo_ruta, $nombre, $cabeceras);
    }

    /**
     * RN-58: el bot vuelve a contestar sin esperar a que pasen las dos horas. spec 031 v1.9, RN-137:
     * contesta enseguida lo que el cliente mandó durante la pausa y nadie respondió.
     */
    public function devolverAlBot(WhatsappConversacion $conversacion): JsonResponse
    {
        $conversacion->update(['bot_pausado_hasta' => null, 'pide_persona_en' => null, 'motivo_persona' => null, 'pide_llamada_en' => null]);

        $ultimaRespuesta = (int) $conversacion->mensajes()
            ->where('direccion', WhatsappMensaje::SALIENTE)
            ->where('tipo', '!=', WhatsappMensaje::TIPO_AVISO)
            ->max('id_mensaje');
        $pendiente = (int) $conversacion->mensajes()
            ->where('direccion', WhatsappMensaje::ENTRANTE)
            ->where('id_mensaje', '>', $ultimaRespuesta)
            // spec 031 v1.21, RN-193: una respuesta automática no espera contestación.
            ->sinAutomaticos()
            ->max('id_mensaje');
        $numero = WhatsappNumero::where('id_tenant', tenant()?->getTenantKey())->where('estado', 'Activo')->oldest('id_numero')->first();

        if ($pendiente > 0 && $numero !== null && tenant() !== null) {
            ProcesarMensajeWhatsapp::dispatch(tenant(), $numero->id_numero, $pendiente, true);
        }

        return response()->json((new WhatsappConversacionResource($conversacion->load('cliente')))->resolve());
    }
}

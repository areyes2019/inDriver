<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Models\Tenant\AutomaticoBitacora;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\DireccionCliente;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\WhatsappBajaReceptor;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Cliente\ConciliacionClientesService;
use App\Services\Cliente\CotizacionApp;
use App\Services\CotizacionPedidoService;
use App\Services\CreacionPedidoService;
use App\Services\GeocodificadorService;
use App\Services\ModoAutomaticoService;
use App\Services\PedidoEstadoService;
use App\Services\Promociones\ActivacionPromocion;
use App\Services\Promociones\PromocionNoDisponible;
use App\Services\Promociones\PromocionService;
use App\Services\Seguimiento\SeguimientoEnlaceService;
use App\Services\TarifaService;
use App\Support\HoraOperacion;
use App\Support\HorarioAtencion;
use App\Support\TelefonoMexicano;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * La conversación con la que un cliente pide un envío por WhatsApp (spec tenant/031, etapa 6).
 *
 * Lleva la hoja del pedido (D18), pregunta lo que falta de uno en uno (D16, RN-35), arma el resumen
 * con botones (RN-42) y crea el pedido al confirmar (RN-44). La IA dice qué trae cada mensaje y
 * aporta una reacción corta (D23); coordenadas, cobertura, teléfonos, tarifa y las demás frases los
 * decide Laravel (RN-23, D17).
 */
class ConversacionWhatsappService
{
    public const BOTON_CONFIRMAR = 'confirmar';

    public const BOTON_CORREGIR = 'corregir';

    public const BOTON_CANCELAR = 'cancelar';

    /** Sin mensajes del bot en este tiempo, la conversación empieza con saludo (RN-36). */
    private const HORAS_PARA_SALUDAR = 12;

    /** spec tenant/042, RN-06: la pregunta frecuente que se contesta con el precio real si ya se puede. */
    public const PREGUNTA_PRECIO = 'precio';

    /** spec tenant/043, RN-20 y spec tenant/042, RN-10: su respuesta la arma el servidor. */
    public const PREGUNTA_DONDE_VA = 'donde_va_mi_envio';

    /** RN-20: un pedido de WhatsApp que todavía no tiene repartidor. */
    private const ESTADOS_BUSCANDO = ['PENDIENTE', 'PUBLICADO'];

    /** spec tenant/031, D26 y RN-67: un programado empieza a más tardar dentro de 24 horas. */
    private const HORAS_MAXIMAS_PROGRAMADO = 24;

    /** Pasos en los que una ubicación compartida responde la pregunta (RN-41). */
    private const PASOS_DE_DIRECCION = ['entrega', 'recogida', 'recogida_ofrecida'];

    private ?string $telefonoFlotilla = null;

    /** El último texto que mandó el bot, para no repetirlo (RN-62). */
    private ?string $ultimoDelBot = null;

    /** Los dos últimos textos del bot juntos: las frases evitan ambos, para no alternar entre dos. */
    private ?string $recientesDelBot = null;

    /** spec tenant/043, RN-20: el enlace que lleva el botón "Ver mi envío" de esta respuesta. */
    private ?string $enlaceDeLaRespuesta = null;

    /** spec tenant/044, RN-13: la respuesta al código va antes de lo que siga contestando el bot. */
    private ?string $avisoDePromocion = null;

    public function __construct(
        private readonly ExtractorPedidoIA $extractor,
        private readonly GeocodificadorService $geocodificador,
        private readonly CotizacionPedidoService $cotizacion,
        private readonly CreacionPedidoService $creacion,
        private readonly FrasesBot $frases,
        private readonly ModoAutomaticoService $modoAutomatico,
        private readonly ConciliacionClientesService $conciliacion,
        private readonly PreguntasFrecuentes $preguntas,
        private readonly PromocionService $promociones,
        private readonly TarifaService $tarifas,
    ) {}

    /**
     * Nulo cuando el bot no debe contestar porque una persona atiende la conversación (RN-58).
     *
     * @param  Collection<int, WhatsappMensaje>  $pendientes  Lo que el cliente mandó desde la última respuesta, del más viejo al más nuevo.
     */
    public function atender(WhatsappConversacion $conversacion, Collection $pendientes, ?string $telefonoFlotilla): ?RespuestaBot
    {
        $this->telefonoFlotilla = $telefonoFlotilla;
        $this->ultimoDelBot = $this->ultimaPregunta($conversacion);
        $this->recientesDelBot = $conversacion->mensajes()
            ->where('direccion', WhatsappMensaje::SALIENTE)
            ->where('tipo', '!=', WhatsappMensaje::TIPO_AVISO)
            ->latest('id_mensaje')
            ->limit(2)
            ->pluck('texto')
            ->implode("\n");

        $this->enlaceDeLaRespuesta = null;
        $this->avisoDePromocion = null;
        $respuesta = $this->responder($conversacion, $pendientes, $telefonoFlotilla);

        if ($respuesta === null) {
            return null;
        }

        if ($this->avisoDePromocion !== null && ! str_starts_with($respuesta->texto, $this->avisoDePromocion)) {
            $separador = $respuesta->botones === [] ? ' ' : "\n\n";
            $respuesta = new RespuestaBot(mb_substr($this->avisoDePromocion.$separador.$respuesta->texto, 0, 1024), $respuesta->botones, $respuesta->enlace);
        }

        $respuesta = $this->sinRepetir($respuesta);

        // RN-20: con un solo enlace, va también como botón. Los botones de respuesta mandan.
        return $this->enlaceDeLaRespuesta !== null && $respuesta->botones === []
            ? new RespuestaBot($respuesta->texto, [], $this->enlaceDeLaRespuesta)
            : $respuesta;
    }

    /**
     * @param  Collection<int, WhatsappMensaje>  $pendientes
     */
    private function responder(WhatsappConversacion $conversacion, Collection $pendientes, ?string $telefonoFlotilla): ?RespuestaBot
    {
        $cliente = $this->clienteDe($conversacion);

        // RN-51: va antes que todo, incluso para un cliente inactivo, y sin la IA.
        $palabra = $this->palabraClave($pendientes);

        if ($palabra !== null) {
            $cliente?->cambiarAvisosWhatsapp($palabra === 'ALTA', 'Cliente por WhatsApp ('.$palabra.')');

            // spec tenant/031, RN-85: también deja de recibir (o vuelve a recibir) el aviso a quien recibe.
            $diez = TelefonoMexicano::diezDigitos((string) $conversacion->telefono);

            if ($diez !== null) {
                WhatsappBajaReceptor::cambiar($diez, $palabra === 'ALTA');
            }

            return $this->texto($palabra === 'ALTA' ? 'alta' : 'baja');
        }

        // RN-58: BAJA sigue funcionando, pero lo demás lo contesta la persona que tomó la conversación.
        if ($conversacion->botPausado()) {
            return null;
        }

        // RN-15.
        if ($cliente?->estado === 'Inactivo') {
            return $this->texto('cliente_inactivo', ['contacto' => $this->frases->contacto($telefonoFlotilla)]);
        }

        $solicitud = $this->solicitudVigente($conversacion);
        $boton = $pendientes->last(fn (WhatsappMensaje $m) => $m->boton !== null);

        // RN-32: un botón no pasa por la IA.
        if ($boton !== null) {
            return $this->atenderBoton($boton->boton, $solicitud, $conversacion, $cliente);
        }

        $ubicacion = $pendientes->last(fn (WhatsappMensaje $m) => $m->latitud !== null && $m->longitud !== null);
        $texto = $pendientes
            ->filter(fn (WhatsappMensaje $m) => $m->tipo === 'text' && $m->texto !== null && trim($m->texto) !== '')
            ->pluck('texto')
            ->implode("\n");

        // spec tenant/044, RN-10 a RN-14: el código lo decide el servidor, antes de la IA.
        $saludoDelCodigo = false;

        if ($texto !== '' && $this->promociones->habilitada()) {
            $promocion = $this->promociones->buscarEnTexto($texto);

            if ($promocion === null && $this->promociones->mencionaCodigo($texto)) {
                return new RespuestaBot($this->conSaludo($conversacion, $this->frases->decir('promo_no_encontrada')));
            }

            if ($promocion !== null) {
                // spec tenant/044 v1.1, RN-11a: el saludo de la hora va antes del aviso del código.
                $saludoDelCodigo = $this->tocaSaludar($conversacion);
                $this->avisoDePromocion = $this->conSaludo($conversacion, $this->fraseDeActivacion(
                    $this->promociones->activar($promocion, $this->telefonoDe($conversacion), $cliente?->id_cliente),
                ), $saludoDelCodigo);
                $texto = $this->promociones->quitarDelTexto($texto, $promocion);

                if ($ubicacion === null && $this->normalizarRestante($texto) === '') {
                    return $this->soloCodigo($solicitud, $conversacion, $cliente);
                }
            }
        }

        if ($ubicacion === null && $texto === '') {
            return $this->texto('solo_texto');
        }

        $saludoDeHora = ! $saludoDelCodigo && $this->tocaSaludar($conversacion) ? $this->frases->saludo() : null;
        $saludo = $saludoDeHora !== null ? $saludoDeHora.' ' : '';
        $reaccion = '';
        $intencion = null;
        $extraccion = null;
        $esNueva = $solicitud === null;
        $solicitud ??= new WhatsappSolicitud(['id_conversacion' => $conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA]);
        $avisos = [];
        $cambio = false;

        if ($ubicacion !== null) {
            $cambio = $this->aplicarUbicacion($solicitud, $ubicacion->latitud, $ubicacion->longitud, $avisos);
        }

        if ($texto !== '') {
            try {
                $extraccion = $this->extractor->extraer($this->hoja($solicitud), $this->ultimoDelBot, $texto, $saludoDeHora);
            } catch (ExtraccionFallida) {
                // RN-24: nunca silencio.
                return new RespuestaBot($saludo.$this->frases->decir('ia_fallo'));
            }

            // D23 y RN-36: la reacción de la IA ya trae el saludo cuando tocaba, así que lo reemplaza.
            $reaccion = $extraccion->reaccion;
            $intencion = $extraccion->intencion;

            if ($reaccion !== '') {
                $saludo = $reaccion.' ';
            }

            switch ($extraccion->intencion) {
                case ExtraccionPedido::INTENCION_PERSONA:
                    return $this->pedirPersona($conversacion);
                case ExtraccionPedido::INTENCION_CANCELAR:
                    return $this->cancelar($esNueva ? null : $solicitud);
                case ExtraccionPedido::INTENCION_CONFIRMAR:
                    if ($solicitud->estado === WhatsappSolicitud::CONFIRMANDO) {
                        return $this->confirmar($solicitud, $conversacion, $cliente);
                    }
                    break;
            }

            $cambio = $this->aplicar($solicitud, $extraccion, $texto, $conversacion, $cliente, $avisos) || $cambio;
            $cliente = $this->clienteDe($conversacion);
        }

        // spec tenant/042: la duda se contesta con texto fijo y después se retoma el pedido.
        $duda = $extraccion !== null ? $this->contestarDuda($extraccion, $solicitud) : '';

        if ($intencion === ExtraccionPedido::INTENCION_DESPEDIDA) {
            $despedida = $this->despedirse($solicitud, $esNueva, $cambio, $avisos, $saludo, $reaccion, $duda, $conversacion, $cliente);

            if ($despedida !== null) {
                return $despedida;
            }
        }

        if ($duda !== '') {
            // RN-04: sin pedido a medias, se pregunta en qué se ayuda. La hoja no se guarda.
            if ($esNueva && ! $cambio && $avisos === []) {
                return new RespuestaBot($saludo.$duda.' '.$this->frases->decir('en_que_ayudo', [], $this->recientesDelBot));
            }

            // RN-08: con el resumen en pantalla se contesta y se recuerdan los botones.
            if ($solicitud->estado === WhatsappSolicitud::CONFIRMANDO && ! $cambio && $avisos === []) {
                return new RespuestaBot($saludo.$duda.' '.$this->frases->decir('pulsa_boton', [], $this->recientesDelBot));
            }

            $saludo .= $duda.' ';
        }

        // RN-35: a un saludo sin datos se le contesta el saludo, sin la lista. La hoja no se guarda,
        // para que el siguiente "quiero mandar algo" sí reciba la lista.
        if ($esNueva && ! $cambio && $avisos === [] && $intencion === ExtraccionPedido::INTENCION_SALUDO) {
            return new RespuestaBot($saludo.$this->frases->decir('en_que_ayudo', [], $this->recientesDelBot));
        }

        // RN-35: un primer mensaje sin datos recibe la lista corta de lo que hace falta.
        if ($esNueva && ! $cambio && $avisos === []) {
            $solicitud->paso = 'bienvenida';
            $solicitud->save();

            return new RespuestaBot($saludo.$this->frases->decir('bienvenida'));
        }

        // Un "gracias" frente al resumen no cambia nada: se recuerdan los botones.
        if ($solicitud->estado === WhatsappSolicitud::CONFIRMANDO && ! $cambio && $avisos === []) {
            return new RespuestaBot(($reaccion !== '' ? $reaccion.' ' : '').$this->frases->decir('pulsa_boton', [], $this->recientesDelBot));
        }

        return $this->avanzar($solicitud, $conversacion, $cliente, $saludo, $cambio, $avisos, $reaccion !== '' || $duda !== '', $duda);
    }

    /**
     * RN-77: ante una despedida el bot solo se despide, sin pregunta del pedido ni botones. Devuelve
     * `null` cuando toca seguir el flujo normal: hay avisos de un dato, o los datos nuevos completan
     * la hoja y sale el resumen.
     *
     * @param  array<string, string>  $avisos
     */
    private function despedirse(WhatsappSolicitud $solicitud, bool $esNueva, bool $cambio, array $avisos, string $saludo, string $reaccion, string $duda, WhatsappConversacion $conversacion, ?Cliente $cliente): ?RespuestaBot
    {
        if ($avisos !== []) {
            return null;
        }

        if ($cambio) {
            // siguientePaso() anota la dirección ofrecida; aquí no se ofrece, así que se restaura.
            $ofrecida = $solicitud->id_direccion_ofrecida;
            $faltaAlgo = $this->siguientePaso($solicitud, $conversacion, $cliente) !== null;
            $solicitud->id_direccion_ofrecida = $ofrecida;

            if (! $faltaAlgo) {
                return null;
            }

            $solicitud->paso ??= 'bienvenida';
            $solicitud->estado = WhatsappSolicitud::ABIERTA;
            $solicitud->save();
        }

        $partes = array_filter([
            trim($saludo),
            $duda,
            $reaccion === '' && $duda === '' ? $this->frases->decir('despedida', [], $this->recientesDelBot) : null,
        ]);

        return new RespuestaBot(implode(' ', $partes));
    }

    /**
     * RN-59: la conversación queda marcada en la bandeja y el bot se calla, pero el cliente se
     * lleva el teléfono de la flotilla por si nadie la ve a tiempo.
     */
    private function pedirPersona(WhatsappConversacion $conversacion): RespuestaBot
    {
        if ($this->modoAutomatico->activo()) {
            return $this->pedirPersonaEnAutomatico($conversacion);
        }

        $conversacion->pide_persona_en ??= now();
        $conversacion->pausarBot();
        $conversacion->save();

        $urgente = $this->telefonoFlotilla !== null && $this->telefonoFlotilla !== ''
            ? $this->frases->decir('persona_urgente', ['telefono' => $this->telefonoFlotilla])
            : '';

        return new RespuestaBot($this->frases->decir('persona').$urgente);
    }

    /**
     * spec tenant/034, RN-12: se marca en la bandeja como siempre, pero el bot no se pausa —nadie
     * va a contestar— y el cliente se lleva el teléfono de la flotilla.
     */
    private function pedirPersonaEnAutomatico(WhatsappConversacion $conversacion): RespuestaBot
    {
        $conversacion->pide_persona_en ??= now();
        $conversacion->save();

        $quien = $this->clienteDe($conversacion)?->nombre ?? $conversacion->nombre_perfil ?? 'Un cliente';
        $telefono = $conversacion->telefono ?? $conversacion->usuario_whatsapp;

        $this->modoAutomatico->anotar(
            AutomaticoBitacora::PERSONA,
            "{$quien} pidió hablar con alguien por WhatsApp. Su teléfono es {$telefono}.",
        );

        return new RespuestaBot($this->telefonoFlotilla !== null && $this->telefonoFlotilla !== ''
            ? $this->frases->decir('persona_automatico', ['contacto' => $this->frases->contacto($this->telefonoFlotilla)])
            : $this->frases->decir('persona_automatico_sin_telefono'));
    }

    /**
     * Pregunta lo siguiente que falta o, si ya está todo, manda el resumen.
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function avanzar(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente, string $saludo, bool $cambio, array $avisos, bool $conReaccion = false, string $duda = ''): RespuestaBot
    {
        $siguiente = $this->siguientePaso($solicitud, $conversacion, $cliente);

        if ($siguiente !== null) {
            [$paso, $clave, $variables] = $siguiente;
            $solicitud->paso = $paso;
            $solicitud->estado = WhatsappSolicitud::ABIERTA;
            $solicitud->save();

            $partes = array_filter([
                trim($saludo),
                // Con la reacción de la IA, el "Perfecto." sobra.
                $avisos === [] && $cambio && ! $conReaccion ? $this->frases->decir('anotado') : null,
                ...array_values($avisos),
            ]);

            // Un aviso ya pregunta por su dato; la pregunta solo se agrega si es de otro.
            if (! array_key_exists($this->datoDelPaso($paso), $avisos)) {
                $partes[] = $this->frases->decir($clave, $variables, $this->recientesDelBot);
            }

            return new RespuestaBot(implode(' ', $partes));
        }

        if ($solicitud->importe_envio === null && ! $this->cotizar($solicitud)) {
            $solicitud->save();

            return $this->texto('sin_precio', ['contacto' => $this->frases->contacto($this->telefonoFlotilla)]);
        }

        // spec tenant/044, RN-20: la hoja recuerda con qué promoción se mandó el resumen.
        $promocion = $this->promociones->promocionPara($this->telefonoDe($conversacion));
        $solicitud->paso = 'confirmacion';
        $solicitud->estado = WhatsappSolicitud::CONFIRMANDO;
        $solicitud->id_promocion = $promocion?->id_promocion;
        $solicitud->save();

        $resumen = $this->resumen($solicitud, $cliente?->avisos_whatsapp !== false, $promocion, $this->telefonoDe($conversacion));

        // spec tenant/042: la duda va antes del resumen solo si cabe entera; el resumen no se corta por ella.
        if ($duda !== '' && mb_strlen($duda."\n\n".$resumen) <= 1024) {
            $resumen = $duda."\n\n".$resumen;
        }

        return new RespuestaBot(
            mb_substr($resumen, 0, 1024),
            [self::BOTON_CONFIRMAR => 'Confirmar', self::BOTON_CORREGIR => 'Corregir', self::BOTON_CANCELAR => 'Cancelar'],
        );
    }

    /**
     * "BAJA" o "ALTA" escritas solas, sin importar mayúsculas, acentos de más ni signos.
     *
     * @param  Collection<int, WhatsappMensaje>  $pendientes
     */
    private function palabraClave(Collection $pendientes): ?string
    {
        $ultimo = $pendientes->last(fn (WhatsappMensaje $m) => $m->tipo === 'text' && $m->texto !== null);
        $palabra = mb_strtoupper(trim((string) preg_replace('/[^\p{L}]+/u', '', (string) $ultimo?->texto)));

        return match ($palabra) {
            'BAJA', 'STOP' => 'BAJA',
            'ALTA' => 'ALTA',
            default => null,
        };
    }

    /** El dato que pregunta cada paso, para saber si un aviso ya lo cubre. */
    private function datoDelPaso(string $paso): string
    {
        return $paso === 'recogida_ofrecida' ? 'recogida' : $paso;
    }

    /**
     * RN-35. Devuelve [paso, frase, variables], o `null` si la hoja está completa.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function siguientePaso(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): ?array
    {
        $nombre = ['nombre' => $solicitud->destinatario_nombre ?? 'quien recibe'];

        // RN-66 y RN-67: una hora vaga o que no se puede se resuelve antes de seguir.
        if ($solicitud->pide_hora) {
            return ['hora', 'hora_exacta', []];
        }

        // RN-64: qué se envía va primero y es obligatorio.
        if ($solicitud->descripcion_paquete === null) {
            return ['descripcion_paquete', 'que_envia', []];
        }

        if ($solicitud->destinatario_nombre === null) {
            return ['destinatario_nombre', 'destinatario_nombre', []];
        }

        if (! $solicitud->tieneEntrega()) {
            return ['entrega', 'entrega', $nombre];
        }

        if ($solicitud->destinatario_telefono === null) {
            return ['destinatario_telefono', 'destinatario_telefono', $nombre];
        }

        if (! $solicitud->tieneRecogida()) {
            $guardada = $solicitud->id_direccion_ofrecida === null ? $this->direccionGuardada($cliente) : null;

            if ($guardada !== null) {
                $solicitud->id_direccion_ofrecida = $guardada->id_direccion;

                return ['recogida_ofrecida', 'recogida_ofrecida', ['direccion' => $guardada->calle]];
            }

            return ['recogida', 'recogida', []];
        }

        // RN-06: quien envía paga y se cobra un producto no se admite en esta versión.
        if ($solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE && $solicitud->cobro_producto === ExtraccionPedido::SI) {
            $solicitud->quien_paga = null;

            return ['quien_paga', 'remitente_con_cobro', $nombre];
        }

        if ($solicitud->quien_paga === null) {
            return ['quien_paga', 'quien_paga', $nombre];
        }

        // RN-37: siempre se pregunta.
        if ($solicitud->cobro_producto === null) {
            return ['cobro_producto', 'cobro_producto', $nombre];
        }

        if ($solicitud->cobro_producto === ExtraccionPedido::SI && ($solicitud->importe_producto ?? 0) <= 0) {
            return ['importe_producto', 'importe_producto', $nombre];
        }

        // RN-13 y RN-39: el cliente nuevo se registra antes del resumen.
        if ($cliente === null && $conversacion->telefono === null && $solicitud->cliente_telefono === null) {
            return ['cliente_telefono', 'cliente_telefono', []];
        }

        if ($cliente === null) {
            return ['cliente_nombre', 'cliente_nombre', []];
        }

        return null;
    }

    /**
     * Anota en la hoja lo que trae el mensaje. Devuelve si cambió algo.
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicar(WhatsappSolicitud $solicitud, ExtraccionPedido $e, string $textoOriginal, WhatsappConversacion $conversacion, ?Cliente $cliente, array &$avisos): bool
    {
        $cambio = false;

        if ($e->descripcionPaquete !== '') {
            $solicitud->descripcion_paquete = $e->descripcionPaquete;
            $cambio = true;
        }

        if ($e->destinatarioNombre !== '') {
            $solicitud->destinatario_nombre = $e->destinatarioNombre;
            $cambio = true;
        }

        if ($e->entregaDireccion !== '') {
            $cambio = $this->ubicar($solicitud, 'entrega', $e->entregaDireccion, $avisos) || $cambio;
        }

        if ($e->recogidaDireccion !== '') {
            $cambio = $this->ubicar($solicitud, 'recogida', $e->recogidaDireccion, $avisos) || $cambio;
        } elseif ($e->aceptaDireccionOfrecida === ExtraccionPedido::SI && $solicitud->paso === 'recogida_ofrecida') {
            $cambio = $this->usarDireccionOfrecida($solicitud, $cliente, $avisos) || $cambio;
        }

        // Al preguntar el teléfono del propio cliente, los dígitos del mensaje son suyos y no de
        // quien recibe. Se leen del texto: no hace falta la IA para encontrar 10 dígitos.
        if ($solicitud->paso === 'cliente_telefono' && preg_match('/\d/', $textoOriginal) === 1) {
            $telefono = $this->telefonoMexicano($textoOriginal);

            if ($telefono === null) {
                $avisos['cliente_telefono'] = $this->frases->decir('telefono_invalido');
            } else {
                $solicitud->cliente_telefono = $telefono;
                $cambio = true;
            }
        } elseif ($e->destinatarioTelefono !== '') {
            $telefono = $this->telefonoMexicano($e->destinatarioTelefono);

            if ($telefono === null) {
                $avisos['destinatario_telefono'] = $this->frases->decir('telefono_invalido');
            } else {
                $solicitud->destinatario_telefono = $telefono;
                $cambio = true;
            }
        }

        if ($e->quienPagaEnvio !== ExtraccionPedido::NO_DICHO) {
            $solicitud->quien_paga = $e->quienPagaEnvio;
            $cambio = true;
        }

        if ($e->importeProducto > 0) {
            $solicitud->cobro_producto = ExtraccionPedido::SI;
            $solicitud->importe_producto = $e->importeProducto;
            $cambio = true;
        } elseif ($e->hayCobroProducto !== ExtraccionPedido::NO_DICHO) {
            $solicitud->cobro_producto = $e->hayCobroProducto;
            $solicitud->importe_producto = $e->hayCobroProducto === ExtraccionPedido::NO ? null : $solicitud->importe_producto;
            $cambio = true;
        }

        $cambio = $this->aplicarCuando($solicitud, $e, $avisos) || $cambio;

        if ($e->nombreCliente !== '' && $cliente === null && $solicitud->paso === 'cliente_nombre') {
            $this->registrarCliente($conversacion, $e->nombreCliente, $solicitud->cliente_telefono);
            $cambio = true;
        }

        return $cambio;
    }

    /**
     * D26: para cuándo es el envío. Una hora vaga (RN-66) o que no se puede (RN-67) se quita de la
     * hoja y el bot pregunta otra; "ya" vuelve el pedido a "lo antes posible" (RN-70).
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicarCuando(WhatsappSolicitud $solicitud, ExtraccionPedido $e, array &$avisos): bool
    {
        if ($e->cuando === ExtraccionPedido::NO_DICHO) {
            return false;
        }

        // spec tenant/045, RN-13: otra hora puede caer en otro horario y llevar otro precio.
        $cambio = $this->aplicarHora($solicitud, $e, $avisos);
        if ($solicitud->importe_envio !== null
            && $this->tarifas->esNocturno($this->momentoDe($solicitud)) !== (bool) $solicitud->tarifa_nocturna) {
            $this->olvidarPrecio($solicitud);
        }

        return $cambio;
    }

    /**
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicarHora(WhatsappSolicitud $solicitud, ExtraccionPedido $e, array &$avisos): bool
    {
        $solicitud->fecha_servicio = null;
        $solicitud->hora_desde = null;
        $solicitud->pide_hora = false;

        if ($e->cuando === ExtraccionPedido::CUANDO_YA) {
            return true;
        }

        $problema = $e->cuando === ExtraccionPedido::CUANDO_VAGO
            ? ['hora_exacta', []]
            : $this->problemaConLaHora($e->fecha, $e->hora);

        if ($problema !== null) {
            $solicitud->pide_hora = true;
            $avisos['hora'] = $this->frases->decir($problema[0], $problema[1], $this->recientesDelBot);

            return false;
        }

        $solicitud->fecha_servicio = $e->fecha;
        $solicitud->hora_desde = $e->hora;

        return true;
    }

    /**
     * RN-67: la frase que explica por qué no se puede esa hora, o `null` si sí se puede.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    private function problemaConLaHora(string $fecha, string $hora): ?array
    {
        $momento = HoraOperacion::momento($fecha, $hora);

        if ($momento->lte(now())) {
            return ['hora_pasada', []];
        }

        if ($momento->lt(now()->addMinutes(CotizacionApp::MINUTOS_MINIMOS_PROGRAMADO))) {
            return ['hora_muy_pronto', []];
        }

        // D26: hoy o mañana, y la ventana completa dentro de las 24 horas de la conversación.
        $finDeVentana = $momento->copy()->addMinutes(HorarioAtencion::ventanaMinutos());

        if (! in_array($fecha, [HoraOperacion::hoy(), HoraOperacion::manana()], true)
            || $finDeVentana->gt(now()->addHours(self::HORAS_MAXIMAS_PROGRAMADO))) {
            return ['hora_muy_lejos', []];
        }

        $horario = HorarioAtencion::deLaFlotilla();

        if (! $horario->abiertoEn($momento)) {
            return ['hora_fuera_de_horario', ['horario' => $horario->texto()]];
        }

        return null;
    }

    /**
     * RN-16 y RN-17: la dirección se anota solo si Google la ubica con precisión y cae en la cobertura.
     *
     * @param  'entrega'|'recogida'  $punto
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function ubicar(WhatsappSolicitud $solicitud, string $punto, string $texto, array &$avisos): bool
    {
        // RN-38: una dirección que no cambió no se vuelve a buscar.
        if ($solicitud->{"{$punto}_texto"} === $texto && $solicitud->{"{$punto}_lat"} !== null) {
            return false;
        }

        $solicitud->{"{$punto}_texto"} = $texto;
        $this->limpiarPunto($solicitud, $punto);
        $lugar = $this->geocodificador->geocodificar($texto);

        if ($lugar === null) {
            $avisos[$punto] = $this->frases->decir('direccion_imprecisa', ['texto' => $texto]);

            return false;
        }

        return $this->anotarPunto($solicitud, $punto, $lugar['lat'], $lugar['lng'], $lugar['direccion'], $avisos);
    }

    /**
     * RN-41: la ubicación compartida responde la dirección que se estaba preguntando.
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicarUbicacion(WhatsappSolicitud $solicitud, float $lat, float $lng, array &$avisos): bool
    {
        $punto = match (true) {
            in_array($solicitud->paso, self::PASOS_DE_DIRECCION, true) => $solicitud->paso === 'entrega' ? 'entrega' : 'recogida',
            ! $solicitud->tieneEntrega() => 'entrega',
            default => 'recogida',
        };

        $direccion = $this->geocodificador->direccionDe($lat, $lng);
        $solicitud->{"{$punto}_texto"} = $direccion;
        $this->limpiarPunto($solicitud, $punto);

        return $this->anotarPunto($solicitud, $punto, $lat, $lng, $direccion, $avisos);
    }

    /**
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function usarDireccionOfrecida(WhatsappSolicitud $solicitud, ?Cliente $cliente, array &$avisos): bool
    {
        $guardada = $cliente?->direcciones()->whereKey($solicitud->id_direccion_ofrecida)->first();

        if ($guardada === null || $guardada->latitud === null || $guardada->longitud === null) {
            return false;
        }

        $solicitud->recogida_texto = $guardada->calle;

        return $this->anotarPunto($solicitud, 'recogida', (float) $guardada->latitud, (float) $guardada->longitud, $guardada->calle, $avisos);
    }

    /**
     * @param  'entrega'|'recogida'  $punto
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function anotarPunto(WhatsappSolicitud $solicitud, string $punto, float $lat, float $lng, string $direccion, array &$avisos): bool
    {
        if (! $this->cotizacion->cubre($lat, $lng)) {
            $avisos[$punto] = $this->frases->decir('fuera_de_cobertura', ['direccion' => $direccion]);

            return false;
        }

        $solicitud->{"{$punto}_direccion"} = $direccion;
        $solicitud->{"{$punto}_lat"} = $lat;
        $solicitud->{"{$punto}_lng"} = $lng;

        return true;
    }

    /**
     * @param  'entrega'|'recogida'  $punto
     */
    private function limpiarPunto(WhatsappSolicitud $solicitud, string $punto): void
    {
        $solicitud->{"{$punto}_direccion"} = null;
        $solicitud->{"{$punto}_lat"} = null;
        $solicitud->{"{$punto}_lng"} = null;
        // Otra dirección es otra distancia: el precio se vuelve a calcular.
        $this->olvidarPrecio($solicitud);
        $solicitud->km = null;
    }

    /**
     * RN-01 y RN-02: la tarifa la calcula el servidor con la distancia por calle, o no se cotiza.
     */
    private function cotizar(WhatsappSolicitud $solicitud): bool
    {
        // spec tenant/035, RN-21: el mismo motor que la app de clientes. Los puntos ya pasaron por la
        // cobertura en `anotarPunto()`, así que aquí no se vuelve a validar.
        $cotizacion = $this->cotizacion->cotizar(
            ['lat' => (float) $solicitud->recogida_lat, 'lng' => (float) $solicitud->recogida_lng],
            ['lat' => (float) $solicitud->entrega_lat, 'lng' => (float) $solicitud->entrega_lng],
            validarZona: false,
            momento: $this->momentoDe($solicitud),
        );

        if ($cotizacion->motivo === CotizacionPedidoService::SIN_TARIFAS) {
            Log::warning('WhatsApp: la flotilla no tiene tarifas configuradas.');
        }

        if (! $cotizacion->ok()) {
            return false;
        }

        $solicitud->km = round((float) $cotizacion->km, 1);
        $solicitud->importe_envio = $cotizacion->importeEnvio;
        // spec tenant/045, RN-78: con qué horario y cuándo, para respetar el precio 5 minutos.
        $solicitud->cotizado_en = now();
        $solicitud->tarifa_nocturna = $cotizacion->nocturna;

        return true;
    }

    /** spec tenant/045, RN-02: ahora para "lo antes posible"; el inicio para un programado. */
    private function momentoDe(WhatsappSolicitud $solicitud): CarbonInterface
    {
        return $solicitud->programada()
            ? HoraOperacion::momento((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)
            : now();
    }

    /** Sin precio: el siguiente resumen lo vuelve a calcular. */
    private function olvidarPrecio(WhatsappSolicitud $solicitud): void
    {
        $solicitud->importe_envio = null;
        $solicitud->cotizado_en = null;
        $solicitud->tarifa_nocturna = false;
    }

    /**
     * @param  Promocion|null  $promocion  spec tenant/044, §7: el envío va gratis con ella.
     */
    private function resumen(WhatsappSolicitud $solicitud, bool $conAvisos, ?Promocion $promocion = null, ?string $telefono = null): string
    {
        $paga = $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE ? 'tú' : $solicitud->destinatario_nombre;
        $normal = (float) $solicitud->importe_envio;
        // RN-23: lo gratis es solo el envío; el regreso se calcula sobre la tarifa normal.
        $envio = $promocion !== null ? 0.0 : $normal;
        $lineaEnvio = "🛵 Envío: {$this->pesos($normal)} ({$solicitud->km} km), lo paga {$paga}";

        if ($promocion !== null) {
            // "Te quedan" ya cuenta el envío de este resumen.
            $quedan = max(0, $this->promociones->restantesDe($promocion, (string) $telefono) - 1);
            $paraQuien = $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE ? '' : " para {$solicitud->destinatario_nombre}";
            $lineaEnvio = "🛵 Envío: ~{$this->pesos($normal)}~ {$this->pesos(0)} ({$solicitud->km} km), gratis{$paraQuien} con {$promocion->codigo} 🎁 (te quedan {$quedan})";
        }
        $lineas = [
            $this->frases->decir('resumen'),
            '',
            "🎁 Envías: {$solicitud->descripcion_paquete}",
            // RN-69.
            ...($solicitud->programada()
                ? ['🕐 Programado para '.HoraOperacion::enPalabras((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)]
                : []),
            "📦 Recoger en: {$solicitud->recogida_direccion}",
            "📍 Entregar en: {$solicitud->entrega_direccion}",
            "👤 Recibe: {$solicitud->destinatario_nombre}, {$solicitud->destinatario_telefono}",
            $lineaEnvio,
            // spec tenant/045, RN-79.
            ...($solicitud->tarifa_nocturna ? ['🌙 '.$this->frases->decir('incluye_tarifa_nocturna')] : []),
        ];

        if ($solicitud->cobro_producto === ExtraccionPedido::SI) {
            $producto = (float) $solicitud->importe_producto;
            $total = $producto + $envio;
            $regreso = round($normal * PedidoEstadoService::PORCENTAJE_TARIFA_REGRESO / 100, 2);

            $lineas[] = "💵 Producto: {$this->pesos($producto)}";
            $lineas[] = "💰 {$solicitud->destinatario_nombre} paga en total: {$this->pesos($total)}";
            $lineas[] = '';
            // D9, D10 y RN-09.
            $lineas[] = $promocion !== null
                ? "Al recoger, el repartidor te adelanta {$this->pesos($producto)} por el producto. Si {$solicitud->destinatario_nombre} no paga, te regresa el paquete y tú le devuelves {$this->pesos($producto + $regreso)}: el adelanto y {$this->pesos($regreso)} por el regreso."
                : "Al recoger, el repartidor te adelanta {$this->pesos($producto)} por el producto. Si {$solicitud->destinatario_nombre} no paga, te regresa el paquete y tú le devuelves {$this->pesos($producto + $normal + $regreso)}: el adelanto, el envío y {$this->pesos($regreso)} por el regreso.";
        }

        // RN-50: confirmar con este aviso a la vista es dar el permiso.
        if ($conAvisos) {
            $lineas[] = '';
            $lineas[] = $this->frases->decir('resumen_avisos');
        }

        $lineas[] = '';
        $lineas[] = $this->frases->decir('resumen_pregunta');

        return implode("\n", $lineas);
    }

    private function atenderBoton(string $boton, ?WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        if ($boton === self::BOTON_CANCELAR) {
            return $this->cancelar($solicitud);
        }

        if ($solicitud === null) {
            $confirmada = $this->ultimaConfirmada($conversacion);

            return $boton === self::BOTON_CONFIRMAR && $confirmada !== null
                ? $this->texto('ya_confirmado', ['folio' => $confirmada])
                : $this->texto('sin_pendiente');
        }

        if ($solicitud->estado !== WhatsappSolicitud::CONFIRMANDO) {
            // Un botón de un resumen viejo: se retoma la pregunta en curso.
            return $this->avanzar($solicitud, $conversacion, $cliente, '', false, []);
        }

        if ($boton === self::BOTON_CORREGIR) {
            $solicitud->update(['estado' => WhatsappSolicitud::ABIERTA, 'paso' => 'correccion']);

            return $this->texto('que_cambiamos');
        }

        return $this->confirmar($solicitud, $conversacion, $cliente);
    }

    /**
     * RN-20 y RN-44. La solicitud se toma con un UPDATE condicionado antes de crear el pedido: si
     * llegan dos confirmaciones, solo una lo crea.
     */
    private function confirmar(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        // RN-67: si el cliente tardó en confirmar, la hora ya puede no servir. No se crea nada.
        $problema = $solicitud->programada() && $solicitud->estado === WhatsappSolicitud::CONFIRMANDO
            ? $this->problemaConLaHora((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)
            : null;

        if ($problema !== null) {
            $solicitud->update([
                'estado' => WhatsappSolicitud::ABIERTA,
                'paso' => 'hora',
                'fecha_servicio' => null,
                'hora_desde' => null,
                'pide_hora' => true,
            ]);

            return $this->texto($problema[0], $problema[1]);
        }

        // spec tenant/045, RN-80: pasados 5 minutos, si cambió el horario, se vuelve a cotizar.
        if ($solicitud->estado === WhatsappSolicitud::CONFIRMANDO && $solicitud->importe_envio !== null
            && $this->tarifas->hayQueRecotizar($solicitud->cotizado_en, (bool) $solicitud->tarifa_nocturna, $this->momentoDe($solicitud))) {
            if (! $this->cotizar($solicitud)) {
                $solicitud->save();

                return $this->texto('sin_precio', ['contacto' => $this->frases->contacto($this->telefonoFlotilla)]);
            }
            $solicitud->save();
            $telefono = $this->telefonoDe($conversacion);
            $promocion = $solicitud->id_promocion !== null ? Promocion::find($solicitud->id_promocion) : null;
            $this->avisoDePromocion = $this->frases->decir('precio_cambio_horario');

            return new RespuestaBot(
                mb_substr($this->resumen($solicitud, $cliente?->avisos_whatsapp !== false, $promocion, $telefono), 0, 900),
                [self::BOTON_CONFIRMAR => 'Confirmar', self::BOTON_CORREGIR => 'Corregir', self::BOTON_CANCELAR => 'Cancelar'],
            );
        }

        $tomada = WhatsappSolicitud::whereKey($solicitud->id_solicitud)
            ->where('estado', WhatsappSolicitud::CONFIRMANDO)
            ->whereNull('id_pedido')
            ->update(['estado' => WhatsappSolicitud::CONFIRMADA]);

        if ($tomada === 0) {
            $folio = $solicitud->fresh()?->pedido?->numero_pedido;

            return $this->texto('ya_confirmado', ['folio' => $folio ?? 'tu pedido']);
        }

        // spec tenant/044, RN-20: el envío gratis se aparta en la misma transacción que crea el pedido.
        // Se aparta la promoción que el cliente vio en el resumen, no la que toque ahora.
        $telefono = $this->telefonoDe($conversacion);
        $idPromocion = $solicitud->id_promocion;
        $apartar = $idPromocion !== null
            ? fn (Pedido $nuevo) => $this->promociones->apartar((int) $idPromocion, $nuevo, $telefono)
            : null;

        try {
            $pedido = $this->creacion->crear($this->datosDelPedido($solicitud, $cliente), null, $apartar);
        } catch (PromocionNoDisponible) {
            // Ya no queda: sin pedido, de vuelta al resumen con lo que toque ahora.
            $vista = Promocion::find($idPromocion);
            $promocion = $this->promociones->promocionPara($telefono);
            WhatsappSolicitud::whereKey($solicitud->id_solicitud)->update([
                'estado' => WhatsappSolicitud::CONFIRMANDO,
                'id_promocion' => $promocion?->id_promocion,
            ]);
            $this->avisoDePromocion = $this->frases->decir('promo_se_acabo_al_confirmar', ['codigo' => (string) $vista?->codigo]);

            return new RespuestaBot(
                mb_substr($this->resumen($solicitud->fresh(), $cliente?->avisos_whatsapp !== false, $promocion, $telefono), 0, 900),
                [self::BOTON_CONFIRMAR => 'Confirmar', self::BOTON_CORREGIR => 'Corregir', self::BOTON_CANCELAR => 'Cancelar'],
            );
        } catch (\Throwable $e) {
            // Se devuelve a CONFIRMANDO para que el reintento del job lo intente otra vez.
            WhatsappSolicitud::whereKey($solicitud->id_solicitud)->update(['estado' => WhatsappSolicitud::CONFIRMANDO]);

            throw $e;
        }

        WhatsappSolicitud::whereKey($solicitud->id_solicitud)->update(['id_pedido' => $pedido->id_pedido]);
        $this->guardarDireccion($cliente, $solicitud);

        // RN-50: el primer pedido confirmado da el permiso; un "BAJA" anterior se respeta.
        if ($cliente !== null && $cliente->avisos_whatsapp === null) {
            $cliente->cambiarAvisosWhatsapp(true, 'Cliente por WhatsApp al confirmar su pedido');
        }

        // RN-44 (versión 1.3): la respuesta dice para cuándo quedó.
        return $solicitud->programada()
            ? $this->texto('confirmado_programado', [
                'folio' => $pedido->numero_pedido,
                'cuando' => HoraOperacion::enPalabras((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde),
            ])
            : $this->texto('confirmado', ['folio' => $pedido->numero_pedido]);
    }

    /**
     * Los mismos campos que entrega el Panel a `CreacionPedidoService`. Quien escribe es el cliente
     * y quien recibe va en `*_solicitante`, como desde la SPEC-006 (RN-11).
     *
     * @return array<string, mixed>
     */
    private function datosDelPedido(WhatsappSolicitud $solicitud, ?Cliente $cliente): array
    {
        $cobra = $solicitud->cobro_producto === ExtraccionPedido::SI;

        return [
            'id_cliente' => $cliente?->id_cliente,
            'origen' => 'WHATSAPP',
            'nombre_solicitante' => $solicitud->destinatario_nombre,
            'telefono_solicitante' => $solicitud->destinatario_telefono,
            'descripcion_paquete' => $solicitud->descripcion_paquete,
            'direccion_recogida' => mb_substr((string) $solicitud->recogida_direccion, 0, 255),
            'latitud_recogida' => $solicitud->recogida_lat,
            'longitud_recogida' => $solicitud->recogida_lng,
            'direccion_entrega' => mb_substr((string) $solicitud->entrega_direccion, 0, 255),
            'latitud_entrega' => $solicitud->entrega_lat,
            'longitud_entrega' => $solicitud->entrega_lng,
            ...$this->agenda($solicitud),
            'modalidad_pago' => match (true) {
                $cobra => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS',
                $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE => 'REMITENTE_PAGA_ENVIO',
                default => 'RECEPTOR_PAGA_ENVIO',
            },
            'importe_envio' => $solicitud->importe_envio,
            'tarifa_nocturna' => (bool) $solicitud->tarifa_nocturna,
            'importe_cobro' => $cobra ? $solicitud->importe_producto : 0,
        ];
    }

    /**
     * RN-68: un programado lleva la ventana de la flotilla, como en la app de clientes (spec 035,
     * RN-28). Una ventana que pasaría de medianoche se corta en 23:59, porque `hora_hasta` se
     * guarda sin fecha.
     *
     * @return array{fecha_servicio: string, hora_desde: string|null, hora_hasta: string|null, lo_antes_posible: bool}
     */
    private function agenda(WhatsappSolicitud $solicitud): array
    {
        if (! $solicitud->programada()) {
            return ['fecha_servicio' => HoraOperacion::hoy(), 'hora_desde' => null, 'hora_hasta' => null, 'lo_antes_posible' => true];
        }

        $fecha = (string) $solicitud->fecha_servicio;
        $desde = HoraOperacion::momento($fecha, (string) $solicitud->hora_desde);
        $hasta = $desde->copy()->addMinutes(HorarioAtencion::ventanaMinutos());

        return [
            'fecha_servicio' => $fecha,
            'hora_desde' => $desde->format('H:i'),
            'hora_hasta' => $hasta->isSameDay($desde) ? $hasta->format('H:i') : '23:59',
            'lo_antes_posible' => false,
        ];
    }

    private function cancelar(?WhatsappSolicitud $solicitud): RespuestaBot
    {
        if ($solicitud === null || ! $solicitud->exists) {
            return $this->texto('sin_pendiente');
        }

        $solicitud->update(['estado' => WhatsappSolicitud::CANCELADA]);

        return $this->texto('cancelado');
    }

    /**
     * La hoja abierta de la conversación. Una sin actividad en 2 horas se descarta (RN-45).
     */
    private function solicitudVigente(WhatsappConversacion $conversacion): ?WhatsappSolicitud
    {
        $solicitud = WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)
            ->whereIn('estado', [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO])
            ->latest('id_solicitud')
            ->first();

        if ($solicitud !== null && $solicitud->updated_at->lt(now()->subHours(WhatsappSolicitud::HORAS_DE_VIDA))) {
            $solicitud->update(['estado' => WhatsappSolicitud::DESCARTADA]);

            return null;
        }

        return $solicitud;
    }

    private function ultimaConfirmada(WhatsappConversacion $conversacion): ?string
    {
        return WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)
            ->where('estado', WhatsappSolicitud::CONFIRMADA)
            ->where('updated_at', '>=', now()->subHours(WhatsappSolicitud::HORAS_DE_VIDA))
            ->latest('id_solicitud')
            ->first()?->pedido?->numero_pedido;
    }

    /**
     * RN-13: el cliente se busca por los últimos 10 dígitos de su teléfono de WhatsApp, porque en el
     * Panel se capturan con espacios, guiones o sin lada.
     */
    private function clienteDe(WhatsappConversacion $conversacion): ?Cliente
    {
        if ($conversacion->id_cliente !== null) {
            return $conversacion->cliente;
        }

        $diez = $conversacion->telefono !== null ? $this->telefonoMexicano($conversacion->telefono) : null;

        if ($diez === null) {
            return null;
        }

        $cliente = Cliente::whereRaw(
            "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(telefono, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') LIKE ?",
            ['%'.$diez],
        )->oldest('id_cliente')->first();

        if ($cliente !== null) {
            $conversacion->update(['id_cliente' => $cliente->id_cliente]);
            $conversacion->setRelation('cliente', $cliente);
        }

        return $cliente;
    }

    /** RN-39 y RN-14: el nombre se le pregunta; no se copia del perfil. */
    private function registrarCliente(WhatsappConversacion $conversacion, string $nombre, ?string $telefono): void
    {
        $telefono ??= $conversacion->telefono !== null ? $this->telefonoMexicano($conversacion->telefono) : null;

        $cliente = Cliente::create([
            'nombre' => mb_substr($nombre, 0, 255),
            'telefono' => $telefono,
            'estado' => 'Activo',
            'referencia' => 'Registrado por WhatsApp',
        ]);
        $cliente->forceFill(['origen' => Cliente::ORIGEN_WHATSAPP])->save();
        // spec tenant/035, RN-19: si el teléfono ya lo tiene otro cliente, queda por revisar.
        $this->conciliacion->asignarTelefono($cliente);

        $conversacion->update(['id_cliente' => $cliente->id_cliente]);
        $conversacion->setRelation('cliente', $cliente);
    }

    /** RN-40: la dirección de recogida más reciente del cliente, si está ubicada. */
    private function direccionGuardada(?Cliente $cliente): ?DireccionCliente
    {
        return $cliente?->direcciones()
            ->whereNotNull('latitud')
            ->whereNotNull('longitud')
            ->latest('updated_at')
            ->latest('id_direccion')
            ->first();
    }

    /**
     * La recogida queda guardada para ofrecerla la próxima vez (RN-40). Si ya existe, solo se
     * marca como la más reciente.
     */
    private function guardarDireccion(?Cliente $cliente, WhatsappSolicitud $solicitud): void
    {
        if ($cliente === null) {
            return;
        }

        $existente = $cliente->direcciones()
            ->whereBetween('latitud', [$solicitud->recogida_lat - 0.0002, $solicitud->recogida_lat + 0.0002])
            ->whereBetween('longitud', [$solicitud->recogida_lng - 0.0002, $solicitud->recogida_lng + 0.0002])
            ->first();

        if ($existente !== null) {
            $existente->touch();

            return;
        }

        $cliente->direcciones()->create([
            'alias' => 'WhatsApp',
            'calle' => mb_substr((string) $solicitud->recogida_direccion, 0, 255),
            'latitud' => $solicitud->recogida_lat,
            'longitud' => $solicitud->recogida_lng,
        ]);
    }

    /**
     * Lo anotado, en palabras, para que la IA entienda una respuesta corta.
     *
     * @return array<string, string>
     */
    private function hoja(WhatsappSolicitud $solicitud): array
    {
        return array_filter([
            'Qué se envía' => $solicitud->descripcion_paquete,
            'Para cuándo' => $solicitud->programada()
                ? $solicitud->fecha_servicio.' a las '.$solicitud->hora_desde
                : null,
            'Quien recibe' => $solicitud->destinatario_nombre,
            'Teléfono de quien recibe' => $solicitud->destinatario_telefono,
            'Entrega' => $solicitud->entrega_direccion ?? $solicitud->entrega_texto,
            'Recogida' => $solicitud->recogida_direccion ?? $solicitud->recogida_texto,
            'Paga el envío' => $solicitud->quien_paga,
            'Cobrar producto' => $solicitud->cobro_producto,
            'Importe del producto' => $solicitud->importe_producto !== null ? (string) $solicitud->importe_producto : null,
        ], fn ($valor) => $valor !== null && $valor !== '');
    }

    private function ultimaPregunta(WhatsappConversacion $conversacion): ?string
    {
        return $conversacion->mensajes()
            ->where('direccion', WhatsappMensaje::SALIENTE)
            ->where('tipo', '!=', WhatsappMensaje::TIPO_AVISO)
            ->latest('id_mensaje')
            ->value('texto');
    }

    /**
     * spec tenant/042: la respuesta fija a la duda del cliente, o vacío si no preguntó nada.
     */
    private function contestarDuda(ExtraccionPedido $extraccion, WhatsappSolicitud $solicitud): string
    {
        // RN-02: un id que no está en el archivo se ignora.
        if ($this->preguntas->existe($extraccion->preguntaFrecuente)) {
            if ($extraccion->preguntaFrecuente === self::PREGUNTA_DONDE_VA) {
                return $this->dondeVaMiEnvio($solicitud);
            }

            // RN-06: con las dos direcciones ya anotadas, el precio es el real.
            if ($extraccion->preguntaFrecuente === self::PREGUNTA_PRECIO && $solicitud->tieneRecogida() && $solicitud->tieneEntrega()
                && ($solicitud->importe_envio !== null || $this->cotizar($solicitud))) {
                return $this->frases->decir('precio_real', [
                    'precio' => $this->pesos($solicitud->importe_envio),
                    'km' => (string) $solicitud->km,
                ]);
            }

            return $this->preguntas->responder(
                $extraccion->preguntaFrecuente,
                $this->telefonoFlotilla,
                (string) (tenant()?->nombre_comercial ?? ''),
                PedidoEstadoService::PORCENTAJE_TARIFA_REGRESO,
                $this->frases->decir('contacto_sin_telefono'),
            );
        }

        // RN-07: no se inventa; se da el contacto y el bot sigue atendiendo.
        if ($extraccion->intencion === ExtraccionPedido::INTENCION_SIN_RESPUESTA) {
            return $this->frases->decir('sin_informacion', ['contacto' => $this->frases->contacto($this->telefonoFlotilla)]);
        }

        return '';
    }

    /**
     * spec tenant/043, RN-20: el enlace de los envíos en curso de quien escribe. Se contesta aunque
     * haya escrito BAJA, porque lo está pidiendo (D-13).
     */
    private function dondeVaMiEnvio(WhatsappSolicitud $solicitud): string
    {
        $seguimientos = app(SeguimientoEnlaceService::class);
        $pedidos = Pedido::whereIn('id_pedido', WhatsappSolicitud::where('id_conversacion', $solicitud->id_conversacion)
            ->whereNotNull('id_pedido')
            ->pluck('id_pedido'))
            ->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)
            ->orderBy('id_pedido')
            ->get();

        if ($pedidos->isEmpty()) {
            return $this->frases->decir('donde_va_sin_envios');
        }

        $slug = (string) tenant()?->slug;
        $enlaces = [];
        $respuestas = $pedidos->map(function (Pedido $pedido) use ($seguimientos, $slug, &$enlaces) {
            // spec tenant/043 v1.1: un programado que todavía no se publica.
            if ($pedido->estado === 'PENDIENTE' && ! $pedido->lo_antes_posible && $pedido->fecha_servicio !== null && $pedido->hora_desde !== null) {
                return $this->frases->decir('donde_va_programado', [
                    'folio' => $pedido->numero_pedido,
                    'cuando' => HoraOperacion::enPalabras($pedido->fecha_servicio->toDateString(), (string) $pedido->hora_desde),
                ]);
            }

            if (in_array($pedido->estado, self::ESTADOS_BUSCANDO, true)) {
                return $this->frases->decir('donde_va_buscando', ['folio' => $pedido->numero_pedido]);
            }

            $enlaces[] = $enlace = $seguimientos->url($slug, $seguimientos->asegurar($pedido)->clave);

            return $this->frases->decir('donde_va_enlace', ['folio' => $pedido->numero_pedido, 'enlace' => $enlace]);
        });

        if (count($enlaces) === 1) {
            $this->enlaceDeLaRespuesta = $enlaces[0];
        }

        return $respuestas->implode("\n");
    }

    /**
     * RN-62: nunca dos veces seguidas el mismo texto. Las frases ya evitan la versión anterior; esto
     * cubre las que tienen una sola. El resumen con botones se deja igual.
     */
    private function sinRepetir(RespuestaBot $respuesta): RespuestaBot
    {
        if ($respuesta->botones !== [] || $this->ultimoDelBot === null || trim($respuesta->texto) !== trim($this->ultimoDelBot)) {
            return $respuesta;
        }

        return new RespuestaBot($this->frases->decir('retomar').' '.$respuesta->texto);
    }

    private function tocaSaludar(WhatsappConversacion $conversacion): bool
    {
        return ! $conversacion->mensajes()
            ->where('direccion', WhatsappMensaje::SALIENTE)
            ->where('enviado_en', '>=', now()->subHours(self::HORAS_PARA_SALUDAR))
            ->exists();
    }

    /**
     * spec tenant/044, RN-14: el mensaje solo traía el código. Con el resumen en pantalla se vuelve
     * a mandar con el envío gratis; con un pedido a medias se repite la pregunta; sin pedido se
     * invita a hacer un envío (v1.1, RN-14a).
     */
    private function soloCodigo(?WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        if ($solicitud === null || ! $solicitud->exists) {
            return new RespuestaBot($this->frases->decir('promo_invitar', [], $this->recientesDelBot));
        }

        return $this->avanzar($solicitud, $conversacion, $cliente, '', false, []);
    }

    /** spec tenant/044 v1.1, RN-11a: antepone "¡Hola! Buenas tardes." si toca saludar. */
    private function conSaludo(WhatsappConversacion $conversacion, string $frase, ?bool $tocaSaludar = null): string
    {
        return ($tocaSaludar ?? $this->tocaSaludar($conversacion)) ? $this->frases->saludo().' '.$frase : $frase;
    }

    /** RN-11: qué contestar al código, según cómo quedó la activación. */
    private function fraseDeActivacion(ActivacionPromocion $activacion): string
    {
        $promocion = $activacion->promocion;
        $variables = [
            'codigo' => $promocion->codigo,
            'gratis' => $this->enviosGratis($promocion->envios_por_cliente),
            'quedan' => $activacion->restantes === 1 ? 'Te queda 1' : "Te quedan {$activacion->restantes}",
            'quedan_largo' => $activacion->restantes === 1 ? 'Te queda 1 envío gratis' : "Te quedan {$activacion->restantes} envíos gratis",
        ];

        return $this->frases->decir(match ($activacion->resultado) {
            ActivacionPromocion::ACTIVADA => 'promo_activada',
            ActivacionPromocion::YA_ACTIVA => 'promo_ya_activada',
            ActivacionPromocion::AGOTADA_CLIENTE => 'promo_agotada_cliente',
            default => 'promo_terminada',
        }, $variables);
    }

    private function enviosGratis(int $cantidad): string
    {
        return $cantidad === 1 ? '1 envío gratis' : "{$cantidad} envíos gratis";
    }

    /**
     * Lo que queda del mensaje sin el código ni las palabras con que se presenta ("mi código es").
     * Vacío: el mensaje era solo el código.
     */
    private function normalizarRestante(string $texto): string
    {
        $sinRelleno = preg_replace('/\b(mi|el|es|tengo|traigo|este|aqu[ií]|c[oó]digo|cup[oó]n|promo|promoci[oó]n|de|descuento)\b/iu', ' ', $texto);

        return $this->promociones->normalizar((string) $sinRelleno);
    }

    /**
     * spec tenant/044, RN-09 de las asunciones: los envíos gratis se cuentan por teléfono. Sin
     * teléfono (solo BSUID), por el usuario de WhatsApp.
     */
    private function telefonoDe(WhatsappConversacion $conversacion): string
    {
        return TelefonoMexicano::e164($conversacion->telefono) ?? 'wa:'.$conversacion->usuario_whatsapp;
    }

    private function telefonoMexicano(string $telefono): ?string
    {
        return TelefonoMexicano::diezDigitos($telefono);
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function texto(string $clave, array $variables = []): RespuestaBot
    {
        return new RespuestaBot($this->frases->decir($clave, $variables));
    }

    private function pesos(?float $importe): string
    {
        return '$'.number_format((float) $importe, 2);
    }
}

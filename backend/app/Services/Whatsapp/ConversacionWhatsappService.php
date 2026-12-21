<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Console\Commands\PublicarPedidosAgendados;
use App\Models\Tenant\AutomaticoBitacora;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\DireccionCliente;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\WhatsappBajaReceptor;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappEventoComercial;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Cliente\ConciliacionClientesService;
use App\Services\CotizacionPedidoService;
use App\Services\CreacionPedidoService;
use App\Services\GeocodificadorService;
use App\Services\ModoAutomaticoService;
use App\Services\OfertaPedidoService;
use App\Services\PedidoEstadoService;
use App\Services\PedidoNotaService;
use App\Services\Promociones\ActivacionPromocion;
use App\Services\Promociones\PromocionNoDisponible;
use App\Services\Promociones\PromocionService;
use App\Services\Seguimiento\SeguimientoEnlaceService;
use App\Services\TarifaService;
use App\Support\HoraOperacion;
use App\Support\HorarioAtencion;
use App\Support\Programacion;
use App\Support\TelefonoMexicano;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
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

    /** spec tenant/031 v1.9, RN-102. */
    public const BOTON_ENVIAR = 'sentido_enviar';

    public const BOTON_RECIBIR = 'sentido_recibir';

    /** spec tenant/048, RN-01: el tercer botón, solo con el envío de comida encendido. */
    public const BOTON_COMIDA = 'sentido_comida';

    /** spec tenant/048 §6: los botones de las preguntas de la comida. */
    public const BOTON_COMIDA_PAGADA = 'comida_pagada';

    public const BOTON_COMIDA_COBRAR = 'comida_cobrar';

    public const BOTON_PAGA_RESTAURANTE = 'paga_restaurante';

    public const BOTON_PAGA_CLIENTE = 'paga_cliente';

    public const BOTON_LISTO_YA = 'listo_ya';

    public const BOTON_LISTO_15 = 'listo_15';

    public const BOTON_LISTO_OTRO = 'listo_otro';

    public const BOTON_INDICACIONES_SI = 'indicaciones_si';

    public const BOTON_INDICACIONES_NO = 'indicaciones_no';

    /** spec tenant/048, RN-08: la dirección guardada del negocio. */
    public const BOTON_GUARDADA_SI = 'guardada_si';

    public const BOTON_GUARDADA_NO = 'guardada_no';

    /** RN-110: con un envío activo, el cliente dice si lo que escribió es un envío nuevo o sobre ese. */
    public const BOTON_NUEVO = 'envio_nuevo';

    public const BOTON_SOBRE_ENVIO = 'sobre_envio';

    /** RN-120 y RN-130: "opcion_1", "opcion_2"…; "opcion_no" si ninguna es. */
    public const PREFIJO_OPCION = 'opcion_';

    public const BOTON_OPCION_NO = 'opcion_no';

    /** spec tenant/031 v1.11, RN-153: al enviar, quién le da el paquete al repartidor. */
    public const BOTON_YO_ENTREGO = 'entrega_cliente';

    public const BOTON_OTRA_ENTREGA = 'entrega_otra';

    /** RN-107: un envío entregado sigue activo este tiempo, para pegarle lo que escriba el cliente. */
    private const HORAS_ENVIO_ACTIVO = 2;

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
    private const PASOS_DE_DIRECCION = ['entrega', 'recogida', 'recogida_ofrecida', 'entrega_ofrecida'];

    private ?string $telefonoFlotilla = null;

    /** El último texto que mandó el bot, para no repetirlo (RN-62). */
    private ?string $ultimoDelBot = null;

    /** Los dos últimos textos del bot juntos: las frases evitan ambos, para no alternar entre dos. */
    private ?string $recientesDelBot = null;

    /** spec tenant/043, RN-20: el enlace que lleva el botón "Ver mi envío" de esta respuesta. */
    private ?string $enlaceDeLaRespuesta = null;

    /** spec tenant/044, RN-13: la respuesta al código va antes de lo que siga contestando el bot. */
    private ?string $avisoDePromocion = null;

    /**
     * spec 031 v1.9, RN-115 y RN-132: lo que el bot dice del punto que acaba de ubicar ("Ubiqué
     * Sayer…", "Ojo, está cerrado ahorita"), antes de la siguiente pregunta.
     *
     * @var list<string>
     */
    private array $notasDeUbicacion = [];

    /** Lo que escribió el cliente en este turno, sin el enlace de Maps (RN-113). */
    private string $ultimoTextoDelCliente = '';

    /** spec tenant/049, RN-21: los minutos de recorrido de la última cotización. */
    private ?int $minutosCotizados = null;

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
        private readonly EnlaceMapas $enlaces,
        private readonly UbicadorDirecciones $ubicador,
        private readonly OfertaPedidoService $ofertas,
        private readonly PedidoNotaService $notas,
        private readonly VentasWhatsappService $ventas,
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
        $this->notasDeUbicacion = [];
        $respuesta = $this->responder($conversacion, $pendientes, $telefonoFlotilla);

        if ($respuesta === null) {
            return null;
        }

        if ($this->avisoDePromocion !== null && ! str_starts_with($respuesta->texto, $this->avisoDePromocion)) {
            $separador = $respuesta->botones === [] ? ' ' : "\n\n";
            $respuesta = new RespuestaBot(mb_substr($this->avisoDePromocion.$separador.$respuesta->texto, 0, 1024), $respuesta->botones, $respuesta->enlace, $respuesta->previos);
        }

        $respuesta = $this->sinRepetir($respuesta);

        // RN-20: con un solo enlace, va también como botón. Los botones de respuesta mandan.
        return $this->enlaceDeLaRespuesta !== null && $respuesta->botones === []
            ? new RespuestaBot($respuesta->texto, [], $this->enlaceDeLaRespuesta, $respuesta->previos)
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

        // RN-110: si el cliente escribe en lugar de tocar "nuevo" o "sobre el envío", se olvida la pregunta.
        if ($boton === null && $solicitud?->paso === 'nuevo_o_nota') {
            $solicitud->update(['estado' => WhatsappSolicitud::DESCARTADA]);
            $solicitud = null;
        }

        // RN-107: sin pedido a medias, lo que escriba puede ser sobre su envío en curso.
        $activo = $solicitud === null ? $this->envioActivo($conversacion) : null;

        // RN-32: un botón no pasa por la IA.
        if ($boton !== null) {
            return $this->atenderBoton($boton->boton, $solicitud, $conversacion, $cliente);
        }

        $ubicacion = $pendientes->last(fn (WhatsappMensaje $m) => $m->latitud !== null && $m->longitud !== null);
        $texto = $pendientes
            // spec 031 v1.10, RN-143: un audio pasado a texto cuenta como si el cliente lo hubiera escrito.
            ->filter(fn (WhatsappMensaje $m) => ($m->tipo === 'text' || $m->audio_estado === WhatsappMensaje::AUDIO_TRANSCRITO)
                && $m->texto !== null && trim($m->texto) !== '')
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
                // spec 031 v1.9, RN-101: si el mensaje trae más que el código, en una visita nueva ya
                // saluda la bienvenida; con el código solo, el saludo de la hora sigue yendo aquí.
                $traeMas = $ubicacion !== null || $this->normalizarRestante($this->promociones->quitarDelTexto($texto, $promocion)) !== '';
                $saludoDelCodigo = $solicitud === null && $activo === null && $traeMas ? false : $this->tocaSaludar($conversacion);
                $this->avisoDePromocion = $this->conSaludo($conversacion, $this->fraseDeActivacion(
                    $this->promociones->activar($promocion, $this->telefonoDe($conversacion), $cliente?->id_cliente),
                ), $saludoDelCodigo);
                $texto = $this->promociones->quitarDelTexto($texto, $promocion);

                if ($ubicacion === null && $this->normalizarRestante($texto) === '') {
                    return $this->soloCodigo($solicitud, $conversacion, $cliente);
                }
            }
        }

        // spec 031 v1.9, RN-113: un enlace de Google Maps se resuelve antes de la IA y no le llega.
        $enlace = $texto !== '' ? $this->enlaces->buscarEnTexto($texto) : null;
        $puntoDelEnlace = null;

        if ($enlace !== null) {
            $texto = $this->enlaces->quitarDelTexto($texto, $enlace);
            $puntoDelEnlace = $this->enlaces->resolver($enlace);
        }

        if ($ubicacion === null && $texto === '' && $enlace === null) {
            // spec 031 v1.10, RN-145: un audio que no se pudo pasar a texto lo atiende una persona; en
            // modo automático nadie va a contestar, así que se le pide otro intento al cliente.
            if ($pendientes->contains(fn (WhatsappMensaje $m) => $m->audioSinTexto())) {
                return $this->modoAutomatico->activo()
                    ? $this->texto('audio_no_escuchado')
                    : $this->pedirPersona($conversacion, 'persona_audio');
            }

            return $this->texto('solo_texto');
        }

        $this->ultimoTextoDelCliente = $texto;

        $nuevaVisita = $solicitud === null && $activo === null;
        $saludoDeHora = ! $nuevaVisita && ! $saludoDelCodigo && $this->tocaSaludar($conversacion) ? $this->frases->saludo() : null;
        $saludo = $saludoDeHora !== null ? $saludoDeHora.' ' : '';
        $reaccion = '';
        $intencion = null;
        $extraccion = null;

        if ($texto !== '') {
            try {
                $extraccion = $this->extractor->extraer(
                    $this->hoja($solicitud ?? new WhatsappSolicitud),
                    $this->ultimoDelBot,
                    $texto,
                    $saludoDeHora,
                    $solicitud?->sentido !== null ? mb_strtolower((string) $solicitud->sentido) : null,
                    $activo?->numero_pedido,
                    ConfiguracionTenant::envioComidaWhatsapp(),
                    $this->ventas->activo(),
                    match (true) {
                        $solicitud?->esPrueba() === true => 'prueba',
                        $solicitud?->esCotizacion() === true => 'cotizacion',
                        default => null,
                    },
                );
            } catch (ExtraccionFallida) {
                // RN-24: nunca silencio.
                return new RespuestaBot($saludo.$this->frases->decir('ia_fallo'));
            }

            $intencion = $extraccion->intencion;
            // spec 031 v1.9, RN-135: además del filtro de RN-61, sin nombres del pedido ni del mensaje.
            $reaccion = $this->reaccionPermitida($extraccion->reaccion, $solicitud, $cliente);

            switch ($intencion) {
                case ExtraccionPedido::INTENCION_PERSONA:
                    return $this->pedirPersona($conversacion);
                case ExtraccionPedido::INTENCION_COMPRA:
                    // RN-133: las compras por encargo las decide una persona.
                    return $this->pedirPersona($conversacion, 'compra_encargo');
                case ExtraccionPedido::INTENCION_LLAMADA:
                    return $this->pedirLlamada($conversacion, $activo ?? $this->envioActivo($conversacion));
            }
        }

        if ($activo !== null) {
            return $this->sobreEnvioActivo($conversacion, $activo, $extraccion, $texto, $ubicacion, $puntoDelEnlace, $cliente);
        }

        // spec tenant/049: bienvenida, precios, cotización, prueba, registro y retomar van antes del
        // flujo de siempre. Puede cerrar una prueba y dejar la visita como nueva (RN-45).
        if ($extraccion !== null && $this->ventas->activo()) {
            $comercial = $this->atenderVentas($conversacion, $cliente, $solicitud, $extraccion, $nuevaVisita);

            if ($comercial !== null) {
                return $comercial;
            }
        }

        if ($nuevaVisita) {
            return $this->empezarVisita($conversacion, $cliente, $extraccion, $ubicacion, $enlace, $puntoDelEnlace, $reaccion);
        }

        // D23 y RN-36: la reacción de la IA ya trae el saludo cuando tocaba, así que lo reemplaza.
        if ($reaccion !== '') {
            $saludo = $reaccion.' ';
        }

        if ($intencion === ExtraccionPedido::INTENCION_CANCELAR) {
            return $this->cancelar($solicitud);
        }

        if ($intencion === ExtraccionPedido::INTENCION_CONFIRMAR && $solicitud->estado === WhatsappSolicitud::CONFIRMANDO) {
            return $this->confirmar($solicitud, $conversacion, $cliente);
        }

        $avisos = [];
        $cambio = false;

        if ($ubicacion !== null) {
            $cambio = $this->aplicarUbicacion($solicitud, $ubicacion->latitud, $ubicacion->longitud, $avisos);
        }

        if ($enlace !== null) {
            $cambio = $this->aplicarEnlace($solicitud, $puntoDelEnlace, $extraccion, $avisos) || $cambio;
        }

        if ($extraccion !== null) {
            $cambio = $this->aplicar($solicitud, $extraccion, $texto, $conversacion, $cliente, $avisos) || $cambio;
            $cliente = $this->clienteDe($conversacion);
        }

        // spec tenant/042: la duda se contesta con texto fijo y después se retoma el pedido.
        $duda = $extraccion !== null ? $this->contestarDuda($extraccion, $solicitud) : '';

        if ($intencion === ExtraccionPedido::INTENCION_DESPEDIDA) {
            $despedida = $this->despedirse($solicitud, false, $cambio, $avisos, $saludo, $reaccion, $duda, $conversacion, $cliente);

            if ($despedida !== null) {
                return $despedida;
            }
        }

        // RN-102 y RN-104: sin sentido no hay preguntas de datos. spec tenant/049: una cotización no
        // lo necesita.
        if ($solicitud->sentido === null && ! $solicitud->esCotizacion()) {
            $solicitud->paso = 'sentido';
            $solicitud->save();

            return new RespuestaBot(
                trim(($duda !== '' ? $duda.' ' : '').$this->frases->decir($duda !== '' ? 'que_necesitas' : 'sentido_otra_vez', [], $this->recientesDelBot)),
                $this->botonesSentido($solicitud),
            );
        }

        // spec tenant/049, RN-21: la cotización en pantalla cuenta como el resumen.
        $conBotones = $solicitud->estado === WhatsappSolicitud::CONFIRMANDO || $solicitud->paso === 'cotizacion_lista';

        if ($duda !== '') {
            // RN-08: con el resumen en pantalla se contesta y se recuerdan los botones.
            if ($conBotones && ! $cambio && $avisos === []) {
                return new RespuestaBot($saludo.$duda.' '.$this->frases->decir('pulsa_boton', [], $this->recientesDelBot));
            }

            $saludo .= $duda.' ';
        }

        // Un "gracias" frente al resumen no cambia nada: se recuerdan los botones.
        if ($conBotones && ! $cambio && $avisos === []) {
            return new RespuestaBot(($reaccion !== '' ? $reaccion.' ' : '').$this->frases->decir('pulsa_boton', [], $this->recientesDelBot));
        }

        return $this->avanzar($solicitud, $conversacion, $cliente, $saludo, $cambio, $avisos, $reaccion !== '' || $duda !== '', $duda);
    }

    /**
     * spec 031 v1.9, RN-100 a RN-103: el primer mensaje de una visita es solo el saludo (que rota);
     * el segundo pregunta qué necesita con los botones Enviar / Recibir, salvo que el mensaje ya lo
     * diga. Antes del saludo, el aviso del número nuevo (RN-140); con el segundo, el aviso de que no
     * hay motos (RN-139).
     */
    private function empezarVisita(WhatsappConversacion $conversacion, ?Cliente $cliente, ?ExtraccionPedido $extraccion, ?WhatsappMensaje $ubicacion, ?string $enlace, ?array $puntoDelEnlace, string $reaccion = ''): RespuestaBot
    {
        $aviso = $this->avisoNumeroNuevo($conversacion);
        $intencion = $extraccion?->intencion;

        // RN-77: quien solo se despide recibe la despedida (o la respuesta a su duda), sin saludo ni botones.
        if ($intencion === ExtraccionPedido::INTENCION_DESPEDIDA && ! $extraccion->traeDatos()) {
            $duda = $this->contestarDuda($extraccion, new WhatsappSolicitud);
            $texto = $duda !== '' ? $duda : ($reaccion !== '' ? $reaccion : $this->frases->decir('despedida', [], $this->recientesDelBot));

            return (new RespuestaBot($texto))->conPrevios(array_values(array_filter([$aviso])));
        }

        $conversacion->increment('visitas');
        $previos = array_values(array_filter([
            $aviso,
            $this->frases->saludoDeVisita((int) $conversacion->visitas, $this->primerNombre($cliente), (string) (tenant()?->nombre_comercial ?? '')),
        ]));

        $solicitud = new WhatsappSolicitud(['id_conversacion' => $conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA]);
        $avisos = [];
        $cambio = false;

        if ($ubicacion !== null) {
            $cambio = $this->aplicarUbicacion($solicitud, $ubicacion->latitud, $ubicacion->longitud, $avisos);
        }

        if ($enlace !== null) {
            $cambio = $this->aplicarEnlace($solicitud, $puntoDelEnlace, $extraccion, $avisos) || $cambio;
        }

        if ($extraccion !== null) {
            $cambio = $this->aplicar($solicitud, $extraccion, '', $conversacion, $cliente, $avisos) || $cambio;
            $cliente = $this->clienteDe($conversacion);
        }

        $duda = $extraccion !== null ? $this->contestarDuda($extraccion, $solicitud) : '';

        // RN-77: una despedida con datos los anota sin preguntar lo que falta.
        if ($intencion === ExtraccionPedido::INTENCION_DESPEDIDA) {
            $despedida = $this->despedirse($solicitud, true, $cambio, $avisos, $reaccion, $reaccion, $duda, $conversacion, $cliente);

            if ($despedida !== null) {
                return $despedida->conPrevios($previos);
            }
        }

        $sinMotos = $this->ofertas->hayConductoresDisponibles() ? '' : $this->frases->decir('sin_motos');
        $antes = trim(implode(' ', array_filter([$duda, $sinMotos])));

        // RN-103: si el mensaje ya dijo si envía o recibe, no hacen falta los botones.
        if ($solicitud->sentido !== null) {
            return $this->avanzar($solicitud, $conversacion, $cliente, $antes !== '' ? $antes.' ' : '', $cambio, $avisos, $antes !== '', $duda)->conPrevios($previos);
        }

        $solicitud->paso = 'sentido';
        $solicitud->save();

        return new RespuestaBot(
            trim(($antes !== '' ? $antes.' ' : '').$this->frases->decir('que_necesitas', [], $this->recientesDelBot)),
            $this->botonesSentido(),
            null,
            $previos,
        );
    }

    /**
     * spec tenant/049: lo comercial de un mensaje escrito. `null` si sigue el flujo de siempre. Puede
     * cerrar la prueba o cotización abierta y dejar la visita como nueva (RN-45).
     */
    private function atenderVentas(WhatsappConversacion $conversacion, ?Cliente $cliente, ?WhatsappSolicitud &$solicitud, ExtraccionPedido $e, bool &$nuevaVisita): ?RespuestaBot
    {
        $this->ventas->recordarTipo($conversacion, $e->tipoCliente);

        if ($cliente === null) {
            $this->ventas->marcarProspecto($conversacion);

            // v1.2, RN-29 bis: lo que diga de sí mismo va a la ficha, salvo con un envío real a
            // medias o con el registro corto esperando un dato (lo atiende seguirRegistro()).
            if (($solicitud === null || $solicitud->esComercial()) && $conversacion->paso_comercial === null) {
                $this->ventas->recordarNombreYNegocio($conversacion, $e);
            }
        }

        // RN-36 y RN-37: el registro corto espera el nombre o una corrección.
        if ($conversacion->paso_comercial !== null) {
            $registro = $this->seguirRegistro($conversacion, $cliente, $e);

            if ($registro !== null) {
                return $registro;
            }
        }

        if ($solicitud !== null && $solicitud->esComercial()) {
            return $this->ventasEnHojaComercial($conversacion, $cliente, $solicitud, $e, $nuevaVisita);
        }

        // RN-04: con un envío real a medias se sigue con él; el precio lo contesta contestarDuda().
        if ($solicitud !== null) {
            return null;
        }

        return $this->ventasSinHoja($conversacion, $cliente, $e);
    }

    /**
     * spec tenant/049, RN-23, RN-28, RN-43 a RN-45: un mensaje con una prueba o cotización abierta.
     */
    private function ventasEnHojaComercial(WhatsappConversacion $conversacion, ?Cliente $cliente, ?WhatsappSolicitud &$solicitud, ExtraccionPedido $e, bool &$nuevaVisita): ?RespuestaBot
    {
        // RN-45: ya quiere un envío de verdad; la prueba o cotización se cierra.
        if ($e->intencion === ExtraccionPedido::INTENCION_ENVIO_REAL) {
            $this->ventas->cerrarHoja($solicitud, WhatsappSolicitud::DESCARTADA);
            $solicitud = null;
            $nuevaVisita = true;

            return null;
        }

        // RN-43: regresa otro día (o pide otra prueba con una abierta, RN-28): se le ofrece retomarla.
        $regresa = $solicitud->paso !== 'retomar'
            && $solicitud->updated_at !== null
            && $solicitud->updated_at->lt(now()->subHours(WhatsappSolicitud::HORAS_DE_VIDA));

        if ($regresa || ($e->intencion === ExtraccionPedido::INTENCION_PRUEBA && $solicitud->esPrueba())) {
            $duda = $this->contestarDuda($e, $solicitud);
            $solicitud->paso = 'retomar';
            $solicitud->save();
            $oferta = $this->ventas->ofrecerRetomar($conversacion, $solicitud);

            return $duda !== '' ? new RespuestaBot($duda."\n\n".$oferta->texto, $oferta->botones) : $oferta;
        }

        // De la prueba a cotizar, o al revés.
        if ($e->intencion === ExtraccionPedido::INTENCION_COTIZAR && $solicitud->esPrueba()) {
            $this->ventas->cerrarHoja($solicitud, WhatsappSolicitud::DESCARTADA);

            return $this->iniciarCotizacion($conversacion, $cliente, $e);
        }

        if ($e->intencion === ExtraccionPedido::INTENCION_PRUEBA && $solicitud->esCotizacion()) {
            $this->ventas->cerrarHoja($solicitud, WhatsappSolicitud::DESCARTADA);

            return $this->iniciarPrueba($conversacion, $cliente);
        }

        // RN-23: frente a la cotización, "sí, pídelo" la vuelve un envío real.
        if ($solicitud->esCotizacion() && $solicitud->paso === 'cotizacion_lista' && ! $e->traeDatos()
            && in_array($e->intencion, [ExtraccionPedido::INTENCION_CONFIRMAR, ExtraccionPedido::INTENCION_PEDIDO], true)) {
            return $this->pedirCotizado($solicitud, $conversacion, $cliente);
        }

        return null;
    }

    /**
     * spec tenant/049, RN-06 a RN-11, RN-15, RN-18, RN-27 y RN-36: un mensaje sin hoja abierta.
     */
    private function ventasSinHoja(WhatsappConversacion $conversacion, ?Cliente $cliente, ExtraccionPedido $e): ?RespuestaBot
    {
        switch ($e->intencion) {
            case ExtraccionPedido::INTENCION_PRUEBA:
                return $this->iniciarPrueba($conversacion, $cliente);
            case ExtraccionPedido::INTENCION_COTIZAR:
                return $this->iniciarCotizacion($conversacion, $cliente, $e);
            case ExtraccionPedido::INTENCION_REGISTRARSE:
                return $this->comenzar($conversacion, $cliente);
        }

        // RN-15: los precios con sus botones, a cualquiera que no está armando un envío.
        if ($e->preguntaFrecuente === self::PREGUNTA_PRECIO && ! $e->traeDatos()) {
            $precios = $this->ventas->precios();

            if ($precios !== null) {
                $this->ventas->registrar($conversacion, WhatsappEventoComercial::PIDIO_PRECIOS);
                $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INFORMADO);

                return new RespuestaBot($this->conSaludo($conversacion, $precios->texto), $precios->botones);
            }
        }

        // RN-08: un cliente sigue con el flujo de siempre. RN-07: quien ya pide un envío, también.
        if ($cliente !== null || $e->traeDatos() || $e->sentido !== ExtraccionPedido::NO_DICHO
            || in_array($e->intencion, [ExtraccionPedido::INTENCION_PEDIDO, ExtraccionPedido::INTENCION_DESPEDIDA, ExtraccionPedido::INTENCION_ENVIO_REAL], true)) {
            return null;
        }

        // RN-09.
        if ($e->preguntaFrecuente === 'como_funciona') {
            $this->ventas->registrar($conversacion, WhatsappEventoComercial::PIDIO_INFORMACION);
            $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INFORMADO);
            $explicacion = $this->ventas->comoFunciona();

            return new RespuestaBot($this->conSaludo($conversacion, $explicacion->texto), $explicacion->botones);
        }

        // RN-10 y RN-40: otra duda se contesta y se cierra con los botones que tocan.
        $duda = $this->contestarDuda($e, new WhatsappSolicitud(['id_conversacion' => $conversacion->id_conversacion]));

        if ($duda !== '') {
            $despuesDePrueba = in_array($conversacion->estado_comercial, [WhatsappConversacion::ESTADO_PRUEBA_COMPLETADA, WhatsappConversacion::ESTADO_INTERESADO], true);
            $cierre = $despuesDePrueba
                ? $this->ventas->invitarAComenzar()
                : new RespuestaBot($this->frases->decir('venta_algo_mas', [], $this->recientesDelBot), $this->ventas->botonesBienvenida());

            return new RespuestaBot($this->conSaludo($conversacion, $duda)."\n\n".$cierre->texto, $cierre->botones);
        }

        // RN-06: la bienvenida comercial, completa solo si el bot no le ha hablado hace rato.
        $aviso = $this->avisoNumeroNuevo($conversacion);

        return $this->ventas->bienvenida($this->tocaSaludar($conversacion), $this->recientesDelBot)
            ->conPrevios(array_values(array_filter([$aviso])));
    }

    /**
     * spec tenant/049, RN-36 y RN-37: el nombre o la corrección que espera el registro corto. `null`
     * si el mensaje habla de otra cosa: el registro se deja.
     */
    private function seguirRegistro(WhatsappConversacion $conversacion, ?Cliente $cliente, ExtraccionPedido $e): ?RespuestaBot
    {
        $paso = $conversacion->paso_comercial;

        if ($cliente !== null || $e->preguntaFrecuente !== '' || in_array($e->intencion, [
            ExtraccionPedido::INTENCION_PRUEBA, ExtraccionPedido::INTENCION_COTIZAR, ExtraccionPedido::INTENCION_DESPEDIDA,
            ExtraccionPedido::INTENCION_ENVIO_REAL, ExtraccionPedido::INTENCION_SIN_RESPUESTA,
        ], true)) {
            $conversacion->update(['paso_comercial' => null]);

            return null;
        }

        $texto = trim($this->ultimoTextoDelCliente);

        if ($paso === WhatsappConversacion::PASO_REGISTRO_NOMBRE) {
            $nombre = $e->nombreCliente !== '' ? $e->nombreCliente
                : (mb_strlen($texto) <= 60 && preg_match('/\d/', $texto) !== 1 ? $texto : '');

            if ($nombre === '') {
                return $this->texto('registro_pide_nombre');
            }

            $conversacion->update(['nombre_contacto' => mb_substr($nombre, 0, 120), 'paso_comercial' => null]);

            return $this->ventas->registroCorto($conversacion);
        }

        $cambios = array_filter([
            'nombre_contacto' => $e->nombreCliente !== '' ? mb_substr($e->nombreCliente, 0, 120) : null,
            'nombre_negocio' => $e->nombreNegocio !== '' ? mb_substr($e->nombreNegocio, 0, 120) : null,
        ]);
        $direccion = $e->recogidaDireccion !== '' ? $e->recogidaDireccion : $e->entregaDireccion;

        if ($direccion !== '' || $e->recogidaLugar !== '') {
            $hoja = new WhatsappSolicitud(['modo' => WhatsappSolicitud::COTIZACION]);
            $avisos = [];

            if ($this->aplicarPunto($hoja, 'recogida', $direccion, $e->recogidaEntreCalles, $e->recogidaLugar, $e->recogidaZona, $avisos)) {
                $cambios += [
                    'recogida_direccion' => mb_substr((string) $hoja->recogida_direccion, 0, 255),
                    'recogida_lat' => $hoja->recogida_lat,
                    'recogida_lng' => $hoja->recogida_lng,
                ];
            } elseif ($avisos !== []) {
                return new RespuestaBot((string) reset($avisos));
            }
        }

        if ($cambios === []) {
            return $this->texto('registro_no_entendi');
        }

        $conversacion->update([...$cambios, 'paso_comercial' => null]);

        return $this->ventas->registroCorto($conversacion);
    }

    /** spec tenant/049: los botones de la bienvenida, la cotización, la prueba, el registro y retomar. */
    private function atenderBotonDeVentas(string $boton, ?WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        // RN-01: un botón viejo con el interruptor ya apagado.
        if (! $this->ventas->activo()) {
            return $this->texto('sin_pendiente');
        }

        if ($cliente === null) {
            $this->ventas->marcarProspecto($conversacion);
        }

        // Tocar cualquier otro botón deja el registro que esperaba un dato.
        if ($conversacion->paso_comercial !== null && $boton !== VentasWhatsappService::BOTON_REGISTRO_SI) {
            $conversacion->update(['paso_comercial' => null]);
        }

        $comercial = $solicitud !== null && $solicitud->esComercial() ? $solicitud : null;

        switch ($boton) {
            case VentasWhatsappService::BOTON_COMO_FUNCIONA:
                $this->ventas->registrar($conversacion, WhatsappEventoComercial::PIDIO_INFORMACION);
                $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INFORMADO);

                return $this->ventas->comoFunciona();

            case VentasWhatsappService::BOTON_PRECIOS:
                $this->ventas->registrar($conversacion, WhatsappEventoComercial::PIDIO_PRECIOS);
                $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INFORMADO);

                return $this->ventas->precios() ?? new RespuestaBot($this->preguntas->responder(
                    self::PREGUNTA_PRECIO,
                    $this->telefonoFlotilla,
                    (string) (tenant()?->nombre_comercial ?? ''),
                    PedidoEstadoService::PORCENTAJE_TARIFA_REGRESO,
                    $this->frases->decir('contacto_sin_telefono'),
                ), [VentasWhatsappService::BOTON_COTIZAR => 'Cotizar un envío', VentasWhatsappService::BOTON_PEDIR => 'Pedir un envío']);

            case VentasWhatsappService::BOTON_PRUEBA:
                // RN-28: con una prueba a medias, se ofrece retomarla.
                if ($comercial?->esPrueba() === true) {
                    $comercial->update(['paso' => 'retomar']);

                    return $this->ventas->ofrecerRetomar($conversacion, $comercial);
                }

                return $this->iniciarPrueba($conversacion, $cliente);

            case VentasWhatsappService::BOTON_OTRA_PREGUNTA:
                return $this->texto('venta_otra_pregunta');

            case VentasWhatsappService::BOTON_COTIZAR:
                return $this->iniciarCotizacion($conversacion, $cliente, null);

            case VentasWhatsappService::BOTON_PEDIR:
                // RN-17: un envío real desde el principio.
                $this->descartarAbiertas($conversacion);
                WhatsappSolicitud::create([
                    'id_conversacion' => $conversacion->id_conversacion,
                    'estado' => WhatsappSolicitud::ABIERTA,
                    'paso' => 'sentido',
                ]);

                return new RespuestaBot($this->frases->decir('que_necesitas', [], $this->recientesDelBot), $this->botonesSentido());

            case VentasWhatsappService::BOTON_PEDIR_COTIZADO:
                return $comercial?->esCotizacion() === true
                    ? $this->pedirCotizado($comercial, $conversacion, $cliente)
                    : $this->texto('sin_pendiente');

            case VentasWhatsappService::BOTON_OTRA_DIRECCION:
                // RN-22: otra entrega con la misma recogida.
                if ($comercial?->esCotizacion() !== true) {
                    return $this->texto('sin_pendiente');
                }

                $this->limpiarPunto($comercial, 'entrega');
                $comercial->fill(['entrega_texto' => null, 'paso' => 'entrega', 'estado' => WhatsappSolicitud::ABIERTA])->save();

                return $this->texto('cotizar_otra_entrega');

            case VentasWhatsappService::BOTON_SOLO_COTIZABA:
                if ($comercial?->esCotizacion() === true) {
                    $this->ventas->cerrarHoja($comercial, WhatsappSolicitud::CANCELADA);
                }

                return $this->ventas->soloCotizaba($conversacion);

            case VentasWhatsappService::BOTON_COMENZAR:
                return $this->comenzar($conversacion, $cliente);

            case VentasWhatsappService::BOTON_DUDAS:
                $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INTERESADO);

                return $this->texto('venta_dudas');

            case VentasWhatsappService::BOTON_SOLO_INFO:
                return $this->ventas->soloInformacion($conversacion);

            case VentasWhatsappService::BOTON_REGISTRO_SI:
                return $this->registrarDesdeLaFicha($conversacion, $cliente);

            case VentasWhatsappService::BOTON_REGISTRO_CORREGIR:
                $conversacion->update(['paso_comercial' => WhatsappConversacion::PASO_REGISTRO_CORREGIR]);

                return $this->texto('registro_corregir');

            case VentasWhatsappService::BOTON_PRIMER_ENVIO:
                return $this->primerEnvioReal($conversacion, $cliente);

            case VentasWhatsappService::BOTON_MAS_TARDE:
                return $this->texto('venta_mas_tarde');

            case VentasWhatsappService::BOTON_RETOMAR_SI:
                // RN-44: la pregunta pendiente o el resumen, con el precio otra vez.
                if ($comercial === null) {
                    return $this->texto('sin_pendiente');
                }

                $this->olvidarPrecio($comercial);

                return $this->avanzar($comercial, $conversacion, $cliente, '', false, []);

            case VentasWhatsappService::BOTON_RETOMAR_OTRO:
                if ($comercial === null) {
                    return $this->iniciarPrueba($conversacion, $cliente);
                }

                $eraPrueba = $comercial->esPrueba();
                $this->ventas->cerrarHoja($comercial, WhatsappSolicitud::DESCARTADA);

                return $eraPrueba ? $this->iniciarPrueba($conversacion, $cliente) : $this->iniciarCotizacion($conversacion, $cliente, null);

            default: // BOTON_RETOMAR_NO
                return $this->texto('retomar_no');
        }
    }

    /**
     * spec tenant/049, RN-27: abre la hoja de la prueba y pregunta qué quiere simular. Lo que tuviera
     * abierto se cierra para que no quede escondido detrás de la prueba.
     */
    private function iniciarPrueba(WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        $this->descartarAbiertas($conversacion);

        $solicitud = WhatsappSolicitud::create([
            'id_conversacion' => $conversacion->id_conversacion,
            'estado' => WhatsappSolicitud::ABIERTA,
            'modo' => WhatsappSolicitud::SIMULACION,
            'paso' => 'sentido',
            'nombre_contacto' => $conversacion->nombre_contacto ?? $cliente?->nombre,
            'nombre_negocio' => $conversacion->nombre_negocio ?? ($cliente?->nombre_negocio !== '' ? $cliente?->nombre_negocio : null),
        ]);

        $this->ventas->registrar($conversacion, WhatsappEventoComercial::PRUEBA_INICIADA);
        $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_EN_PRUEBA);

        return new RespuestaBot($this->frases->decir('prueba_inicio'), $this->botonesSentido($solicitud));
    }

    /**
     * spec tenant/049, RN-18: abre la hoja de la cotización con las direcciones que ya traiga el
     * mensaje y pregunta lo que falte.
     */
    private function iniciarCotizacion(WhatsappConversacion $conversacion, ?Cliente $cliente, ?ExtraccionPedido $e): RespuestaBot
    {
        $this->descartarAbiertas($conversacion);
        $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INFORMADO);

        $solicitud = new WhatsappSolicitud([
            'id_conversacion' => $conversacion->id_conversacion,
            'estado' => WhatsappSolicitud::ABIERTA,
            'modo' => WhatsappSolicitud::COTIZACION,
        ]);
        $avisos = [];
        $cambio = false;

        if ($e !== null) {
            $cambio = $this->aplicarPunto($solicitud, 'recogida', $e->recogidaDireccion, $e->recogidaEntreCalles, $e->recogidaLugar, $e->recogidaZona, $avisos);
            $cambio = $this->aplicarPunto($solicitud, 'entrega', $e->entregaDireccion, $e->entregaEntreCalles, $e->entregaLugar, $e->entregaZona, $avisos) || $cambio;
        }

        return $this->avanzar($solicitud, $conversacion, $cliente, '', $cambio, $avisos);
    }

    /** spec tenant/049, RN-21: el precio de la cotización, con sus botones. */
    private function responderCotizacion(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion): RespuestaBot
    {
        // Siempre se cotiza de nuevo: así salen los minutos y el precio está al día.
        if (! $this->cotizar($solicitud)) {
            $solicitud->save();

            return $this->texto('sin_precio', ['contacto' => $this->frases->contacto($this->telefonoFlotilla)]);
        }

        $solicitud->paso = 'cotizacion_lista';
        $solicitud->estado = WhatsappSolicitud::ABIERTA;
        $solicitud->save();

        $conversacion->increment('cotizaciones');
        $this->ventas->recordarDeLaHoja($conversacion, $solicitud);
        $this->ventas->registrar($conversacion, WhatsappEventoComercial::COTIZO);
        $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INFORMADO);

        return $this->ventas->cotizacion($solicitud, $this->minutosCotizados);
    }

    /**
     * spec tenant/049, RN-23: la cotización se vuelve un envío real con las dos direcciones y sigue
     * el flujo de siempre.
     */
    private function pedirCotizado(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        $solicitud->modo = WhatsappSolicitud::REAL;
        $solicitud->estado = WhatsappSolicitud::ABIERTA;

        if ($solicitud->sentido === null) {
            $solicitud->paso = 'sentido';
            $solicitud->save();

            return new RespuestaBot($this->frases->decir('que_necesitas', [], $this->recientesDelBot), $this->botonesSentido());
        }

        return $this->avanzar($solicitud, $conversacion, $cliente, '', false, []);
    }

    /**
     * spec tenant/049, RN-31, RN-34 y RN-35: la prueba confirmada. Solo se actualizan la ficha y la
     * bitácora; los datos de quien recibe se borran de la hoja.
     */
    private function completarPrueba(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion): RespuestaBot
    {
        $this->ventas->recordarDeLaHoja($conversacion, $solicitud);
        $conversacion->increment('pruebas_completadas');
        $conversacion->update(['estado_comercial' => WhatsappConversacion::ESTADO_PRUEBA_COMPLETADA]);
        $this->ventas->registrar($conversacion, WhatsappEventoComercial::PRUEBA_COMPLETADA, null, $solicitud->sentido);

        $respuesta = $this->ventas->felicidades($conversacion, $solicitud);

        $this->ventas->borrarDatosDeOtros($solicitud);
        $solicitud->estado = WhatsappSolicitud::CONFIRMADA;
        $solicitud->save();

        return $respuesta;
    }

    /** spec tenant/049, RN-36: "Quiero comenzar". */
    private function comenzar(WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        $this->ventas->avanzarEstado($conversacion, WhatsappConversacion::ESTADO_INTERESADO);

        if ($cliente !== null) {
            return $this->ventas->primerEnvio('ya_registrado');
        }

        if (trim((string) $conversacion->nombre_contacto) === '') {
            $conversacion->update(['paso_comercial' => WhatsappConversacion::PASO_REGISTRO_NOMBRE]);

            return $this->texto('registro_pide_nombre');
        }

        return $this->ventas->registroCorto($conversacion);
    }

    /**
     * spec tenant/049, RN-38: crea el cliente con los datos que confirmó, con su negocio y su
     * dirección guardada, y ofrece el primer envío real.
     */
    private function registrarDesdeLaFicha(WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        $conversacion->update(['paso_comercial' => null]);

        if ($cliente !== null) {
            return $this->ventas->primerEnvio('ya_registrado');
        }

        $nombre = trim((string) $conversacion->nombre_contacto);

        if ($nombre === '') {
            $conversacion->update(['paso_comercial' => WhatsappConversacion::PASO_REGISTRO_NOMBRE]);

            return $this->texto('registro_pide_nombre');
        }

        $this->registrarCliente($conversacion, $nombre, null);
        $cliente = $this->clienteDe($conversacion);
        $negocio = trim((string) $conversacion->nombre_negocio);

        if ($cliente !== null && $negocio !== '') {
            $cliente->forceFill(['nombre_negocio' => mb_substr($negocio, 0, 120)])->save();
        }

        if ($cliente !== null && $conversacion->tieneRecogidaRecordada()) {
            $cliente->direcciones()->create([
                'alias' => $negocio !== '' ? mb_substr($negocio, 0, 120) : 'WhatsApp',
                'calle' => mb_substr((string) $conversacion->recogida_direccion, 0, 255),
                'latitud' => $conversacion->recogida_lat,
                'longitud' => $conversacion->recogida_lng,
            ]);
        }

        if ($conversacion->pruebas_completadas > 0 && ! $this->ventas->yaRegistro($conversacion, WhatsappEventoComercial::REGISTRO_TRAS_PRUEBA)) {
            $this->ventas->registrar($conversacion, WhatsappEventoComercial::REGISTRO_TRAS_PRUEBA);
        }

        return $this->ventas->primerEnvio('registro_listo');
    }

    /**
     * spec tenant/049, RN-39: un envío real nuevo con el sentido de la última prueba. La prueba nunca
     * se convierte en envío real.
     */
    private function primerEnvioReal(WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        $this->descartarAbiertas($conversacion);

        $sentido = WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)
            ->where('modo', WhatsappSolicitud::SIMULACION)
            ->where('estado', WhatsappSolicitud::CONFIRMADA)
            ->latest('id_solicitud')
            ->value('sentido');

        if ($sentido === WhatsappSolicitud::COMIDA && ! ConfiguracionTenant::envioComidaWhatsapp()) {
            $sentido = WhatsappSolicitud::ENVIAR;
        }

        $solicitud = new WhatsappSolicitud([
            'id_conversacion' => $conversacion->id_conversacion,
            'estado' => WhatsappSolicitud::ABIERTA,
            'sentido' => $sentido,
        ]);

        if ($sentido === null) {
            $solicitud->paso = 'sentido';
            $solicitud->save();

            return new RespuestaBot($this->frases->decir('que_necesitas', [], $this->recientesDelBot), $this->botonesSentido());
        }

        return $this->avanzar($solicitud, $conversacion, $cliente, '', false, []);
    }

    /** spec tenant/049: antes de abrir otra hoja, las abiertas se cierran (las de prueba, con su abandono). */
    private function descartarAbiertas(WhatsappConversacion $conversacion): void
    {
        WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)
            ->whereIn('estado', [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO])
            ->get()
            ->each(fn (WhatsappSolicitud $abierta) => $abierta->esComercial()
                ? $this->ventas->cerrarHoja($abierta, WhatsappSolicitud::DESCARTADA)
                : $abierta->update(['estado' => WhatsappSolicitud::DESCARTADA]));
    }

    /**
     * spec 031 v1.9, RN-107 a RN-110: con un envío activo, lo que escribe el cliente es para ese envío.
     */
    private function sobreEnvioActivo(WhatsappConversacion $conversacion, Pedido $activo, ?ExtraccionPedido $extraccion, string $texto, ?WhatsappMensaje $ubicacion, ?array $puntoDelEnlace, ?Cliente $cliente): RespuestaBot
    {
        $intencion = $extraccion?->intencion;
        $terminado = in_array($activo->estado, PedidoEstadoService::ESTADOS_FINALES, true);

        // RN-109: un "gracias", "ok" o 👍 después de confirmar o de un aviso es despedida.
        if ($intencion === ExtraccionPedido::INTENCION_DESPEDIDA
            || ($intencion === ExtraccionPedido::INTENCION_SALUDO && ! $this->esSaludo($texto))) {
            return $this->texto('despedida');
        }

        // Un "hola" con el envío ya entregado empieza otra visita; con el envío en curso, se le recuerda.
        if ($intencion === ExtraccionPedido::INTENCION_SALUDO) {
            if ($terminado) {
                return $this->empezarVisita($conversacion, $cliente, $extraccion, null, null, null);
            }

            return $this->texto('envio_en_curso', ['folio' => (string) $activo->numero_pedido]);
        }

        if ($extraccion !== null) {
            $duda = $this->contestarDuda($extraccion, new WhatsappSolicitud(['id_conversacion' => $conversacion->id_conversacion]));

            if ($duda !== '') {
                return new RespuestaBot($duda);
            }
        }

        // RN-110: si pide otro envío, se pregunta si es nuevo o sobre el que va en curso.
        if ($intencion === ExtraccionPedido::INTENCION_PEDIDO) {
            WhatsappSolicitud::create([
                'id_conversacion' => $conversacion->id_conversacion,
                'estado' => WhatsappSolicitud::ABIERTA,
                'paso' => 'nuevo_o_nota',
                'opciones' => ['nota' => mb_substr($texto, 0, PedidoNota::MAX_TEXTO)],
            ]);

            return new RespuestaBot(
                $this->frases->decir('nuevo_o_sobre_envio', ['folio' => (string) $activo->numero_pedido]),
                [self::BOTON_NUEVO => 'Envío nuevo', self::BOTON_SOBRE_ENVIO => 'Es sobre el envío'],
            );
        }

        $punto = $ubicacion !== null
            ? ['lat' => (float) $ubicacion->latitud, 'lng' => (float) $ubicacion->longitud]
            : ($puntoDelEnlace !== null ? ['lat' => $puntoDelEnlace['lat'], 'lng' => $puntoDelEnlace['lng']] : null);
        $nota = trim(implode(' ', array_filter([
            $texto,
            $punto !== null ? "Ubicación: https://www.google.com/maps?q={$punto['lat']},{$punto['lng']}" : null,
        ])));

        return $this->anotarEnEnvio($activo, $nota);
    }

    /** RN-108: la nota se guarda en el pedido y el bot dice a quién le llega. */
    private function anotarEnEnvio(Pedido $pedido, string $nota): RespuestaBot
    {
        if ($nota !== '') {
            $this->notas->agregar($pedido, $nota, PedidoNota::CLIENTE);
        }

        $folio = ['folio' => (string) $pedido->numero_pedido];

        return match (true) {
            in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true) => $this->texto('nota_envio_entregado', $folio),
            $pedido->id_conductor !== null => $this->texto('nota_al_repartidor', $folio),
            default => $this->texto('nota_anotada', $folio),
        };
    }

    /**
     * RN-111: "llámenme" sí se promete, porque hay personas que llaman. Queda marcado en la bandeja y,
     * con un envío, como nota. El bot no se pausa.
     */
    private function pedirLlamada(WhatsappConversacion $conversacion, ?Pedido $pedido): RespuestaBot
    {
        $conversacion->update(['pide_llamada_en' => now()]);

        if ($pedido !== null && ! in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true)) {
            $this->notas->agregar($pedido, $this->frases->decir('nota_llamada'), PedidoNota::CLIENTE);
        }

        return $this->texto('llamada');
    }

    /**
     * RN-107: el envío más reciente de la conversación que no ha terminado, o que se entregó hace
     * menos de 2 horas.
     */
    private function envioActivo(WhatsappConversacion $conversacion): ?Pedido
    {
        return Pedido::whereIn('id_pedido', WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)
            ->whereNotNull('id_pedido')
            ->pluck('id_pedido'))
            ->where(fn ($q) => $q->whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)
                ->orWhere(fn ($q2) => $q2->where('estado', 'ENTREGADO')->where('updated_at', '>=', now()->subHours(self::HORAS_ENVIO_ACTIVO))))
            ->latest('id_pedido')
            ->first();
    }

    /**
     * RN-140: el aviso del número nuevo, una vez por teléfono, mientras la flotilla lo tenga prendido
     * y no haya pasado la fecha de fin. Solo a quien escribe por primera vez.
     */
    private function avisoNumeroNuevo(WhatsappConversacion $conversacion): ?string
    {
        if (ConfiguracionTenant::obtener(ConfiguracionTenant::AVISO_NUMERO_NUEVO, 'No') !== 'Si' || $conversacion->aviso_numero_en !== null) {
            return null;
        }

        $hasta = ConfiguracionTenant::obtener(ConfiguracionTenant::AVISO_NUMERO_NUEVO_HASTA);

        if ($hasta !== null && $hasta !== '' && now()->setTimezone(HoraOperacion::zona())->toDateString() > $hasta) {
            return null;
        }

        // Solo la primera vez que escribe: una conversación con mensajes del bot ya conoce el número.
        $yaLeEscribimos = $conversacion->mensajes()->where('direccion', WhatsappMensaje::SALIENTE)->exists();
        $conversacion->update(['aviso_numero_en' => now()]);

        if ($yaLeEscribimos) {
            return null;
        }

        $texto = ConfiguracionTenant::obtener(ConfiguracionTenant::AVISO_NUMERO_NUEVO_TEXTO);

        return $texto !== null && trim($texto) !== '' ? trim($texto) : $this->frases->decir('aviso_numero_nuevo');
    }

    /**
     * RN-102; con el envío de comida encendido, el tercer botón (spec tenant/048, RN-01).
     *
     * @return array<string, string>
     */
    private function botonesSentido(?WhatsappSolicitud $solicitud = null): array
    {
        // spec tenant/049, RN-27: en una prueba, los mismos ids con los títulos de la prueba.
        if ($solicitud?->esPrueba() === true) {
            return $this->ventas->botonesDePrueba(self::BOTON_ENVIAR, self::BOTON_RECIBIR, self::BOTON_COMIDA);
        }

        $botones = [self::BOTON_ENVIAR => '📦 Enviar algo', self::BOTON_RECIBIR => '🛵 Recibir algo'];

        if (ConfiguracionTenant::envioComidaWhatsapp()) {
            $botones[self::BOTON_COMIDA] = '🍔 Enviar comida';
        }

        return $botones;
    }

    private function primerNombre(?Cliente $cliente): ?string
    {
        $nombre = trim((string) $cliente?->nombre);

        return $nombre === '' ? null : explode(' ', $nombre)[0];
    }

    /** "Hola", "buenas tardes": un saludo de verdad, no un "ok" ni un "gracias". */
    private function esSaludo(string $texto): bool
    {
        return preg_match('/^\s*(hola|buen[oa]s|qu[eé] tal|holi)/iu', $texto) === 1;
    }

    /**
     * spec 031 v1.9, RN-135: la reacción no sale si nombra a alguien. Al cliente solo lo nombra el
     * servidor, con el nombre de su registro. Una palabra con mayúscula a media oración suele ser un
     * nombre; también se buscan los nombres que ya están en el pedido.
     */
    private function reaccionPermitida(string $reaccion, ?WhatsappSolicitud $solicitud, ?Cliente $cliente): string
    {
        if ($reaccion === '' || preg_match('/[^.!?¡¿\s]\s+\p{Lu}\p{Ll}+/u', $reaccion) === 1) {
            return '';
        }

        $conocidos = array_filter([$solicitud?->destinatario_nombre, $solicitud?->contacto_recogida_nombre, $cliente?->nombre, $solicitud?->nombre_negocio, $solicitud?->nombre_contacto]);

        foreach ($conocidos as $nombre) {
            foreach (preg_split('/\s+/u', (string) $nombre) ?: [] as $palabra) {
                if (mb_strlen($palabra) >= 3 && preg_match('/\b'.preg_quote($palabra, '/').'\b/iu', $reaccion) === 1) {
                    return '';
                }
            }
        }

        return $reaccion;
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
     * lleva el teléfono de la flotilla por si nadie la ve a tiempo. `$frase` cambia lo que dice
     * (spec 031 v1.9, RN-133: una compra por encargo).
     */
    private function pedirPersona(WhatsappConversacion $conversacion, string $frase = 'persona'): RespuestaBot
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

        return new RespuestaBot($this->frases->decir($frase).$urgente);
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
        // spec 031 v1.9, RN-135: con un aviso de dato no encontrado, la reacción de la IA no sale.
        if ($avisos !== [] && $conReaccion && $duda === '') {
            $saludo = '';
        }

        // RN-136: un aviso por mensaje, el primero según el orden de las preguntas.
        $avisos = $this->primerAviso($solicitud, $avisos);
        $notas = $this->notasDeUbicacion;

        // RN-120 y RN-130: las opciones que esperan respuesta van antes que cualquier otra pregunta.
        if ($solicitud->opciones !== null && isset($solicitud->opciones['lista'])) {
            $solicitud->paso = 'opciones';
            $solicitud->estado = WhatsappSolicitud::ABIERTA;
            $solicitud->save();

            return new RespuestaBot(
                trim($saludo.implode(' ', $notas).' '.$this->textoDeOpciones($solicitud)),
                $this->botonesDeOpciones($solicitud),
            );
        }

        $siguiente = $this->siguientePaso($solicitud, $conversacion, $cliente);

        if ($siguiente !== null) {
            [$paso, $clave, $variables] = $siguiente;
            $solicitud->paso = $paso;
            $solicitud->estado = WhatsappSolicitud::ABIERTA;

            // spec tenant/048 v1.1, RN-30: sin repartidores con la app nueva, la combinación 3 la
            // arregla una persona; la hoja se queda abierta con lo que ya dio el restaurante.
            if ($clave === 'comida_remitente_sin_app') {
                $solicitud->save();

                return $this->pedirPersona($conversacion, $clave);
            }

            // RN-124: la pregunta de indicaciones al recoger se hace una sola vez; en comida, la de
            // indicaciones para el repartidor (spec tenant/048, RN-21 bis).
            if ($paso === 'indicaciones_recogida' || $paso === 'comida_indicaciones') {
                $solicitud->indicaciones_preguntadas = true;
            }

            // spec 031 v1.11, RN-154: la frase de paso va una vez, con la primera pregunta sobre el cliente.
            $pasoAlCliente = $avisos === [] && ! $solicitud->paso_al_cliente_dicho && $this->esPasoDelCliente($solicitud, $paso)
                ? $this->frases->decir('paso_al_cliente', ['nombre' => $this->nombreDeLaOtraPersona($solicitud)], $this->recientesDelBot)
                : null;

            if ($pasoAlCliente !== null) {
                $solicitud->paso_al_cliente_dicho = true;
            }

            $solicitud->save();

            $partes = array_filter([
                trim($saludo),
                // Con la reacción de la IA, el "Perfecto." sobra.
                $avisos === [] && $notas === [] && $cambio && ! $conReaccion ? $this->frases->decir('anotado') : null,
                ...$notas,
                ...array_values($avisos),
            ]);

            // Un aviso ya pregunta por su dato; la pregunta solo se agrega si no hay aviso (RN-136).
            if ($avisos === []) {
                if ($pasoAlCliente !== null) {
                    $partes[] = $pasoAlCliente;
                }

                // spec tenant/049, RN-29: una pregunta con versión propia para la prueba la usa.
                if ($solicitud->esPrueba() && $this->frases->existe('prueba_'.$clave)) {
                    $clave = 'prueba_'.$clave;
                }

                $partes[] = $this->frases->decir($clave, $variables, $this->recientesDelBot);
            }

            if ($conReaccion && $duda === '' && trim($saludo) !== '' && $this->repiteFrase($saludo, implode(' ', array_slice($partes, 1)))) {
                array_shift($partes);
            }

            // spec tenant/049, RN-29: cada pregunta de la prueba lleva la indicación discreta.
            $texto = ($solicitud->esPrueba() ? '🧪 ' : '').implode(' ', $partes);

            return new RespuestaBot($texto, $this->botonesDelPaso($solicitud, $paso));
        }

        // spec tenant/049, RN-21: la cotización termina en el precio, sin resumen ni confirmación.
        if ($solicitud->esCotizacion()) {
            return $this->responderCotizacion($solicitud, $conversacion);
        }

        if ($solicitud->importe_envio === null && ! $this->cotizar($solicitud)) {
            $solicitud->save();

            return $this->texto('sin_precio', ['contacto' => $this->frases->contacto($this->telefonoFlotilla)]);
        }

        // spec tenant/044, RN-20: la hoja recuerda con qué promoción se mandó el resumen. spec
        // tenant/049, RN-29: en una prueba no hay promociones ni avisos que autorizar.
        $prueba = $solicitud->esPrueba();
        $promocion = $prueba ? null : $this->promociones->promocionPara($this->telefonoDe($conversacion));
        $solicitud->paso = 'confirmacion';
        $solicitud->estado = WhatsappSolicitud::CONFIRMANDO;
        $solicitud->id_promocion = $promocion?->id_promocion;
        $solicitud->save();

        $resumen = $this->resumen($solicitud, ! $prueba && $cliente?->avisos_whatsapp !== false, $promocion, $this->telefonoDe($conversacion));

        if ($prueba) {
            $flotilla = mb_strtoupper(trim((string) (tenant()?->nombre_comercial ?? '')));
            $resumen = '🐼 TU ENVÍO'.($flotilla !== '' ? " {$flotilla}" : '')."\n🧪 Simulación\n\n".$resumen;
        }

        // spec 031 v1.9, RN-139: si para el resumen ya no hay motos, se avisa antes de confirmar. En
        // una prueba no hace falta moto (spec tenant/049, A-13).
        $antes = array_filter([
            ...$notas,
            ! $prueba && ! $solicitud->programada() && ! $this->ofertas->hayConductoresDisponibles() ? $this->frases->decir('sin_motos_resumen') : null,
        ]);

        if ($antes !== []) {
            $resumen = implode(' ', $antes)."\n\n".$resumen;
        }

        // spec tenant/042: la duda va antes del resumen solo si cabe entera; el resumen no se corta por ella.
        if ($duda !== '' && mb_strlen($duda."\n\n".$resumen) <= 1024) {
            $resumen = $duda."\n\n".$resumen;
        }

        return new RespuestaBot(mb_substr($resumen, 0, 1024), $this->botonesDelResumen($solicitud));
    }

    /**
     * RN-42; en comida, con los títulos de la spec tenant/048 (RN-33) y los mismos ids.
     *
     * @return array<string, string>
     */
    private function botonesDelResumen(WhatsappSolicitud $solicitud): array
    {
        return $solicitud->esComida()
            ? [self::BOTON_CONFIRMAR => 'Confirmar envío', self::BOTON_CORREGIR => 'Modificar datos', self::BOTON_CANCELAR => 'Cancelar']
            : [self::BOTON_CONFIRMAR => 'Confirmar', self::BOTON_CORREGIR => 'Corregir', self::BOTON_CANCELAR => 'Cancelar'];
    }

    /**
     * RN-153: "¿tú lo entregas?" lleva sus dos botones; las preguntas de la comida, los suyos. spec
     * tenant/049, RN-19: en una prueba o cotización, la recogida recordada se acepta con un botón.
     *
     * @return array<string, string>
     */
    private function botonesDelPaso(WhatsappSolicitud $solicitud, string $paso): array
    {
        if ($paso === 'quien_entrega') {
            return $this->botonesQuienEntrega();
        }

        if ($paso === 'recogida_ofrecida' && $solicitud->esComercial()) {
            return [self::BOTON_GUARDADA_SI => 'Usar esta dirección', self::BOTON_GUARDADA_NO => 'Otra dirección'];
        }

        return $this->botonesDeComida($solicitud, $paso);
    }

    /**
     * spec tenant/048 §6: los botones de cada pregunta de la comida.
     *
     * @return array<string, string>
     */
    private function botonesDeComida(WhatsappSolicitud $solicitud, string $paso): array
    {
        if (! $solicitud->esComida()) {
            return [];
        }

        return match ($paso) {
            'recogida_ofrecida' => [self::BOTON_GUARDADA_SI => 'Sí, ahí', self::BOTON_GUARDADA_NO => 'Otra dirección'],
            'comida_pagada' => [self::BOTON_COMIDA_PAGADA => 'Ya está pagado', self::BOTON_COMIDA_COBRAR => 'Cobrar al cliente'],
            'quien_paga' => [self::BOTON_PAGA_RESTAURANTE => 'El restaurante', self::BOTON_PAGA_CLIENTE => 'El cliente'],
            'comida_preparacion' => [self::BOTON_LISTO_YA => 'Ya está listo', self::BOTON_LISTO_15 => 'En 15 minutos', self::BOTON_LISTO_OTRO => 'Otro tiempo'],
            'comida_indicaciones' => [self::BOTON_INDICACIONES_SI => 'Agregar indicaciones', self::BOTON_INDICACIONES_NO => 'Sin indicaciones'],
            default => [],
        };
    }

    /**
     * RN-136: de los avisos de este mensaje, solo el del dato que se pregunta primero.
     *
     * @param  array<string, string>  $avisos
     * @return array<string, string>
     */
    private function primerAviso(WhatsappSolicitud $solicitud, array $avisos): array
    {
        if (count($avisos) <= 1) {
            return $avisos;
        }

        $orden = match (true) {
            $solicitud->recibe() => ['hora', 'contacto_recogida_telefono', 'recogida', 'cliente_telefono', 'entrega', 'destinatario_telefono'],
            // spec tenant/048 §6: la comida pregunta primero dónde se recoge.
            $solicitud->esComida() => ['recogida', 'entrega', 'destinatario_telefono', 'preparacion', 'cliente_telefono'],
            default => ['hora', 'entrega', 'destinatario_telefono', 'contacto_recogida_telefono', 'cliente_telefono', 'recogida'],
        };

        foreach ($orden as $dato) {
            if (isset($avisos[$dato])) {
                return [$dato => $avisos[$dato]];
            }
        }

        return array_slice($avisos, 0, 1, true);
    }

    /**
     * RN-135: la reacción no repite las palabras clave de la frase fija que le sigue ("con gusto…
     * con gusto"); si las repite, sale solo la frase fija.
     */
    private function repiteFrase(string $reaccion, string $resto): bool
    {
        $reaccion = mb_strtolower($reaccion);
        $resto = mb_strtolower($resto);

        foreach (['con gusto', 'perfecto', 'listo', 'claro que sí', 'gracias'] as $frase) {
            if (str_contains($reaccion, $frase) && str_contains($resto, $frase)) {
                return true;
            }
        }

        return false;
    }

    /** RN-120 y RN-130: las opciones encontradas, numeradas, para que el cliente elija. */
    private function textoDeOpciones(WhatsappSolicitud $solicitud): string
    {
        $lista = $solicitud->opciones['lista'];
        $punto = ($solicitud->opciones['punto'] ?? 'entrega') === 'recogida' ? 'la recogida' : 'la entrega';
        $lineas = array_map(
            fn (array $opcion, int $i) => count($lista) === 1 ? "📍 {$opcion['direccion']}" : ($i + 1).") {$opcion['direccion']}",
            $lista,
            array_keys($lista),
        );

        return $this->frases->decir(count($lista) === 1 ? 'confirma_opcion' : 'elige_opcion', [
            'punto' => $punto,
            'lista' => implode("\n", $lineas),
        ], $this->recientesDelBot);
    }

    /** @return array<string, string> */
    private function botonesDeOpciones(WhatsappSolicitud $solicitud): array
    {
        $lista = $solicitud->opciones['lista'];

        if (count($lista) === 1) {
            return [self::PREFIJO_OPCION.'1' => 'Sí, ahí es', self::BOTON_OPCION_NO => 'No, es otro'];
        }

        $botones = [];

        foreach ($lista as $i => $opcion) {
            $botones[self::PREFIJO_OPCION.($i + 1)] = ($i + 1).') '.mb_substr((string) $opcion['nombre'], 0, 17);
        }

        return $botones;
    }

    /**
     * RN-120 y RN-130: el cliente eligió una opción (por botón o escribiendo su número). `0`: ninguna.
     *
     * @param  array<string, string>  $avisos
     */
    private function elegirOpcion(WhatsappSolicitud $solicitud, int $numero, array &$avisos): bool
    {
        $opciones = $solicitud->opciones;
        $punto = ($opciones['punto'] ?? 'entrega') === 'recogida' ? 'recogida' : 'entrega';
        $elegida = $opciones['lista'][$numero - 1] ?? null;
        $solicitud->opciones = null;

        if ($elegida === null) {
            $avisos[$punto] = $this->frases->decir('opcion_ninguna');

            return false;
        }

        $solicitud->{"{$punto}_texto"} = mb_substr((string) $elegida['direccion'], 0, 255);
        $this->limpiarPunto($solicitud, $punto);

        return $this->anotarPunto($solicitud, $punto, (float) $elegida['lat'], (float) $elegida['lng'], (string) $elegida['direccion'], $avisos);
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
        return match ($paso) {
            'recogida_ofrecida' => 'recogida',
            'entrega_ofrecida' => 'entrega',
            default => $paso,
        };
    }

    /**
     * RN-35, ordenado en la versión 1.9 por sentido (RN-105). Devuelve [paso, frase, variables], o
     * `null` si la hoja está completa.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function siguientePaso(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): ?array
    {
        // spec tenant/049, RN-19: la cotización solo pide las dos direcciones.
        if ($solicitud->esCotizacion()) {
            return $this->pasosParaCotizar($solicitud, $conversacion, $cliente);
        }

        // spec tenant/048 §6: la comida lleva su propio orden.
        if ($solicitud->esComida()) {
            return $this->pasosParaComida($solicitud, $conversacion, $cliente);
        }

        // RN-66 y RN-67: una hora vaga o que no se puede se resuelve antes de seguir.
        if ($solicitud->pide_hora) {
            return ['hora', 'hora_exacta', []];
        }

        $recibe = $solicitud->recibe();

        // RN-64: qué se envía va primero y es obligatorio.
        if ($solicitud->descripcion_paquete === null) {
            return ['descripcion_paquete', $recibe ? 'que_te_traemos' : 'que_envia', []];
        }

        $pasos = $recibe
            ? $this->pasosParaRecibir($solicitud, $conversacion, $cliente)
            : $this->pasosParaEnviar($solicitud, $conversacion, $cliente);

        if ($pasos !== null) {
            return $pasos;
        }

        // En "Recibir" quien paga se pregunta frente a quien lo manda; en "Enviar", frente a quien recibe.
        $nombre = $recibe
            ? ['nombre' => $solicitud->contacto_recogida_nombre ?: 'quien te lo manda']
            : ['nombre' => $solicitud->destinatario_nombre ?? 'quien recibe'];
        $sufijo = $recibe ? '_recibir' : '';

        // RN-06: quien entrega paga y se cobra un producto no se admite en esta versión.
        if ($solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE && $solicitud->cobro_producto === ExtraccionPedido::SI) {
            $solicitud->quien_paga = null;

            return ['quien_paga', 'remitente_con_cobro'.$sufijo, $nombre];
        }

        if ($solicitud->quien_paga === null) {
            return ['quien_paga', 'quien_paga'.$sufijo, $nombre];
        }

        // RN-37: siempre se pregunta.
        if ($solicitud->cobro_producto === null) {
            return ['cobro_producto', 'cobro_producto'.$sufijo, $nombre];
        }

        if ($solicitud->cobro_producto === ExtraccionPedido::SI && ($solicitud->importe_producto ?? 0) <= 0) {
            return ['importe_producto', 'importe_producto'.$sufijo, $nombre];
        }

        // RN-13 y RN-39: el cliente nuevo se registra antes del resumen. En la versión 1.11 ya se
        // preguntó al pasar a sus datos (RN-151 y RN-152); esto queda por si algo lo saltó.
        return $this->pasosDelClienteNuevo($solicitud, $conversacion, $cliente);
    }

    /**
     * RN-39 y RN-156: el nombre del cliente nuevo. Su teléfono sale del WhatsApp y solo se pregunta
     * en una conversación que no lo trae.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function pasosDelClienteNuevo(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): ?array
    {
        // spec tenant/049, RN-29: en una prueba el nombre se queda en la hoja y no registra a nadie.
        if ($solicitud->esComercial() && $cliente === null) {
            return trim((string) $solicitud->nombre_contacto) === '' ? ['cliente_nombre', 'cliente_nombre', []] : null;
        }

        if ($cliente === null && $conversacion->telefono === null && $solicitud->cliente_telefono === null) {
            return ['cliente_telefono', 'cliente_telefono', []];
        }

        if ($cliente === null) {
            return ['cliente_nombre', 'cliente_nombre', []];
        }

        return null;
    }

    /**
     * spec 031 v1.11, RN-151, "Enviar": primero quien recibe (nombre, dirección y teléfono); luego
     * el cliente: quién le da el paquete al repartidor (RN-153), su nombre si es nuevo y dónde se
     * recoge.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function pasosParaEnviar(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): ?array
    {
        $nombre = ['nombre' => $solicitud->destinatario_nombre ?? 'quien recibe'];

        if ($solicitud->destinatario_nombre === null) {
            return ['destinatario_nombre', 'destinatario_nombre', []];
        }

        if (! $solicitud->tieneEntrega()) {
            return ['entrega', 'entrega', $nombre];
        }

        if ($solicitud->destinatario_telefono === null) {
            return ['destinatario_telefono', 'destinatario_telefono', $nombre];
        }

        if ($solicitud->quien_entrega === null) {
            return ['quien_entrega', 'quien_entrega', []];
        }

        $entregador = ['nombre' => $solicitud->contacto_recogida_nombre ?: 'quien lo entrega'];

        if ($solicitud->entregaOtraPersona()) {
            if ($solicitud->contacto_recogida_nombre === null) {
                return ['contacto_recogida_nombre', 'entregador_nombre', []];
            }

            // Vacío: el cliente no lo sabe y se sigue sin él.
            if ($solicitud->contacto_recogida_telefono === null) {
                return ['contacto_recogida_telefono', 'entregador_telefono', $entregador];
            }
        }

        $delCliente = $this->pasosDelClienteNuevo($solicitud, $conversacion, $cliente);

        if ($delCliente !== null) {
            return $delCliente;
        }

        if (! $solicitud->tieneRecogida()) {
            // La dirección guardada es del cliente: solo se ofrece si él lo entrega.
            return $solicitud->entregaOtraPersona()
                ? ['recogida', 'recogida_otra', $entregador]
                : ($this->ofrecerGuardada($solicitud, $cliente, 'recogida')
                    ?? $this->ofrecerFicha($solicitud, $conversacion)
                    ?? ['recogida', 'recogida', []]);
        }

        return null;
    }

    /**
     * spec 031 v1.11, RN-152, "Recibir": primero quien lo manda (nombre, teléfono, dirección y qué
     * debe saber el repartidor al recoger, RN-124); luego el cliente: su nombre si es nuevo y a dónde
     * se lo llevamos. Quien recibe es el cliente.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function pasosParaRecibir(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): ?array
    {
        $nombre = ['nombre' => $solicitud->contacto_recogida_nombre ?: 'quien te lo manda'];

        if ($solicitud->contacto_recogida_nombre === null) {
            return ['contacto_recogida_nombre', 'remitente_nombre', []];
        }

        // Vacío: el cliente no lo sabe y se sigue sin él.
        if ($solicitud->contacto_recogida_telefono === null) {
            return ['contacto_recogida_telefono', 'remitente_telefono', $nombre];
        }

        if (! $solicitud->tieneRecogida()) {
            return ['recogida', 'recogida_recibir', $nombre];
        }

        if (! $solicitud->indicaciones_preguntadas && ($solicitud->recogida_referencias ?? '') === '') {
            return ['indicaciones_recogida', 'indicaciones_recogida', []];
        }

        $delCliente = $this->pasosDelClienteNuevo($solicitud, $conversacion, $cliente);

        if ($delCliente !== null) {
            return $delCliente;
        }

        if (! $solicitud->tieneEntrega()) {
            return $this->ofrecerGuardada($solicitud, $cliente, 'entrega') ?? ['entrega', 'entrega_recibir', []];
        }

        return null;
    }

    /**
     * spec tenant/048 §6: negocio, recogida, entrega, quien recibe, comida pagada o por cobrar,
     * quién paga el envío, preparación e indicaciones. Lo que ya se sabe se salta.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function pasosParaComida(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): ?array
    {
        // RN-07: el restaurante que vuelve no repite su negocio.
        if ($solicitud->nombre_negocio === null && trim((string) $cliente?->nombre_negocio) !== '') {
            $solicitud->nombre_negocio = $cliente->nombre_negocio;
        }

        if ($solicitud->nombre_negocio === null) {
            return ['comida_negocio', 'comida_negocio', []];
        }

        $negocio = (string) $solicitud->nombre_negocio;
        // RN-42: lo que ve el repartidor, sin preguntarlo.
        $solicitud->descripcion_paquete = mb_substr('🍕 Pedido de comida · '.$negocio, 0, ExtraccionPedido::MAX_DESCRIPCION);
        $solicitud->contacto_recogida_nombre = mb_substr($negocio, 0, 255);

        // RN-09: el teléfono del restaurante es el de su WhatsApp; solo se pregunta si no viene.
        if ($cliente === null && $conversacion->telefono === null && $solicitud->cliente_telefono === null) {
            return ['cliente_telefono', 'cliente_telefono', []];
        }

        if (! $solicitud->tieneRecogida()) {
            return $this->ofrecerGuardadaDelNegocio($solicitud, $cliente, $negocio)
                ?? $this->ofrecerFicha($solicitud, $conversacion)
                ?? ['recogida', 'comida_recogida', ['nombre' => $this->conNombre($cliente, $negocio, $solicitud->nombre_contacto), 'negocio' => $negocio]];
        }

        if (! $solicitud->tieneEntrega()) {
            return ['entrega', 'comida_entrega', []];
        }

        // RN-11: si dio uno de los dos datos, se pregunta solo el otro.
        if ($solicitud->destinatario_nombre === null) {
            return ['destinatario_nombre', $solicitud->destinatario_telefono === null ? 'comida_destinatario' : 'comida_destinatario_nombre', []];
        }

        if ($solicitud->destinatario_telefono === null) {
            return ['destinatario_telefono', 'comida_destinatario_telefono', ['nombre' => (string) $solicitud->destinatario_nombre]];
        }

        if ($solicitud->cobro_producto === null) {
            return ['comida_pagada', 'comida_pagada', []];
        }

        $cobra = $solicitud->cobro_producto === ExtraccionPedido::SI;

        if ($cobra && ($solicitud->importe_producto ?? 0) <= 0) {
            return ['importe_producto', 'comida_importe', []];
        }

        // RN-30: sin ningún repartidor con la app nueva, el restaurante no puede pagar el envío si se
        // cobra la comida; avanzar() pasa la conversación a una persona (spec 048 v1.1).
        // spec tenant/049, RN-29: una prueba no necesita repartidores.
        if ($cobra && $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE && ! $solicitud->esPrueba() && ! $this->ofertas->hayConductoresConAppDeComida()) {
            $solicitud->quien_paga = null;

            return ['quien_paga', 'comida_remitente_sin_app', []];
        }

        if ($solicitud->quien_paga === null) {
            return ['quien_paga', 'comida_quien_paga', []];
        }

        if (! $solicitud->preparacionConocida()) {
            return $solicitud->paso === 'comida_minutos'
                ? ['comida_minutos', 'comida_minutos', []]
                : ['comida_preparacion', 'comida_preparacion', []];
        }

        // RN-21 bis: si ya dio indicaciones, no se pregunta.
        if (! $solicitud->indicaciones_preguntadas && ($solicitud->recogida_referencias ?? '') === '' && ($solicitud->entrega_referencias ?? '') === '') {
            return ['comida_indicaciones', 'comida_indicaciones', []];
        }

        return null;
    }

    /**
     * spec tenant/048, RN-08: la dirección guardada del negocio (o la más reciente del cliente),
     * ofrecida una vez con "Sí, ahí" / "Otra dirección".
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function ofrecerGuardadaDelNegocio(WhatsappSolicitud $solicitud, ?Cliente $cliente, string $negocio): ?array
    {
        if ($cliente === null || $solicitud->id_direccion_ofrecida !== null) {
            return null;
        }

        $guardada = $cliente->direcciones()
            ->whereNotNull('latitud')
            ->whereNotNull('longitud')
            ->where('alias', $negocio)
            ->latest('updated_at')
            ->latest('id_direccion')
            ->first() ?? $this->direccionGuardada($cliente);

        if ($guardada === null) {
            return null;
        }

        $solicitud->id_direccion_ofrecida = $guardada->id_direccion;

        return ['recogida_ofrecida', 'comida_recogida_ofrecida', ['negocio' => $negocio, 'direccion' => (string) $guardada->calle]];
    }

    /**
     * spec tenant/048, RN-06: ", Ariana" para "¡Mucho gusto, Ariana!"; nada si solo se sabe el
     * negocio. spec tenant/049: en una prueba, el nombre que dio sin registrarse.
     */
    private function conNombre(?Cliente $cliente, string $negocio, ?string $sinRegistro = null): string
    {
        $nombre = $this->primerNombre($cliente);

        if ($nombre === null && trim((string) $sinRegistro) !== '') {
            $nombre = explode(' ', trim((string) $sinRegistro))[0];
        }

        return $nombre === null || mb_stripos($negocio, $nombre) !== false ? '' : ", {$nombre}";
    }

    /** RN-154: los pasos que preguntan por el propio cliente, no por la otra persona. */
    private function esPasoDelCliente(WhatsappSolicitud $solicitud, string $paso): bool
    {
        // spec tenant/048: en la comida no hay "otra persona" antes que el restaurante.
        if ($solicitud->esComida()) {
            return false;
        }

        $delCliente = $solicitud->recibe()
            ? ['cliente_telefono', 'cliente_nombre', 'entrega', 'entrega_ofrecida']
            : ['quien_entrega', 'contacto_recogida_nombre', 'contacto_recogida_telefono', 'cliente_telefono', 'cliente_nombre', 'recogida', 'recogida_ofrecida'];

        return $solicitud->sentido !== null && in_array($paso, $delCliente, true);
    }

    /** RN-154: quien recibe (al enviar) o quien lo manda (al recibir), para "Listo con {nombre}". */
    private function nombreDeLaOtraPersona(WhatsappSolicitud $solicitud): string
    {
        return (string) ($solicitud->recibe()
            ? ($solicitud->contacto_recogida_nombre ?: 'quien te lo manda')
            : ($solicitud->destinatario_nombre ?? 'quien recibe'));
    }

    /** @return array<string, string> */
    private function botonesQuienEntrega(): array
    {
        return [self::BOTON_YO_ENTREGO => '🙋 Yo lo entrego', self::BOTON_OTRA_ENTREGA => '👤 Otra persona'];
    }

    /**
     * spec tenant/049, RN-19: dónde se recoge (o la recogida recordada) y a dónde se lleva.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function pasosParaCotizar(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): ?array
    {
        if (! $solicitud->tieneRecogida()) {
            return $this->ofrecerGuardada($solicitud, $cliente, 'recogida')
                ?? $this->ofrecerFicha($solicitud, $conversacion)
                ?? ['recogida', 'cotizar_recogida', []];
        }

        if (! $solicitud->tieneEntrega()) {
            return ['entrega', 'cotizar_entrega', []];
        }

        return null;
    }

    /**
     * spec tenant/049, RN-19: en una prueba o cotización de alguien sin dirección guardada, la
     * recogida que recuerda la ficha, ofrecida una vez.
     *
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function ofrecerFicha(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion): ?array
    {
        if (! $solicitud->esComercial() || $solicitud->ficha_ofrecida || $solicitud->id_direccion_ofrecida !== null
            || ! $conversacion->tieneRecogidaRecordada()) {
            return null;
        }

        $solicitud->ficha_ofrecida = true;
        $negocio = trim((string) $conversacion->nombre_negocio);

        return ['recogida_ofrecida', 'cotizar_recogida_ofrecida', [
            'negocio' => $negocio !== '' ? "🏪 {$negocio}\n" : '',
            'direccion' => $this->lugarCorto((string) $conversacion->recogida_direccion),
        ]];
    }

    /**
     * RN-40: la dirección guardada más reciente del cliente, ofrecida una vez para el punto que es
     * suyo (la recogida al enviar, la entrega al recibir).
     *
     * @param  'entrega'|'recogida'  $punto
     * @return array{0: string, 1: string, 2: array<string, string>}|null
     */
    private function ofrecerGuardada(WhatsappSolicitud $solicitud, ?Cliente $cliente, string $punto): ?array
    {
        $guardada = $solicitud->id_direccion_ofrecida === null ? $this->direccionGuardada($cliente) : null;

        if ($guardada === null) {
            return null;
        }

        $solicitud->id_direccion_ofrecida = $guardada->id_direccion;

        return ["{$punto}_ofrecida", "{$punto}_ofrecida", ['direccion' => $guardada->calle]];
    }

    /**
     * Anota en la hoja lo que trae el mensaje. Devuelve si cambió algo.
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicar(WhatsappSolicitud $solicitud, ExtraccionPedido $e, string $textoOriginal, WhatsappConversacion $conversacion, ?Cliente $cliente, array &$avisos): bool
    {
        $cambio = false;

        // spec 031 v1.9, RN-103 y RN-104: el sentido se anota una vez, cuando el mensaje lo deja claro.
        if ($solicitud->sentido === null && $e->sentido !== ExtraccionPedido::NO_DICHO
            && ($e->intencion === ExtraccionPedido::INTENCION_PEDIDO || $e->traeDatos())) {
            // spec tenant/048, RN-03: con el envío de comida apagado, un restaurante sigue como Enviar.
            $solicitud->sentido = match (true) {
                $e->sentido === ExtraccionPedido::SENTIDO_RECIBIR => WhatsappSolicitud::RECIBIR,
                $e->sentido === ExtraccionPedido::SENTIDO_COMIDA && ConfiguracionTenant::envioComidaWhatsapp() => WhatsappSolicitud::COMIDA,
                default => WhatsappSolicitud::ENVIAR,
            };
            $cambio = true;
        }

        // spec tenant/048, RN-42: en la comida, qué se envía lo pone el servidor.
        if ($e->descripcionPaquete !== '' && ! $solicitud->esComida()) {
            $solicitud->descripcion_paquete = $e->descripcionPaquete;
            $cambio = true;
        }

        // Al preguntar quién entrega, un nombre suelto es de esa persona aunque la IA lo ponga como
        // quien recibe (spec 031 v1.11, RN-158).
        $remitenteNombre = $e->remitenteNombre !== '' ? $e->remitenteNombre
            : ($solicitud->paso === 'contacto_recogida_nombre' ? $e->destinatarioNombre : '');

        if ($e->destinatarioNombre !== '' && $solicitud->paso !== 'contacto_recogida_nombre') {
            $solicitud->destinatario_nombre = $e->destinatarioNombre;
            $cambio = true;
        }

        // Al preguntar su nombre, el cliente no está diciendo quién entrega. En la comida, quien
        // entrega es el restaurante (spec tenant/048).
        if ($remitenteNombre !== '' && $solicitud->paso !== 'cliente_nombre' && ! $solicitud->esComida()) {
            $solicitud->contacto_recogida_nombre = mb_substr($remitenteNombre, 0, 255);
            $cambio = true;

            // RN-153: al enviar, nombrar a quien entrega ya contesta "¿tú lo entregas?".
            if (! $solicitud->recibe()) {
                $solicitud->quien_entrega = WhatsappSolicitud::ENTREGA_OTRA;
            }
        }

        if (! $solicitud->recibe() && ! $solicitud->esComida() && $e->entregaElCliente !== ExtraccionPedido::NO_DICHO && $remitenteNombre === '') {
            $cambio = $this->anotarQuienEntrega($solicitud, $e->entregaElCliente === ExtraccionPedido::SI) || $cambio;
        }

        // RN-120 y RN-130: "la 2", "la primera" responde las opciones que se ofrecieron.
        if ($solicitud->opciones !== null && isset($solicitud->opciones['lista']) && $e->opcionElegida > 0) {
            $cambio = $this->elegirOpcion($solicitud, $e->opcionElegida, $avisos) || $cambio;
        }

        $cambio = $this->aplicarPunto($solicitud, 'entrega', $e->entregaDireccion, $e->entregaEntreCalles, $e->entregaLugar, $e->entregaZona, $avisos) || $cambio;
        $cambio = $this->aplicarPunto($solicitud, 'recogida', $e->recogidaDireccion, $e->recogidaEntreCalles, $e->recogidaLugar, $e->recogidaZona, $avisos) || $cambio;

        foreach (['recogida', 'entrega'] as $punto) {
            if (in_array($solicitud->paso, ["{$punto}_ofrecida"], true) && $e->aceptaDireccionOfrecida === ExtraccionPedido::SI
                && $e->{"{$punto}Direccion"} === '' && $e->{"{$punto}Lugar"} === '') {
                $cambio = $this->usarDireccionOfrecida($solicitud, $cliente, $punto, $avisos) || $cambio;
            }
        }

        // RN-121 y RN-123: las calles de cruce y las indicaciones de cada punto, para el repartidor.
        $cambio = $this->anotarIndicaciones($solicitud, 'recogida', $e->recogidaEntreCalles, $e->recogidaIndicaciones) || $cambio;
        $cambio = $this->anotarIndicaciones($solicitud, 'entrega', $e->entregaEntreCalles, $e->entregaIndicaciones) || $cambio;

        // RN-124: si la IA no separó la respuesta a "¿algo que deba saber el repartidor?", es toda la respuesta.
        if ($solicitud->paso === 'indicaciones_recogida' && $e->recogidaIndicaciones === '' && ! $e->traeDatos()
            && $textoOriginal !== '' && ! $this->esNegativa($textoOriginal)) {
            $cambio = $this->anotarIndicaciones($solicitud, 'recogida', '', $textoOriginal) || $cambio;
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
        } elseif ($solicitud->paso === 'contacto_recogida_telefono' && $e->remitenteTelefono === '' && $e->destinatarioTelefono === ''
            && $textoOriginal !== '' && preg_match('/\d/', $textoOriginal) !== 1) {
            // RN-105: "no sé" sigue sin el teléfono de quien entrega.
            $solicitud->contacto_recogida_telefono = '';
            $cambio = true;
        } else {
            $telefonoRemitente = $e->remitenteTelefono !== '' ? $e->remitenteTelefono
                : ($solicitud->paso === 'contacto_recogida_telefono' ? $e->destinatarioTelefono : '');

            if ($telefonoRemitente !== '') {
                $telefono = $this->telefonoMexicano($telefonoRemitente);

                if ($telefono === null) {
                    $avisos['contacto_recogida_telefono'] = $this->frases->decir('telefono_invalido');
                } else {
                    $solicitud->contacto_recogida_telefono = $telefono;
                    $cambio = true;
                }
            }

            if ($e->destinatarioTelefono !== '' && $solicitud->paso !== 'contacto_recogida_telefono') {
                $telefono = $this->telefonoMexicano($e->destinatarioTelefono);

                if ($telefono === null) {
                    $avisos['destinatario_telefono'] = $this->frases->decir('telefono_invalido');
                } else {
                    $solicitud->destinatario_telefono = $telefono;
                    $cambio = true;
                }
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

        // spec tenant/048 §12: en la comida no hay programados; cuenta la preparación.
        $cambio = $solicitud->esComida()
            ? $this->aplicarComida($solicitud, $e, $textoOriginal, $conversacion, $cliente, $avisos) || $cambio
            : $this->aplicarCuando($solicitud, $e, $avisos) || $cambio;

        // spec tenant/049, RN-29: en una prueba no se registra a nadie (031, RN-169). v1.2, RN-29 bis:
        // en una prueba o cotización el nombre y el negocio se anotan en cualquier paso; en un envío
        // real, el nombre solo cuenta cuando el bot lo pregunta.
        if ($solicitud->esComercial()) {
            if ($e->nombreCliente !== '') {
                $solicitud->nombre_contacto = mb_substr($e->nombreCliente, 0, 120);
                $cambio = true;
            }

            // En la comida el negocio ya lo anotó aplicarComida().
            if ($e->nombreNegocio !== '' && ! $solicitud->esComida()) {
                $solicitud->nombre_negocio = mb_substr($e->nombreNegocio, 0, 120);
                $cambio = true;
            }
        } elseif ($e->nombreCliente !== '' && $cliente === null && $solicitud->paso === 'cliente_nombre') {
            $this->registrarCliente($conversacion, $e->nombreCliente, $solicitud->cliente_telefono);
            $cambio = true;
        }

        return $cambio;
    }

    /**
     * spec tenant/048 §6: el negocio, si la comida está pagada, su importe, la preparación y las
     * indicaciones. Devuelve si cambió algo.
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicarComida(WhatsappSolicitud $solicitud, ExtraccionPedido $e, string $textoOriginal, WhatsappConversacion $conversacion, ?Cliente $cliente, array &$avisos): bool
    {
        $cambio = false;
        $texto = trim($textoOriginal);

        // RN-06: si la IA no separó el negocio, a "¿cómo se llama tu negocio?" la respuesta corta es el negocio.
        $negocio = $e->nombreNegocio;

        if ($negocio === '' && $solicitud->paso === 'comida_negocio') {
            $negocio = $e->remitenteNombre !== '' ? $e->remitenteNombre
                : (! $e->traeDatos() && $texto !== '' && mb_strlen($texto) <= 60 ? $texto : '');
        }

        if ($negocio !== '') {
            $solicitud->nombre_negocio = mb_substr($negocio, 0, 120);
            $cambio = true;

            // RN-06: el cliente nuevo se registra con su nombre o, si no lo dio, con el del negocio.
            // spec tenant/049, RN-29: en una prueba solo se anota el nombre.
            if ($solicitud->esComercial()) {
                if ($e->nombreCliente !== '') {
                    $solicitud->nombre_contacto = mb_substr($e->nombreCliente, 0, 120);
                }
            } elseif ($cliente === null && ($conversacion->telefono !== null || $solicitud->cliente_telefono !== null)) {
                $this->registrarCliente($conversacion, $e->nombreCliente !== '' ? $e->nombreCliente : $negocio, $solicitud->cliente_telefono);
            }
        }

        // RN-12: "ya está pagado" deja la comida sin cobro; "cóbrale" pide el importe.
        if ($e->comidaPagada === ExtraccionPedido::SI) {
            $solicitud->cobro_producto = ExtraccionPedido::NO;
            $solicitud->importe_producto = null;
            $cambio = true;
        } elseif ($e->comidaPagada === ExtraccionPedido::NO && $e->importeProducto <= 0) {
            $solicitud->cobro_producto = ExtraccionPedido::SI;
            $cambio = true;
        }

        // RN-13: "$250.00" o "250 pesos" a la pregunta del importe, aunque la IA no lo haya leído.
        if ($solicitud->paso === 'importe_producto' && $e->importeProducto <= 0
            && preg_match('/^\D{0,3}(\d{1,6}(?:[.,]\d{1,2})?)\s*(pesos|mxn)?\s*$/iu', $texto, $partes) === 1) {
            $importe = round((float) str_replace(',', '.', $partes[1]), 2);

            if ($importe > 0) {
                $solicitud->cobro_producto = ExtraccionPedido::SI;
                $solicitud->importe_producto = $importe;
                $cambio = true;
            }
        }

        // RN-16: un número solo a la pregunta de la preparación son minutos.
        $minutos = $e->minutosPreparacion;

        if ($minutos === null && $e->horaLista === '' && in_array($solicitud->paso, ['comida_preparacion', 'comida_minutos'], true)
            && preg_match('/^\s*(\d{1,3})\s*(m|min|mins|minutos)?\.?\s*$/iu', $texto, $partes) === 1) {
            $minutos = (int) $partes[1];
        }

        if ($minutos !== null || $e->horaLista !== '') {
            $cambio = $this->aplicarPreparacion($solicitud, $minutos, $e->horaLista, $avisos) || $cambio;
        }

        // RN-21: si la IA no separó las indicaciones, la respuesta entera va a la entrega.
        if (in_array($solicitud->paso, ['comida_indicaciones', 'comida_indicaciones_texto'], true)
            && $e->recogidaIndicaciones === '' && $e->entregaIndicaciones === '' && ! $e->traeDatos()
            && $texto !== '' && ! $this->esNegativa($texto)) {
            $cambio = $this->anotarIndicaciones($solicitud, 'entrega', '', $texto) || $cambio;
        }

        return $cambio;
    }

    /**
     * spec tenant/048, RN-16 a RN-20: cuándo estará lista la comida y, con eso, si se publica al
     * confirmar o se agenda. Una hora exacta puede pasar de 3 horas (RN-18); unos minutos no.
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicarPreparacion(WhatsappSolicitud $solicitud, ?int $minutos, string $hora, array &$avisos): bool
    {
        $lista = null;

        if ($hora !== '') {
            $lista = HoraOperacion::momento(HoraOperacion::hoy(), $hora)->setTimezone(config('app.timezone'));

            if ($lista->lte(now())) {
                $avisos['preparacion'] = $this->frases->decir('comida_hora_pasada', [], $this->recientesDelBot);

                return false;
            }

            $minutos = (int) ceil(($lista->getTimestamp() - now()->getTimestamp()) / 60);
        } elseif ($minutos !== null && $minutos > ExtraccionPedido::MAX_MINUTOS_PREPARACION) {
            $avisos['preparacion'] = $this->frases->decir('comida_mas_de_tres_horas', [], $this->recientesDelBot);

            return false;
        }

        $solicitud->minutos_preparacion = $minutos;
        $solicitud->lista_en = $lista ?? now()->addMinutes((int) $minutos);

        if (! $this->agendarComida($solicitud, $avisos)) {
            return false;
        }

        // spec tenant/045, RN-13: otra hora puede caer en otro horario y llevar otro precio.
        if ($solicitud->importe_envio !== null
            && $this->tarifas->esNocturno($this->momentoDe($solicitud)) !== (bool) $solicitud->tarifa_nocturna) {
            $this->olvidarPrecio($solicitud);
        }

        return true;
    }

    /**
     * spec tenant/048, RN-20: la hora lista se lleva al cuarto de hora anterior. Si así queda a menos
     * de 15 minutos, el pedido es "lo antes posible"; si no, se agenda a esa hora y lo publica
     * `pedidos:publicar-agendados` 15 minutos antes. Una hora fuera del horario se pregunta otra vez
     * (RN-19).
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function agendarComida(WhatsappSolicitud $solicitud, array &$avisos): bool
    {
        $solicitud->fecha_servicio = null;
        $solicitud->hora_desde = null;

        $redondeada = $this->horaListaRedondeada($solicitud);

        if ($redondeada === null || $redondeada->lt(now()->addMinutes(Programacion::ANTICIPACION_MINUTOS))) {
            return true;
        }

        $problema = Programacion::problema($redondeada->toDateString(), $redondeada->format('H:i'));

        if ($problema !== null) {
            $avisos['preparacion'] = $problema === Programacion::FUERA_DE_HORARIO
                ? $this->frases->decir('comida_fuera_de_horario', ['horario' => HorarioAtencion::deLaFlotilla()->texto()], $this->recientesDelBot)
                : $this->frases->decir('comida_minutos', [], $this->recientesDelBot);
            $solicitud->minutos_preparacion = null;
            $solicitud->lista_en = null;

            return false;
        }

        $solicitud->fecha_servicio = $redondeada->toDateString();
        $solicitud->hora_desde = $redondeada->format('H:i');

        return true;
    }

    /** spec tenant/048, RN-20: 13:47 → 13:45, en la hora de la flotilla. */
    private function horaListaRedondeada(WhatsappSolicitud $solicitud): ?Carbon
    {
        if ($solicitud->lista_en === null) {
            return null;
        }

        $local = Carbon::instance($solicitud->lista_en)->setTimezone(HoraOperacion::zona())->setSecond(0);

        return $local->subMinutes($local->minute % Programacion::PASO_MINUTOS);
    }

    /**
     * RN-153: si el paquete lo entrega el cliente o alguien más. Si lo entrega él, se olvida a la
     * otra persona que se hubiera anotado.
     */
    private function anotarQuienEntrega(WhatsappSolicitud $solicitud, bool $elCliente): bool
    {
        $quien = $elCliente ? WhatsappSolicitud::ENTREGA_CLIENTE : WhatsappSolicitud::ENTREGA_OTRA;

        if ($solicitud->quien_entrega === $quien) {
            return false;
        }

        $solicitud->quien_entrega = $quien;

        if ($elCliente) {
            $solicitud->contacto_recogida_nombre = null;
            $solicitud->contacto_recogida_telefono = null;
        }

        return true;
    }

    /** "no", "nada", "ninguna", "así está bien": no hay nada que agregar. */
    private function esNegativa(string $texto): bool
    {
        return preg_match('/^\s*(no|nop|nada|ningun[ao]?|n[oó] gracias|as[ií] est[aá] bien|es todo|todo bien)\b[\s.!,]*$/iu', $texto) === 1;
    }

    /**
     * RN-121 y RN-123: suma las calles de cruce ("Entre …") y las indicaciones a las del punto, sin
     * repetir, hasta 500 caracteres.
     *
     * @param  'entrega'|'recogida'  $punto
     */
    private function anotarIndicaciones(WhatsappSolicitud $solicitud, string $punto, string $entreCalles, string $indicaciones): bool
    {
        $nuevas = array_filter([
            $entreCalles !== '' ? 'Entre '.preg_replace('/^\s*entre\s+/iu', '', $entreCalles) : null,
            trim($indicaciones) !== '' ? trim($indicaciones) : null,
        ]);
        $campo = "{$punto}_referencias";
        $actuales = (string) $solicitud->{$campo};
        $agregar = array_filter($nuevas, fn (string $nueva) => mb_stripos($actuales, $nueva) === false);

        if ($agregar === []) {
            return false;
        }

        $solicitud->{$campo} = mb_substr(implode('; ', array_filter([$actuales, ...$agregar])), 0, ExtraccionPedido::MAX_INDICACIONES);

        return true;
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

        // spec 031 v1.13, RN-160: una hora suelta ("a las 2:10") se lleva al siguiente cuarto de hora,
        // nunca hacia atrás, y el resumen muestra la hora que quedó.
        $elegida = $e->cuando === ExtraccionPedido::CUANDO_VAGO
            ? null
            : Programacion::redondearHaciaAdelante($e->fecha, $e->hora);

        $problema = $elegida === null
            ? ['hora_exacta', []]
            : $this->problemaConLaHora($elegida['fecha'], $elegida['hora']);

        if ($problema !== null) {
            $solicitud->pide_hora = true;
            $avisos['hora'] = $this->frases->decir($problema[0], $problema[1], $this->recientesDelBot);

            return false;
        }

        $solicitud->fecha_servicio = $elegida['fecha'];
        $solicitud->hora_desde = $elegida['hora'];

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

        // spec 031 v1.13, RN-161: al menos 15 minutos, como en el Panel y la app.
        if ($momento->lt(now()->addMinutes(Programacion::ANTICIPACION_MINUTOS))) {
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
     * spec 031 v1.9, RN-117 a RN-120 y RN-129 a RN-132: ubica el punto con sus partes. Una dirección
     * que no cambió no se vuelve a buscar (RN-38).
     *
     * @param  'entrega'|'recogida'  $punto
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicarPunto(WhatsappSolicitud $solicitud, string $punto, string $direccion, string $entreCalles, string $lugar, string $zona, array &$avisos): bool
    {
        if ($direccion === '' && $lugar === '') {
            return false;
        }

        $texto = mb_substr(implode(' · ', array_filter([$lugar, $zona, $direccion, $entreCalles !== '' ? "entre {$entreCalles}" : ''])), 0, 255);

        if ($solicitud->{"{$punto}_texto"} === $texto && $solicitud->{"{$punto}_lat"} !== null) {
            return false;
        }

        $solicitud->{"{$punto}_texto"} = $texto;
        $this->limpiarPunto($solicitud, $punto);
        $otro = $punto === 'entrega' ? 'recogida' : 'entrega';
        $cerca = $solicitud->{"{$otro}_lat"} !== null
            ? ['lat' => (float) $solicitud->{"{$otro}_lat"}, 'lng' => (float) $solicitud->{"{$otro}_lng"}]
            : null;

        $resultado = $this->ubicador->ubicar($direccion, $entreCalles, $lugar, $zona, $cerca);

        switch ($resultado->tipo) {
            case ResultadoUbicacion::UBICADO:
                if ($resultado->cerradoAhora !== null) {
                    $this->notasDeUbicacion[] = $this->frases->decir('lugar_cerrado_ahora', [
                        'nombre' => $resultado->cerradoAhora,
                        'abre' => $resultado->abre !== null ? ' y abre '.$this->cuandoAbre($resultado->abre) : '',
                    ]);
                }

                // Si se ofrecían opciones para este punto, ya no hacen falta.
                if (($solicitud->opciones['punto'] ?? null) === $punto) {
                    $solicitud->opciones = null;
                }

                return $this->anotarPunto($solicitud, $punto, (float) $resultado->lat, (float) $resultado->lng, $resultado->direccion, $avisos);

            case ResultadoUbicacion::OPCIONES:
                // Solo un juego de opciones a la vez; el del otro punto se pregunta después.
                if ($solicitud->opciones === null || ($solicitud->opciones['punto'] ?? null) === $punto) {
                    $solicitud->opciones = ['punto' => $punto, 'lista' => $resultado->opciones];
                }

                return false;

            case ResultadoUbicacion::CERRADO_DEFINITIVO:
                $avisos[$punto] = $this->frases->decir('lugar_cerrado_definitivo', ['nombre' => (string) $resultado->nombre]);

                return false;

            default:
                $avisos[$punto] = $lugar !== '' && $direccion === ''
                    ? $this->frases->decir('lugar_no_encontrado', ['texto' => $lugar])
                    : $this->frases->decir('direccion_imprecisa', ['texto' => $direccion !== '' ? $direccion : $texto]);

                return false;
        }
    }

    /** "hoy a las 9:00", "mañana a las 9:00". */
    private function cuandoAbre(Carbon $abre): string
    {
        $local = $abre->copy()->setTimezone(HoraOperacion::zona());

        return HoraOperacion::enPalabras($local->toDateString(), $local->format('H:i'));
    }

    /**
     * RN-41: la ubicación compartida responde la dirección que se estaba preguntando.
     *
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function aplicarUbicacion(WhatsappSolicitud $solicitud, float $lat, float $lng, array &$avisos, ?string $nombre = null): bool
    {
        $punto = $this->puntoQueSePregunta($solicitud);
        $direccion = $nombre ?? $this->geocodificador->direccionDe($lat, $lng);
        $solicitud->{"{$punto}_texto"} = mb_substr($direccion, 0, 255);
        $this->limpiarPunto($solicitud, $punto);

        if (($solicitud->opciones['punto'] ?? null) === $punto) {
            $solicitud->opciones = null;
        }

        return $this->anotarPunto($solicitud, $punto, $lat, $lng, $direccion, $avisos);
    }

    /**
     * spec 031 v1.9, RN-113 a RN-116: el enlace de Google Maps responde la dirección que se
     * pregunta, salvo que el texto diga para qué punto es.
     *
     * @param  array{lat: float, lng: float, nombre: string|null}|null  $punto
     * @param  array<string, string>  $avisos
     */
    private function aplicarEnlace(WhatsappSolicitud $solicitud, ?array $punto, ?ExtraccionPedido $extraccion, array &$avisos): bool
    {
        $cual = match (true) {
            $extraccion !== null && $extraccion->recogidaDireccion === '' && $extraccion->recogidaLugar === ''
                && preg_match('/\b(recog|pas(a|en) por|aqu[ií] (lo )?(recog|pasa))/iu', (string) $extraccion->recogidaIndicaciones.' '.$this->ultimoTextoDelCliente) === 1 => 'recogida',
            default => $this->puntoQueSePregunta($solicitud),
        };

        if ($punto === null) {
            $avisos[$cual] = $this->frases->decir('enlace_no_abre', [], $this->recientesDelBot);

            return false;
        }

        $nombre = $punto['nombre'] ?? null;
        $direccion = $nombre !== null && $nombre !== '' ? $nombre : $this->geocodificador->direccionDe($punto['lat'], $punto['lng']);
        $solicitud->{"{$cual}_texto"} = mb_substr($direccion, 0, 255);
        $this->limpiarPunto($solicitud, $cual);

        if (($solicitud->opciones['punto'] ?? null) === $cual) {
            $solicitud->opciones = null;
        }

        $anotado = $this->anotarPunto($solicitud, $cual, $punto['lat'], $punto['lng'], $direccion, $avisos);

        // RN-115: el bot dice qué lugar encontró, para que el cliente lo revise.
        if ($anotado) {
            $this->notasDeUbicacion[] = $this->frases->decir('enlace_ubicado', ['nombre' => $this->lugarCorto($direccion)]);
        }

        return $anotado;
    }

    /** "Sayer Recubrimientos, Valle Hermoso, 38010 Celaya, Gto." → "Sayer Recubrimientos, Valle Hermoso". */
    private function lugarCorto(string $direccion): string
    {
        return implode(',', array_slice(explode(',', $direccion), 0, 2));
    }

    /**
     * La dirección que se está preguntando; si no se pregunta ninguna, la que falta según el sentido.
     *
     * @return 'entrega'|'recogida'
     */
    private function puntoQueSePregunta(WhatsappSolicitud $solicitud): string
    {
        if (in_array($solicitud->paso, self::PASOS_DE_DIRECCION, true)) {
            return $this->datoDelPaso((string) $solicitud->paso) === 'entrega' ? 'entrega' : 'recogida';
        }

        if ($solicitud->paso === 'opciones' && isset($solicitud->opciones['punto'])) {
            return $solicitud->opciones['punto'] === 'recogida' ? 'recogida' : 'entrega';
        }

        // Al recibir y en la comida (spec tenant/048 §6), lo primero que se ubica es dónde se recoge;
        // al enviar, a dónde se lleva.
        if ($solicitud->recibe() || $solicitud->esComida()) {
            return ! $solicitud->tieneRecogida() ? 'recogida' : 'entrega';
        }

        return ! $solicitud->tieneEntrega() ? 'entrega' : 'recogida';
    }

    /**
     * @param  'entrega'|'recogida'  $punto
     * @param  array<string, string>  $avisos  dato => aviso
     */
    private function usarDireccionOfrecida(WhatsappSolicitud $solicitud, ?Cliente $cliente, string $punto, array &$avisos): bool
    {
        // spec tenant/049, RN-19: la recogida que se ofreció salió de la ficha.
        if ($solicitud->ficha_ofrecida && $solicitud->id_direccion_ofrecida === null) {
            $ficha = $solicitud->conversacion;

            if ($punto !== 'recogida' || $ficha === null || ! $ficha->tieneRecogidaRecordada()) {
                return false;
            }

            $solicitud->recogida_texto = mb_substr((string) $ficha->recogida_direccion, 0, 255);

            return $this->anotarPunto($solicitud, 'recogida', (float) $ficha->recogida_lat, (float) $ficha->recogida_lng, (string) $ficha->recogida_direccion, $avisos);
        }

        $guardada = $cliente?->direcciones()->whereKey($solicitud->id_direccion_ofrecida)->first();

        if ($guardada === null || $guardada->latitud === null || $guardada->longitud === null) {
            return false;
        }

        $solicitud->{"{$punto}_texto"} = $guardada->calle;

        return $this->anotarPunto($solicitud, $punto, (float) $guardada->latitud, (float) $guardada->longitud, $guardada->calle, $avisos);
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
        $this->minutosCotizados = $cotizacion->minutos;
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
     * RN-42, con la versión 1.9: dice el sentido con sus palabras (RN-106), las indicaciones de cada
     * punto (RN-125). Sin el enlace "Ver en el mapa" desde la versión 1.12 (RN-159).
     *
     * @param  Promocion|null  $promocion  spec tenant/044, §7: el envío va gratis con ella.
     */
    private function resumen(WhatsappSolicitud $solicitud, bool $conAvisos, ?Promocion $promocion = null, ?string $telefono = null): string
    {
        if ($solicitud->esComida()) {
            return $this->resumenDeComida($solicitud, $conAvisos, $promocion, $telefono);
        }

        $recibe = $solicitud->recibe();
        $quienEntrega = $solicitud->contacto_recogida_nombre ?: 'quien te lo entrega';
        // RN-06 (versión 1.9): "remitente" es quien entrega en la recogida; "destinatario", quien recibe.
        $paga = match (true) {
            $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE => $recibe ? $quienEntrega : 'tú',
            default => $recibe ? 'tú' : $solicitud->destinatario_nombre,
        };
        $normal = (float) $solicitud->importe_envio;
        // RN-23: lo gratis es solo el envío; el regreso se calcula sobre la tarifa normal.
        $envio = $promocion !== null ? 0.0 : $normal;
        $lineaEnvio = "🛵 Envío: {$this->pesos($normal)} ({$solicitud->km} km), lo paga {$paga}";

        if ($promocion !== null) {
            // "Te quedan" ya cuenta el envío de este resumen.
            $quedan = max(0, $this->promociones->restantesDe($promocion, (string) $telefono) - 1);
            $paraQuien = $paga === 'tú' ? '' : " para {$paga}";
            $lineaEnvio = "🛵 Envío: ~{$this->pesos($normal)}~ {$this->pesos(0)} ({$solicitud->km} km), gratis{$paraQuien} con {$promocion->codigo} 🎁 (te quedan {$quedan})";
        }

        $telefonoEntrega = $solicitud->contacto_recogida_telefono !== null && $solicitud->contacto_recogida_telefono !== ''
            ? ", {$solicitud->contacto_recogida_telefono}"
            : '';

        $lineas = [
            $this->frases->decir('resumen'),
            '',
            ($recibe ? '🎁 Te traemos: ' : '🎁 Envías: ').$solicitud->descripcion_paquete,
            // RN-69.
            ...($solicitud->programada()
                ? ['🕐 Programado para '.HoraOperacion::enPalabras((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)]
                : []),
            "📦 Recoger en: {$solicitud->recogida_direccion}",
            ...($recibe ? ["👤 Entrega: {$quienEntrega}{$telefonoEntrega}"] : []),
            // spec 031 v1.11, RN-157: al enviar, solo si lo entrega otra persona.
            ...($solicitud->entregaOtraPersona() ? ["🙋 Entrega: {$quienEntrega}{$telefonoEntrega}"] : []),
            ...(($solicitud->recogida_referencias ?? '') !== '' ? ["📝 Al recoger: {$solicitud->recogida_referencias}"] : []),
            ($recibe ? '📍 Te lo llevamos a: ' : '📍 Entregar en: ').$solicitud->entrega_direccion,
            ...(($solicitud->entrega_referencias ?? '') !== '' ? ["📝 Al entregar: {$solicitud->entrega_referencias}"] : []),
            ...($recibe ? [] : ["👤 Recibe: {$solicitud->destinatario_nombre}, {$solicitud->destinatario_telefono}"]),
            // RN-156: el teléfono del cliente es el de su WhatsApp.
            $this->frases->decir('telefono_del_cliente'),
            $lineaEnvio,
            // spec tenant/045, RN-79.
            ...($solicitud->tarifa_nocturna ? ['🌙 '.$this->frases->decir('incluye_tarifa_nocturna')] : []),
        ];

        if ($solicitud->cobro_producto === ExtraccionPedido::SI) {
            $producto = (float) $solicitud->importe_producto;
            $total = $producto + $envio;
            $regreso = round($normal * PedidoEstadoService::PORCENTAJE_TARIFA_REGRESO / 100, 2);

            $lineas[] = "💵 Producto: {$this->pesos($producto)}";

            if ($recibe) {
                $lineas[] = "💰 Pagas en total al recibir: {$this->pesos($total)}";
                $lineas[] = '';
                $lineas[] = "Al recoger, el repartidor le paga {$this->pesos($producto)} a {$quienEntrega} por el producto, y tú se lo pagas al recibir junto con el envío.";
            } else {
                $lineas[] = "💰 {$solicitud->destinatario_nombre} paga en total: {$this->pesos($total)}";
                $lineas[] = '';
                // D9, D10 y RN-09.
                $lineas[] = $promocion !== null
                    ? "Al recoger, el repartidor te adelanta {$this->pesos($producto)} por el producto. Si {$solicitud->destinatario_nombre} no paga, te regresa el paquete y tú le devuelves {$this->pesos($producto + $regreso)}: el adelanto y {$this->pesos($regreso)} por el regreso."
                    : "Al recoger, el repartidor te adelanta {$this->pesos($producto)} por el producto. Si {$solicitud->destinatario_nombre} no paga, te regresa el paquete y tú le devuelves {$this->pesos($producto + $normal + $regreso)}: el adelanto, el envío y {$this->pesos($regreso)} por el regreso.";
            }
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

    /**
     * spec tenant/048, RN-31 y RN-32: el resumen de la comida, con lo que se cobra al cliente y lo
     * que pasa con el dinero en cada combinación (§7). `$conPregunta` en falso: para la confirmación
     * (RN-38), sin la pregunta ni el aviso del permiso.
     */
    private function resumenDeComida(WhatsappSolicitud $solicitud, bool $conAvisos, ?Promocion $promocion, ?string $telefono, bool $conPregunta = true): string
    {
        $negocio = (string) $solicitud->nombre_negocio;
        $recibe = (string) $solicitud->destinatario_nombre;
        $restaurantePaga = $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE;
        $cobra = $solicitud->cobro_producto === ExtraccionPedido::SI;
        $comida = $cobra ? (float) $solicitud->importe_producto : 0.0;
        $normal = (float) $solicitud->importe_envio;
        // spec tenant/044, RN-23: con envío gratis, nadie paga el envío; el regreso va sobre la tarifa normal.
        $envio = $promocion !== null ? 0.0 : $normal;
        $regreso = round($normal * PedidoEstadoService::PORCENTAJE_TARIFA_REGRESO / 100, 2);
        $quienPaga = $restaurantePaga ? $negocio : $recibe;
        $lineaEnvio = "🛵 Envío: {$this->pesos($normal)} ({$solicitud->km} km), lo paga {$quienPaga}";

        if ($promocion !== null) {
            $quedan = max(0, $this->promociones->restantesDe($promocion, (string) $telefono) - 1);
            $lineaEnvio = "🛵 Envío: ~{$this->pesos($normal)}~ {$this->pesos(0)} ({$solicitud->km} km), gratis con {$promocion->codigo} 🎁 (te quedan {$quedan})";
        }

        // RN-28: lo que paga el cliente al recibir.
        $total = $comida + ($restaurantePaga ? 0.0 : $envio);

        $lineas = [
            $this->frases->decir('comida_resumen'),
            '',
            (string) $solicitud->descripcion_paquete,
            '⏱️ '.$this->preparacionEnPalabras($solicitud),
            "📦 Recoger en: {$solicitud->recogida_direccion}",
            ...(($solicitud->recogida_referencias ?? '') !== '' ? ["📝 Al recoger: {$solicitud->recogida_referencias}"] : []),
            "📍 Entregar en: {$solicitud->entrega_direccion}",
            ...(($solicitud->entrega_referencias ?? '') !== '' ? ["📝 Al entregar: {$solicitud->entrega_referencias}"] : []),
            "👤 Recibe: {$recibe}, {$solicitud->destinatario_telefono}",
            $cobra ? "💵 Comida: por cobrar {$this->pesos($comida)}" : '💵 Comida: ya pagada',
            $lineaEnvio,
            ...($solicitud->tarifa_nocturna ? ['🌙 '.$this->frases->decir('incluye_tarifa_nocturna')] : []),
            $total > 0 ? "💰 {$recibe} paga al recibir: {$this->pesos($total)}" : "💰 {$recibe} no paga nada al recibir",
        ];

        if ($cobra) {
            $lineas[] = '';

            if ($restaurantePaga) {
                // RN-24 a RN-27: el envío del restaurante se descuenta de lo que el repartidor adelanta.
                $lineas[] = $comida > $envio
                    ? ($envio > 0
                        ? "Al recoger, el repartidor te entrega {$this->pesos($comida - $envio)} ({$this->pesos($comida)} de la comida menos {$this->pesos($envio)} del envío)."
                        : "Al recoger, el repartidor te entrega {$this->pesos($comida)} por la comida.")
                    : "Al recoger, tú le pagas {$this->pesos($envio - $comida)} al repartidor (el envío menos la comida).";
                $lineas[] = "Si {$recibe} no paga, te regresa la comida y tú le pagas {$this->pesos($comida + $regreso)}, con {$this->pesos($regreso)} por el regreso.";
            } else {
                // D9, D10 y RN-09 de la spec 031, como hoy.
                $devuelve = $comida + $envio + $regreso;
                $lineas[] = "Al recoger, el repartidor te adelanta {$this->pesos($comida)} por la comida. Si {$recibe} no paga, te regresa la comida y tú le devuelves {$this->pesos($devuelve)}: el adelanto, "
                    .($envio > 0 ? 'el envío ' : '')."y {$this->pesos($regreso)} por el regreso.";
            }
        }

        if ($conPregunta && $conAvisos) {
            $lineas[] = '';
            $lineas[] = $this->frases->decir('resumen_avisos');
        }

        if ($conPregunta) {
            $lineas[] = '';
            $lineas[] = $this->frases->decir('comida_resumen_pregunta');
        }

        return implode("\n", $lineas);
    }

    /**
     * spec tenant/048, RN-31: "Listo ya", "Listo a las 13:47 · buscamos la moto a las 13:30" o, si
     * se publica al confirmar, "Listo a las 13:22".
     */
    private function preparacionEnPalabras(WhatsappSolicitud $solicitud): string
    {
        if ($solicitud->lista_en === null || (int) $solicitud->minutos_preparacion === 0) {
            return 'Listo ya';
        }

        $lista = 'Listo a las '.Carbon::instance($solicitud->lista_en)->setTimezone(HoraOperacion::zona())->format('H:i');
        $busqueda = $this->horaDeBusqueda($solicitud);

        return $busqueda === null ? $lista : "{$lista} · buscamos la moto a las {$busqueda}";
    }

    /** spec tenant/048, RN-20 y RN-38: a qué hora se publica un pedido de comida agendado. */
    private function horaDeBusqueda(WhatsappSolicitud $solicitud): ?string
    {
        if (! $solicitud->programada()) {
            return null;
        }

        return HoraOperacion::momento((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)
            ->subMinutes(PublicarPedidosAgendados::ANTICIPACION_MINUTOS)
            ->format('H:i');
    }

    private function atenderBoton(string $boton, ?WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        // spec tenant/049: los botones de la bienvenida, la cotización, la prueba y el registro.
        if (in_array($boton, VentasWhatsappService::BOTONES, true)) {
            return $this->atenderBotonDeVentas($boton, $solicitud, $conversacion, $cliente);
        }

        if ($boton === self::BOTON_CANCELAR) {
            return $this->cancelar($solicitud);
        }

        // spec 031 v1.9, RN-102: Enviar algo / Recibir algo, y Enviar comida (spec tenant/048, RN-01).
        // Si la hoja ya venció, empieza otra.
        if (in_array($boton, [self::BOTON_ENVIAR, self::BOTON_RECIBIR, self::BOTON_COMIDA], true)) {
            $solicitud ??= new WhatsappSolicitud(['id_conversacion' => $conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA]);

            if ($solicitud->estado === WhatsappSolicitud::CONFIRMANDO) {
                return $this->texto('pulsa_boton');
            }

            $solicitud->sentido = match (true) {
                $boton === self::BOTON_RECIBIR => WhatsappSolicitud::RECIBIR,
                // RN-03: un botón viejo con el interruptor ya apagado sigue como Enviar.
                $boton === self::BOTON_COMIDA && ConfiguracionTenant::envioComidaWhatsapp() => WhatsappSolicitud::COMIDA,
                default => WhatsappSolicitud::ENVIAR,
            };

            // spec tenant/049, RN-57: la prueba que empezó guarda qué eligió.
            if ($solicitud->esPrueba()) {
                $conversacion->eventosComerciales()
                    ->where('evento', WhatsappEventoComercial::PRUEBA_INICIADA)
                    ->whereNull('sentido')
                    ->latest('id_evento')
                    ->first()
                    ?->update(['sentido' => $solicitud->sentido]);
            }

            return $this->avanzar($solicitud, $conversacion, $cliente, '', false, []);
        }

        // spec tenant/048 §6: los botones de las preguntas de la comida.
        if (in_array($boton, [
            self::BOTON_COMIDA_PAGADA, self::BOTON_COMIDA_COBRAR, self::BOTON_PAGA_RESTAURANTE, self::BOTON_PAGA_CLIENTE,
            self::BOTON_LISTO_YA, self::BOTON_LISTO_15, self::BOTON_LISTO_OTRO, self::BOTON_INDICACIONES_SI,
            self::BOTON_INDICACIONES_NO, self::BOTON_GUARDADA_SI, self::BOTON_GUARDADA_NO,
        ], true)) {
            if ($solicitud === null) {
                return $this->texto('sin_pendiente');
            }

            if ($solicitud->estado === WhatsappSolicitud::CONFIRMANDO) {
                return $this->texto('pulsa_boton');
            }

            return $this->atenderBotonDeComida($boton, $solicitud, $conversacion, $cliente);
        }

        // spec 031 v1.11, RN-153: "Yo lo entrego" / "Otra persona".
        if ($boton === self::BOTON_YO_ENTREGO || $boton === self::BOTON_OTRA_ENTREGA) {
            if ($solicitud === null) {
                return $this->texto('sin_pendiente');
            }

            if ($solicitud->estado === WhatsappSolicitud::CONFIRMANDO) {
                return $this->texto('pulsa_boton');
            }

            $cambio = ! $solicitud->recibe() && $this->anotarQuienEntrega($solicitud, $boton === self::BOTON_YO_ENTREGO);

            return $this->avanzar($solicitud, $conversacion, $cliente, '', $cambio, []);
        }

        // RN-110: el cliente dice si lo que escribió era un envío nuevo o sobre el que va en curso.
        if ($boton === self::BOTON_NUEVO || $boton === self::BOTON_SOBRE_ENVIO) {
            return $this->nuevoOSobreEnvio($boton, $solicitud, $conversacion);
        }

        // RN-120 y RN-130: una de las opciones que se ofrecieron.
        if (str_starts_with($boton, self::PREFIJO_OPCION)) {
            if ($solicitud === null || $solicitud->opciones === null || ! isset($solicitud->opciones['lista'])) {
                return $solicitud === null ? $this->texto('sin_pendiente') : $this->avanzar($solicitud, $conversacion, $cliente, '', false, []);
            }

            $avisos = [];
            $numero = $boton === self::BOTON_OPCION_NO ? 0 : (int) substr($boton, strlen(self::PREFIJO_OPCION));
            $cambio = $this->elegirOpcion($solicitud, $numero, $avisos);

            return $this->avanzar($solicitud, $conversacion, $cliente, '', $cambio, $avisos);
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

            // spec tenant/048, RN-34.
            return $this->texto($solicitud->esComida() ? 'comida_que_cambiamos' : 'que_cambiamos');
        }

        return $this->confirmar($solicitud, $conversacion, $cliente);
    }

    /**
     * spec tenant/048 §6: lo que anota cada botón de la comida antes de seguir con la siguiente
     * pregunta. "Otro tiempo" y "Agregar indicaciones" piden el dato por escrito.
     */
    private function atenderBotonDeComida(string $boton, WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        $avisos = [];

        switch ($boton) {
            case self::BOTON_COMIDA_PAGADA:
                $solicitud->cobro_producto = ExtraccionPedido::NO;
                $solicitud->importe_producto = null;
                break;
            case self::BOTON_COMIDA_COBRAR:
                $solicitud->cobro_producto = ExtraccionPedido::SI;
                break;
            case self::BOTON_PAGA_RESTAURANTE:
                $solicitud->quien_paga = ExtraccionPedido::PAGA_REMITENTE;
                break;
            case self::BOTON_PAGA_CLIENTE:
                $solicitud->quien_paga = ExtraccionPedido::PAGA_DESTINATARIO;
                break;
            case self::BOTON_LISTO_YA:
            case self::BOTON_LISTO_15:
                $this->aplicarPreparacion($solicitud, $boton === self::BOTON_LISTO_YA ? 0 : 15, '', $avisos);
                break;
            case self::BOTON_LISTO_OTRO:
                $solicitud->paso = 'comida_minutos';
                $solicitud->minutos_preparacion = null;
                $solicitud->lista_en = null;
                $solicitud->fecha_servicio = null;
                $solicitud->hora_desde = null;

                return $this->avanzar($solicitud, $conversacion, $cliente, '', false, []);
            case self::BOTON_INDICACIONES_SI:
                $solicitud->fill(['paso' => 'comida_indicaciones_texto', 'indicaciones_preguntadas' => true])->save();

                return $this->texto('comida_indicaciones_texto');
            case self::BOTON_INDICACIONES_NO:
                $solicitud->indicaciones_preguntadas = true;
                break;
            case self::BOTON_GUARDADA_SI:
                $this->usarDireccionOfrecida($solicitud, $cliente, 'recogida', $avisos);
                break;
        }

        return $this->avanzar($solicitud, $conversacion, $cliente, '', $boton !== self::BOTON_GUARDADA_NO, $avisos);
    }

    /** RN-110. */
    private function nuevoOSobreEnvio(string $boton, ?WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion): RespuestaBot
    {
        $pendiente = $solicitud?->paso === 'nuevo_o_nota' ? $solicitud : null;

        if ($boton === self::BOTON_NUEVO) {
            $nueva = $pendiente ?? new WhatsappSolicitud(['id_conversacion' => $conversacion->id_conversacion, 'estado' => WhatsappSolicitud::ABIERTA]);
            $nueva->fill(['paso' => 'sentido', 'opciones' => null])->save();

            return new RespuestaBot($this->frases->decir('que_necesitas', [], $this->recientesDelBot), $this->botonesSentido());
        }

        $nota = (string) ($pendiente?->opciones['nota'] ?? '');
        $pendiente?->update(['estado' => WhatsappSolicitud::DESCARTADA]);
        $activo = $this->envioActivo($conversacion);

        return $activo === null ? $this->texto('sin_pendiente') : $this->anotarEnEnvio($activo, $nota);
    }

    /**
     * RN-20 y RN-44. La solicitud se toma con un UPDATE condicionado antes de crear el pedido: si
     * llegan dos confirmaciones, solo una lo crea.
     */
    private function confirmar(WhatsappSolicitud $solicitud, WhatsappConversacion $conversacion, ?Cliente $cliente): RespuestaBot
    {
        // spec tenant/048, RN-37: si la comida ya casi está lista, se publica de una vez en lugar de agendarla.
        if ($solicitud->esComida() && $solicitud->programada() && $solicitud->estado === WhatsappSolicitud::CONFIRMANDO
            && HoraOperacion::momento((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)->lt(now()->addMinutes(Programacion::ANTICIPACION_MINUTOS))) {
            $solicitud->fill(['fecha_servicio' => null, 'hora_desde' => null])->save();
        }

        // RN-67: si el cliente tardó en confirmar, la hora ya puede no servir. No se crea nada.
        $problema = $solicitud->programada() && ! $solicitud->esComida() && $solicitud->estado === WhatsappSolicitud::CONFIRMANDO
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
                $this->botonesDelResumen($solicitud),
            );
        }

        $tomada = WhatsappSolicitud::whereKey($solicitud->id_solicitud)
            ->where('estado', WhatsappSolicitud::CONFIRMANDO)
            ->whereNull('id_pedido')
            ->update(['estado' => WhatsappSolicitud::CONFIRMADA]);

        if ($tomada === 0) {
            // spec tenant/049, RN-33: la prueba ya se completó con el primer toque.
            if ($solicitud->esPrueba()) {
                return new RespuestaBot($this->frases->decir('prueba_ya_completada'), $this->ventas->botonesDespuesDeLaPrueba());
            }

            $folio = $solicitud->fresh()?->pedido?->numero_pedido;

            return $this->texto('ya_confirmado', ['folio' => $folio ?? 'tu pedido']);
        }

        // spec tenant/049, RN-31: una prueba termina aquí, sin ninguno de los efectos de un envío real.
        if ($solicitud->esPrueba()) {
            return $this->completarPrueba($solicitud, $conversacion);
        }

        // spec tenant/048, RN-06: un restaurante que todavía no quedó registrado, con el nombre del negocio.
        if ($solicitud->esComida() && $cliente === null && ($conversacion->telefono !== null || $solicitud->cliente_telefono !== null)) {
            $this->registrarCliente($conversacion, (string) $solicitud->nombre_negocio, $solicitud->cliente_telefono);
            $cliente = $this->clienteDe($conversacion);
        }

        // spec tenant/044, RN-20: el envío gratis se aparta en la misma transacción que crea el pedido.
        // Se aparta la promoción que el cliente vio en el resumen, no la que toque ahora.
        $telefono = $this->telefonoDe($conversacion);
        $idPromocion = $solicitud->id_promocion;
        $apartar = $idPromocion !== null
            ? fn (Pedido $nuevo) => $this->promociones->apartar((int) $idPromocion, $nuevo, $telefono)
            : null;

        try {
            // spec tenant/049, RN-32: la creación vuelve a revisar que la hoja sea de un envío real.
            $pedido = $this->creacion->crearDesdeWhatsapp($solicitud, $this->datosDelPedido($solicitud, $cliente), $apartar);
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
                $this->botonesDelResumen($solicitud),
            );
        } catch (\Throwable $e) {
            // Se devuelve a CONFIRMANDO para que el reintento del job lo intente otra vez.
            WhatsappSolicitud::whereKey($solicitud->id_solicitud)->update(['estado' => WhatsappSolicitud::CONFIRMANDO]);

            throw $e;
        }

        WhatsappSolicitud::whereKey($solicitud->id_solicitud)->update(['id_pedido' => $pedido->id_pedido]);
        $this->guardarDireccion($cliente, $solicitud);

        // spec tenant/049, RN-57: el primer envío real de alguien que llegó como prospecto.
        if ($this->ventas->yaRegistro($conversacion, WhatsappEventoComercial::PROSPECTO_NUEVO)
            && ! $this->ventas->yaRegistro($conversacion, WhatsappEventoComercial::PRIMER_ENVIO_REAL)) {
            $this->ventas->registrar($conversacion, WhatsappEventoComercial::PRIMER_ENVIO_REAL, null, $solicitud->sentido);
        }

        // RN-50: el primer pedido confirmado da el permiso; un "BAJA" anterior se respeta.
        if ($cliente !== null && $cliente->avisos_whatsapp === null) {
            $cliente->cambiarAvisosWhatsapp(true, 'Cliente por WhatsApp al confirmar su pedido');
        }

        // spec tenant/048, RN-41: el negocio queda en el cliente para el siguiente pedido.
        if ($solicitud->esComida()) {
            $cliente?->forceFill(['nombre_negocio' => mb_substr((string) $solicitud->nombre_negocio, 0, 120)])->save();

            return $this->confirmacionDeComida($solicitud, $pedido, $cliente, $idPromocion !== null ? Promocion::find($idPromocion) : null, $telefono);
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
     * spec tenant/048, RN-38 y RN-39: la confirmación de la comida, seguida del resumen. Solo dice que
     * ya se busca una moto si el pedido se publicó; si se agendó, dice a qué hora se busca.
     */
    private function confirmacionDeComida(WhatsappSolicitud $solicitud, Pedido $pedido, ?Cliente $cliente, ?Promocion $promocion, string $telefono): RespuestaBot
    {
        $variables = [
            'nombre' => $this->conNombre($cliente, (string) $solicitud->nombre_negocio),
            'folio' => (string) $pedido->numero_pedido,
            'flotilla' => (string) (tenant()?->nombre_comercial ?? ''),
        ];
        $busqueda = $this->horaDeBusqueda($solicitud);
        $confirmado = $busqueda !== null
            ? $this->frases->decir('comida_confirmado_agendado', [...$variables, 'hora' => $busqueda])
            : $this->frases->decir('comida_confirmado', $variables);

        $resumen = $this->resumenDeComida($solicitud, false, $promocion, $telefono, conPregunta: false);
        // El primer renglón del resumen ("Así quedaría tu envío:") ya no aplica.
        $resumen = implode("\n", array_slice(explode("\n", $resumen), 2));

        return new RespuestaBot(mb_substr($confirmado."\n\n".$resumen, 0, 1024));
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
        // spec 031 v1.9, RN-105: al recibir, quien recibe es el cliente, con el teléfono de su WhatsApp.
        $recibe = $solicitud->recibe();
        $telefonoCliente = $this->telefonoMexicano((string) $solicitud->conversacion?->telefono)
            ?? $solicitud->cliente_telefono
            ?? $this->telefonoMexicano((string) $cliente?->telefono);

        $datos = [
            'id_cliente' => $cliente?->id_cliente,
            'origen' => 'WHATSAPP',
            'nombre_solicitante' => $recibe ? ($solicitud->destinatario_nombre ?? $cliente?->nombre) : $solicitud->destinatario_nombre,
            'telefono_solicitante' => $recibe ? ($solicitud->destinatario_telefono ?? $telefonoCliente) : $solicitud->destinatario_telefono,
            'descripcion_paquete' => $solicitud->descripcion_paquete,
            // RN-123 y RN-127: lo que el repartidor ve en cada punto.
            // spec 031 v1.11, RN-153: al enviar, quien entrega va solo si es otra persona.
            'contacto_recogida_nombre' => $recibe || $solicitud->entregaOtraPersona() ? $solicitud->contacto_recogida_nombre : null,
            'contacto_recogida_telefono' => ($recibe || $solicitud->entregaOtraPersona()) && $solicitud->contacto_recogida_telefono !== '' ? $solicitud->contacto_recogida_telefono : null,
            'referencias_recogida' => $solicitud->recogida_referencias !== '' ? $solicitud->recogida_referencias : null,
            'referencias_entrega' => $solicitud->entrega_referencias !== '' ? $solicitud->entrega_referencias : null,
            'direccion_recogida' => mb_substr((string) $solicitud->recogida_direccion, 0, 255),
            'latitud_recogida' => $solicitud->recogida_lat,
            'longitud_recogida' => $solicitud->recogida_lng,
            'direccion_entrega' => mb_substr((string) $solicitud->entrega_direccion, 0, 255),
            'latitud_entrega' => $solicitud->entrega_lat,
            'longitud_entrega' => $solicitud->entrega_lng,
            ...$this->agenda($solicitud),
            'modalidad_pago' => match (true) {
                // spec tenant/048, D-03: el restaurante paga el envío y se cobra la comida.
                $cobra && $solicitud->esComida() && $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE => Pedido::REMITENTE_PAGA_ENVIO_PRODUCTOS,
                $cobra => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS',
                $solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE => 'REMITENTE_PAGA_ENVIO',
                default => 'RECEPTOR_PAGA_ENVIO',
            },
            'importe_envio' => $solicitud->importe_envio,
            'tarifa_nocturna' => (bool) $solicitud->tarifa_nocturna,
            'importe_cobro' => $cobra ? $solicitud->importe_producto : 0,
        ];

        if (! $solicitud->esComida()) {
            return $datos;
        }

        // spec tenant/048, RN-42: quien entrega es el restaurante, con el teléfono de su WhatsApp, y la
        // hora en que estará lista la comida va primero en las indicaciones de recogida (hora exacta).
        $preparacion = $solicitud->lista_en === null || (int) $solicitud->minutos_preparacion === 0
            ? '🍕 Ya está listo'
            : '🍕 Listo a las '.Carbon::instance($solicitud->lista_en)->setTimezone(HoraOperacion::zona())->format('H:i');
        $referencias = trim((string) $solicitud->recogida_referencias);

        return [
            ...$datos,
            'contacto_recogida_nombre' => mb_substr((string) $solicitud->nombre_negocio, 0, 120),
            'contacto_recogida_telefono' => $telefonoCliente,
            'referencias_recogida' => mb_substr($referencias !== '' ? "{$preparacion}; {$referencias}" : $preparacion, 0, PedidoNota::MAX_TEXTO),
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
        $desde = HoraOperacion::momento($fecha, (string) $solicitud->hora_desde)->format('H:i');

        return [
            'fecha_servicio' => $fecha,
            'hora_desde' => $desde,
            'hora_hasta' => Programacion::horaHasta($fecha, $desde),
            'lo_antes_posible' => false,
        ];
    }

    private function cancelar(?WhatsappSolicitud $solicitud): RespuestaBot
    {
        if ($solicitud === null || ! $solicitud->exists) {
            return $this->texto('sin_pendiente');
        }

        // spec tenant/049, RN-30: cancelar una prueba o una cotización la cierra sin más.
        if ($solicitud->esComercial()) {
            $prueba = $solicitud->esPrueba();
            $this->ventas->cerrarHoja($solicitud, WhatsappSolicitud::CANCELADA);

            return $prueba
                ? new RespuestaBot($this->frases->decir('prueba_cancelada'), $this->ventas->botonesBienvenida())
                : $this->texto('cancelado');
        }

        $solicitud->update(['estado' => WhatsappSolicitud::CANCELADA]);

        // spec tenant/048, RN-40: en la comida, de vuelta al menú con los tres botones.
        if ($solicitud->esComida()) {
            return new RespuestaBot(
                $this->frases->decir('cancelado').' '.$this->frases->decir('que_necesitas', [], $this->recientesDelBot),
                $this->botonesSentido(),
            );
        }

        return $this->texto('cancelado');
    }

    /**
     * La hoja abierta de la conversación. Una sin actividad en 2 horas se descarta (RN-45); una de
     * prueba o de cotización, en 7 días (spec tenant/049, RN-42).
     */
    private function solicitudVigente(WhatsappConversacion $conversacion): ?WhatsappSolicitud
    {
        $solicitud = WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)
            ->whereIn('estado', [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO])
            ->latest('id_solicitud')
            ->first();

        if ($solicitud !== null && $solicitud->updated_at->lt(now()->subHours($solicitud->horasDeVida()))) {
            if ($solicitud->esComercial()) {
                $this->ventas->cerrarHoja($solicitud, WhatsappSolicitud::DESCARTADA);
            } else {
                $solicitud->update(['estado' => WhatsappSolicitud::DESCARTADA]);
            }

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
     * La dirección del cliente queda guardada para ofrecerla la próxima vez (RN-40): la recogida al
     * enviar, la entrega al recibir (versión 1.9). Si ya existe, solo se marca como la más reciente.
     */
    private function guardarDireccion(?Cliente $cliente, WhatsappSolicitud $solicitud): void
    {
        if ($cliente === null) {
            return;
        }

        $punto = $solicitud->recibe() ? 'entrega' : 'recogida';
        $lat = (float) $solicitud->{"{$punto}_lat"};
        $lng = (float) $solicitud->{"{$punto}_lng"};

        $existente = $cliente->direcciones()
            ->whereBetween('latitud', [$lat - 0.0002, $lat + 0.0002])
            ->whereBetween('longitud', [$lng - 0.0002, $lng + 0.0002])
            ->first();

        // spec tenant/048, RN-08 y RN-41: la dirección del restaurante se guarda con su negocio.
        $alias = $solicitud->esComida() ? mb_substr((string) $solicitud->nombre_negocio, 0, 120) : 'WhatsApp';

        if ($existente !== null) {
            if ($solicitud->esComida()) {
                $existente->alias = $alias;
            }

            $existente->touch();

            return;
        }

        $cliente->direcciones()->create([
            'alias' => $alias,
            'calle' => mb_substr((string) $solicitud->{"{$punto}_direccion"}, 0, 255),
            'latitud' => $lat,
            'longitud' => $lng,
        ]);
    }

    /**
     * Lo anotado, en palabras, para que la IA entienda una respuesta corta.
     *
     * @return array<string, string>
     */
    private function hoja(WhatsappSolicitud $solicitud): array
    {
        $opciones = isset($solicitud->opciones['lista'])
            ? implode(' | ', array_map(fn (array $o, int $i) => ($i + 1).') '.$o['direccion'], $solicitud->opciones['lista'], array_keys($solicitud->opciones['lista'])))
            : null;

        return array_filter([
            'Sentido' => match ($solicitud->sentido) {
                WhatsappSolicitud::RECIBIR => 'el cliente recibe (le traen algo)',
                WhatsappSolicitud::ENVIAR => 'el cliente envía',
                WhatsappSolicitud::COMIDA => 'un restaurante manda comida a su cliente',
                default => null,
            },
            // spec tenant/048 §12.
            'Negocio' => $solicitud->nombre_negocio,
            // spec tenant/049, RN-29: el nombre que dio en una prueba.
            'Nombre de quien escribe' => $solicitud->nombre_contacto,
            'Comida' => ! $solicitud->esComida() || $solicitud->cobro_producto === null ? null
                : ($solicitud->cobro_producto === ExtraccionPedido::SI
                    ? 'por cobrar'.(($solicitud->importe_producto ?? 0) > 0 ? ' $'.$solicitud->importe_producto : '')
                    : 'ya pagada'),
            'Preparación' => $solicitud->lista_en !== null
                ? ((int) $solicitud->minutos_preparacion === 0 ? 'ya está lista' : 'lista en '.$solicitud->minutos_preparacion.' minutos')
                : null,
            'Qué se envía' => $solicitud->descripcion_paquete,
            'Para cuándo' => $solicitud->programada()
                ? $solicitud->fecha_servicio.' a las '.$solicitud->hora_desde
                : null,
            'Quien recibe' => $solicitud->destinatario_nombre,
            'Teléfono de quien recibe' => $solicitud->destinatario_telefono,
            'Entrega' => $solicitud->entrega_direccion ?? $solicitud->entrega_texto,
            'Recogida' => $solicitud->recogida_direccion ?? $solicitud->recogida_texto,
            'Quien le da el paquete al repartidor' => match ($solicitud->recibe() ? null : $solicitud->quien_entrega) {
                WhatsappSolicitud::ENTREGA_CLIENTE => 'el cliente mismo',
                WhatsappSolicitud::ENTREGA_OTRA => 'otra persona',
                default => null,
            },
            'Quien entrega en la recogida' => $solicitud->contacto_recogida_nombre,
            'Teléfono de quien entrega' => $solicitud->contacto_recogida_telefono,
            'Indicaciones al recoger' => $solicitud->recogida_referencias,
            'Indicaciones al entregar' => $solicitud->entrega_referencias,
            'Opciones ofrecidas' => $opciones,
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

            // spec tenant/042 v1.7, RN-15 y spec tenant/049, RN-12: con el agente de ventas, las tarifas.
            if ($extraccion->preguntaFrecuente === self::PREGUNTA_PRECIO && $this->ventas->activo()) {
                $precios = $this->ventas->textoDePrecios();

                if ($precios !== null) {
                    return $precios;
                }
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

        return new RespuestaBot($this->frases->decir('retomar').' '.$respuesta->texto, [], $respuesta->enlace, $respuesta->previos);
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

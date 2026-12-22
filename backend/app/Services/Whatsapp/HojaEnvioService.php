<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Models\Tenant\Cliente;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\CotizacionPedidoService;
use App\Services\ResultadoCotizacion;
use App\Support\HoraOperacion;
use App\Support\HorarioAtencion;
use App\Support\Programacion;
use App\Support\TelefonoMexicano;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * spec tenant/050, F2-01: las piezas de la hoja de envío (`WhatsappSolicitud`) que usan el bot de
 * WhatsApp y el agente de logística: anotar y limpiar puntos, cotizar, validar teléfono y hora, y
 * anotar indicaciones y quién entrega. Se movieron tal cual desde ConversacionWhatsappService.
 */
class HojaEnvioService
{
    /** spec tenant/031, D26 y RN-67: un programado empieza a más tardar dentro de 24 horas. */
    private const HORAS_MAXIMAS_PROGRAMADO = 24;

    public function __construct(
        private readonly CotizacionPedidoService $cotizacion,
        private readonly FrasesBot $frases,
    ) {}

    /**
     * @param  'entrega'|'recogida'  $punto
     * @param  array<string, string>  $avisos  dato => aviso
     */
    public function anotarPunto(WhatsappSolicitud $solicitud, string $punto, float $lat, float $lng, string $direccion, array &$avisos): bool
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
    public function limpiarPunto(WhatsappSolicitud $solicitud, string $punto): void
    {
        $solicitud->{"{$punto}_direccion"} = null;
        $solicitud->{"{$punto}_lat"} = null;
        $solicitud->{"{$punto}_lng"} = null;
        // Otra dirección es otra distancia: el precio se vuelve a calcular.
        $this->olvidarPrecio($solicitud);
        $solicitud->km = null;
    }

    /** Sin precio: el siguiente resumen lo vuelve a calcular. */
    public function olvidarPrecio(WhatsappSolicitud $solicitud): void
    {
        $solicitud->importe_envio = null;
        $solicitud->cotizado_en = null;
        $solicitud->tarifa_nocturna = false;
    }

    /**
     * RN-01 y RN-02: la tarifa la calcula el servidor con la distancia por calle, o no se cotiza.
     * Devuelve la cotización (para sus minutos, 049 RN-21) o nulo si no se pudo.
     */
    public function cotizar(WhatsappSolicitud $solicitud): ?ResultadoCotizacion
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
            return null;
        }

        $solicitud->km = round((float) $cotizacion->km, 1);
        $solicitud->importe_envio = $cotizacion->importeEnvio;
        // spec tenant/045, RN-78: con qué horario y cuándo, para respetar el precio 5 minutos.
        $solicitud->cotizado_en = now();
        $solicitud->tarifa_nocturna = $cotizacion->nocturna;

        return $cotizacion;
    }

    /** spec tenant/045, RN-02: ahora para "lo antes posible"; el inicio para un programado. */
    public function momentoDe(WhatsappSolicitud $solicitud): CarbonInterface
    {
        return $solicitud->programada()
            ? HoraOperacion::momento((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)
            : now();
    }

    public function telefonoMexicano(string $telefono): ?string
    {
        return TelefonoMexicano::diezDigitos($telefono);
    }

    /**
     * RN-67: la frase que explica por qué no se puede esa hora, o `null` si sí se puede.
     *
     * @return array{0: string, 1: array<string, string>}|null
     */
    public function problemaConLaHora(string $fecha, string $hora): ?array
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
     * RN-121 y RN-123: suma las calles de cruce ("Entre …") y las indicaciones a las del punto, sin
     * repetir, hasta 500 caracteres.
     *
     * @param  'entrega'|'recogida'  $punto
     */
    public function anotarIndicaciones(WhatsappSolicitud $solicitud, string $punto, string $entreCalles, string $indicaciones): bool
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
     * RN-153: si el paquete lo entrega el cliente o alguien más. Si lo entrega él, se olvida a la
     * otra persona que se hubiera anotado.
     */
    public function anotarQuienEntrega(WhatsappSolicitud $solicitud, bool $elCliente): bool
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

    /**
     * spec tenant/050, F2-03: lo que falta en la hoja para mandar el resumen, en el orden en que lo
     * pregunta el bot, sin preguntar nada. Mismas reglas que `siguientePaso` del bot para Enviar y
     * Recibir (031 RN-64, RN-66, RN-151 a RN-153, RN-06, RN-37 y RN-39); una prueba las compara.
     * `registro`: el cliente nuevo se registra con el bot (spec tenant/050, T-11).
     *
     * @return list<string>
     */
    public function faltantes(WhatsappSolicitud $solicitud, ?Cliente $cliente): array
    {
        $faltan = [];
        // RN-39 y RN-156: sin cliente, el bot pide su nombre (y su teléfono si la conversación no lo trae).
        $registro = $cliente === null ? 'registro' : null;

        if ($solicitud->sentido === null) {
            $faltan[] = 'sentido';
        }

        if ($solicitud->pide_hora) {
            $faltan[] = 'hora';
        }

        if ($solicitud->descripcion_paquete === null) {
            $faltan[] = 'descripcion_paquete';
        }

        if ($solicitud->recibe()) {
            if ($solicitud->contacto_recogida_nombre === null) {
                $faltan[] = 'contacto_recogida_nombre';
            }

            // Vacío: el cliente no lo sabe y se sigue sin él.
            if ($solicitud->contacto_recogida_telefono === null) {
                $faltan[] = 'contacto_recogida_telefono';
            }

            if (! $solicitud->tieneRecogida()) {
                $faltan[] = 'recogida';
            }

            if (! $solicitud->indicaciones_preguntadas && ($solicitud->recogida_referencias ?? '') === '') {
                $faltan[] = 'indicaciones_recogida';
            }

            if ($registro !== null) {
                $faltan[] = $registro;
            }

            if (! $solicitud->tieneEntrega()) {
                $faltan[] = 'entrega';
            }
        } else {
            if ($solicitud->destinatario_nombre === null) {
                $faltan[] = 'destinatario_nombre';
            }

            if (! $solicitud->tieneEntrega()) {
                $faltan[] = 'entrega';
            }

            if ($solicitud->destinatario_telefono === null) {
                $faltan[] = 'destinatario_telefono';
            }

            if ($solicitud->quien_entrega === null) {
                $faltan[] = 'quien_entrega';
            }

            if ($solicitud->entregaOtraPersona()) {
                if ($solicitud->contacto_recogida_nombre === null) {
                    $faltan[] = 'contacto_recogida_nombre';
                }

                if ($solicitud->contacto_recogida_telefono === null) {
                    $faltan[] = 'contacto_recogida_telefono';
                }
            }

            if ($registro !== null) {
                $faltan[] = $registro;
            }

            if (! $solicitud->tieneRecogida()) {
                $faltan[] = 'recogida';
            }
        }

        // RN-06: quien entrega paga y se cobra un producto no se admite en esta versión.
        if ($solicitud->quien_paga === null
            || ($solicitud->quien_paga === ExtraccionPedido::PAGA_REMITENTE && $solicitud->cobro_producto === ExtraccionPedido::SI)) {
            $faltan[] = 'quien_paga';
        }

        // RN-37: siempre se pregunta.
        if ($solicitud->cobro_producto === null) {
            $faltan[] = 'cobro_producto';
        } elseif ($solicitud->cobro_producto === ExtraccionPedido::SI && ($solicitud->importe_producto ?? 0) <= 0) {
            $faltan[] = 'importe_producto';
        }

        return array_values(array_unique($faltan));
    }
}

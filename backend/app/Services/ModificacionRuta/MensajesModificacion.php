<?php

declare(strict_types=1);

namespace App\Services\ModificacionRuta;

use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoModificacion;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\WhatsappNumero;
use App\Services\Whatsapp\PlantillasWhatsapp;
use App\Services\Whatsapp\WhatsappClient;
use App\Support\TelefonoMexicano;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;

/**
 * Los WhatsApp de un cambio de ruta (spec tenant/046, §9 y RN-36). Con la ventana de 24 horas
 * abierta manda un mensaje con botones, sin costo; si no, la plantilla aprobada. Cada botón lleva el
 * identificador de la solicitud (RN-37).
 */
class MensajesModificacion
{
    /** Acciones de los botones (RN-37). */
    public const AUTORIZAR = 'A';

    public const RECHAZAR = 'R';

    public const PAGA_RECEPTOR = 'PR';

    public const PAGO_ACUERDO = 'PA';

    public const RECEPTOR_ACEPTA = 'RA';

    public const RECEPTOR_NO_ACEPTA = 'RN';

    public const PREFIJO = 'MR';

    public const VIA_BOTONES = 'BOTONES';

    public const VIA_PLANTILLA = 'PLANTILLA';

    public function __construct(private readonly WhatsappClient $cliente) {}

    public function numeroDeLaFlotilla(): ?WhatsappNumero
    {
        return WhatsappNumero::where('id_tenant', tenant()?->getTenantKey())->where('estado', 'Activo')->oldest('id_numero')->first();
    }

    /** La conversación de un teléfono (10 dígitos) con la ventana de 24 horas abierta, o `null`. */
    public function conversacionAbierta(string $diezDigitos): ?WhatsappConversacion
    {
        $conversacion = WhatsappConversacion::where('telefono', 'like', "%{$diezDigitos}")->latest('ultimo_mensaje_en')->first();
        $cierra = $conversacion?->ventanaCierraEn();

        return $cierra !== null && $cierra->isFuture() ? $conversacion : null;
    }

    /**
     * El mensaje al cliente (plantillas 1 a 3).
     *
     * @return array{wamid: string, via: string}
     *
     * @throws RequestException si Meta lo rechaza.
     */
    public function pedirAlCliente(PedidoModificacion $solicitud, Pedido $pedido, bool $conReceptor): array
    {
        [$plantilla, $acciones] = match (true) {
            $solicitud->flujo === PedidoModificacion::FLUJO_SIMPLE => [PlantillasWhatsapp::CAMBIO_RUTA_AUTORIZAR, [self::AUTORIZAR, self::RECHAZAR]],
            $conReceptor => [PlantillasWhatsapp::CAMBIO_RUTA_OPCIONES, [self::PAGA_RECEPTOR, self::PAGO_ACUERDO, self::RECHAZAR]],
            default => [PlantillasWhatsapp::CAMBIO_RUTA_OPCIONES_SIN_RECEPTOR, [self::PAGO_ACUERDO, self::RECHAZAR]],
        };

        $variables = [
            (string) $pedido->numero_pedido,
            $this->cambio($solicitud),
            $this->km((float) $solicitud->distancia_nueva_km).' (antes '.$this->km((float) $solicitud->distancia_vigente_km).')',
            $this->tarifa($solicitud),
        ];

        return $this->enviarConBotones($solicitud->telefono_cliente, $plantilla, $variables, $solicitud->uuid, $acciones);
    }

    /**
     * El mensaje al receptor (plantilla 4).
     *
     * @return array{wamid: string, via: string}
     *
     * @throws RequestException si Meta lo rechaza.
     */
    public function pedirAlReceptor(PedidoModificacion $solicitud, Pedido $pedido): array
    {
        $variables = [
            (string) $pedido->numero_pedido,
            $this->cambio($solicitud),
            $this->dinero((float) $solicitud->adicional).' MXN',
        ];

        return $this->enviarConBotones((string) $solicitud->telefono_receptor, PlantillasWhatsapp::CAMBIO_RUTA_RECEPTOR, $variables, $solicitud->uuid, [self::RECEPTOR_ACEPTA, self::RECEPTOR_NO_ACEPTA]);
    }

    /**
     * Texto libre a quien acaba de tocar un botón (su ventana está abierta). Un fallo solo se anota:
     * el cambio ya quedó registrado y el aviso es cortesía.
     */
    public function avisar(?string $diezDigitos, string $texto): void
    {
        $numero = $this->numeroDeLaFlotilla();
        $conversacion = $diezDigitos !== null ? $this->conversacionAbierta($diezDigitos) : null;

        if ($numero === null || $conversacion === null) {
            return;
        }

        try {
            $wamid = $this->cliente->enviarTexto($numero, $conversacion, $texto);
            $this->guardar($conversacion, $wamid, $texto, 'text');
        } catch (\Throwable $e) {
            Log::warning('WhatsApp: no se pudo mandar un aviso del cambio de ruta.', ['error' => $e->getMessage()]);
        }
    }

    public function textoCambio(PedidoModificacion $solicitud): string
    {
        return $this->cambio($solicitud);
    }

    public function dinero(float $importe): string
    {
        return '$'.number_format($importe, fmod($importe, 1.0) === 0.0 ? 0 : 2);
    }

    /**
     * @param  list<string>  $variables
     * @param  list<string>  $acciones
     * @return array{wamid: string, via: string}
     *
     * @throws RequestException
     */
    private function enviarConBotones(string $diezDigitos, string $plantilla, array $variables, string $uuid, array $acciones): array
    {
        $numero = $this->numeroDeLaFlotilla();

        if ($numero === null) {
            throw new ModificacionRechazada('SIN_WHATSAPP_FLOTILLA', 'La flotilla no tiene un número de WhatsApp conectado.');
        }

        $definicion = PlantillasWhatsapp::PLANTILLAS[$plantilla];
        $cargas = array_map(fn (string $accion) => self::PREFIJO.":{$uuid}:{$accion}", $acciones);
        $texto = $this->rellenar($definicion['texto'], $variables);
        $conversacion = $this->conversacionAbierta($diezDigitos);

        if ($conversacion !== null) {
            $botones = array_combine($cargas, $definicion['botones'] ?? []);
            $wamid = $this->cliente->enviarBotones($numero, $conversacion, $texto, $botones);
            $this->guardar($conversacion, $wamid, $texto, 'interactive');

            return ['wamid' => $wamid, 'via' => self::VIA_BOTONES];
        }

        $wamid = $this->cliente->enviarPlantilla($numero, TelefonoMexicano::paraWhatsapp($diezDigitos), $plantilla, $variables, $cargas);

        return ['wamid' => $wamid, 'via' => self::VIA_PLANTILLA];
    }

    private function cambio(PedidoModificacion $solicitud): string
    {
        $partes = array_filter([
            $solicitud->cambia_recogida ? 'recogida en '.($solicitud->recogida_nueva['direccion'] ?? '') : null,
            $solicitud->cambia_entrega ? 'entrega en '.($solicitud->entrega_nueva['direccion'] ?? '') : null,
        ]);

        return implode(' y ', $partes);
    }

    private function tarifa(PedidoModificacion $solicitud): string
    {
        $nuevo = $this->dinero((float) $solicitud->importe_nuevo);

        if ((float) $solicitud->adicional <= 0) {
            return "{$nuevo} MXN, sin cambio de tarifa";
        }

        return "{$nuevo} MXN (antes ".$this->dinero((float) $solicitud->importe_anterior).', +'.$this->dinero((float) $solicitud->adicional).')';
    }

    private function km(float $km): string
    {
        return rtrim(rtrim(number_format($km, 1, '.', ''), '0'), '.').' km';
    }

    /**
     * @param  list<string>  $variables
     */
    private function rellenar(string $texto, array $variables): string
    {
        foreach ($variables as $indice => $valor) {
            $texto = str_replace('{{'.($indice + 1).'}}', $valor, $texto);
        }

        return $texto;
    }

    private function guardar(WhatsappConversacion $conversacion, string $wamid, string $texto, string $tipo): void
    {
        WhatsappMensaje::create([
            'id_conversacion' => $conversacion->id_conversacion,
            'wamid' => $wamid,
            'direccion' => WhatsappMensaje::SALIENTE,
            'tipo' => $tipo,
            'texto' => $texto,
            'enviado_en' => now(),
        ]);
    }
}

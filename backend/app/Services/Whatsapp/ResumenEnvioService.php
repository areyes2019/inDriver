<?php

declare(strict_types=1);

namespace App\Services\Whatsapp;

use App\Console\Commands\PublicarPedidosAgendados;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\PedidoEstadoService;
use App\Services\Promociones\PromocionService;
use App\Support\HoraOperacion;
use Illuminate\Support\Carbon;

/**
 * spec tenant/050, F2-01: el resumen de la hoja de envío con sus botones (031 RN-42, 048 RN-31 a
 * RN-33), que usan el bot de WhatsApp y el agente de logística. Se movió tal cual desde
 * ConversacionWhatsappService; Confirmar lo sigue atendiendo el bot.
 */
class ResumenEnvioService
{
    public function __construct(
        private readonly FrasesBot $frases,
        private readonly PromocionService $promociones,
    ) {}

    /**
     * RN-42, con la versión 1.9: dice el sentido con sus palabras (RN-106), las indicaciones de cada
     * punto (RN-125). Sin el enlace "Ver en el mapa" desde la versión 1.12 (RN-159).
     *
     * @param  Promocion|null  $promocion  spec tenant/044, §7: el envío va gratis con ella.
     */
    public function resumen(WhatsappSolicitud $solicitud, bool $conAvisos, ?Promocion $promocion = null, ?string $telefono = null): string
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
    public function resumenDeComida(WhatsappSolicitud $solicitud, bool $conAvisos, ?Promocion $promocion, ?string $telefono, bool $conPregunta = true): string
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
    public function horaDeBusqueda(WhatsappSolicitud $solicitud): ?string
    {
        if (! $solicitud->programada()) {
            return null;
        }

        return HoraOperacion::momento((string) $solicitud->fecha_servicio, (string) $solicitud->hora_desde)
            ->subMinutes(PublicarPedidosAgendados::ANTICIPACION_MINUTOS)
            ->format('H:i');
    }

    /**
     * RN-42; en comida, con los títulos de la spec tenant/048 (RN-33) y los mismos ids.
     *
     * @return array<string, string>
     */
    public function botonesDelResumen(WhatsappSolicitud $solicitud): array
    {
        return $solicitud->esComida()
            ? [ConversacionWhatsappService::BOTON_CONFIRMAR => 'Confirmar envío', ConversacionWhatsappService::BOTON_CORREGIR => 'Modificar datos', ConversacionWhatsappService::BOTON_CANCELAR => 'Cancelar']
            : [ConversacionWhatsappService::BOTON_CONFIRMAR => 'Confirmar', ConversacionWhatsappService::BOTON_CORREGIR => 'Corregir', ConversacionWhatsappService::BOTON_CANCELAR => 'Cancelar'];
    }

    /** "$1,234.50": como se escriben los importes en los mensajes. */
    public static function enPesos(?float $importe): string
    {
        return '$'.number_format((float) $importe, 2);
    }

    private function pesos(?float $importe): string
    {
        return self::enPesos($importe);
    }
}

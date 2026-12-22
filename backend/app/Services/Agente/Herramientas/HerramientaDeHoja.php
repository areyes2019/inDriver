<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\Whatsapp\ExtraccionPedido;
use App\Services\Whatsapp\HojaEnvioService;

/**
 * Base de las herramientas que trabajan con la hoja de envío de la conversación (spec tenant/050,
 * §8 y §5.5). La hoja es la misma `WhatsappSolicitud` del bot, para que el botón Confirmar de
 * siempre cree el envío (E1-02).
 */
abstract class HerramientaDeHoja implements Herramienta
{
    /** Lo que falta, en palabras para el modelo (F2-03). */
    public const FALTANTES = [
        'sentido' => 'si el cliente envía algo o lo recibe',
        'hora' => 'una hora que sí se pueda programar',
        'descripcion_paquete' => 'qué se envía',
        'destinatario_nombre' => 'el nombre de quien recibe',
        'entrega' => 'la dirección de entrega',
        'destinatario_telefono' => 'el teléfono de quien recibe',
        'quien_entrega' => 'si el cliente le da el paquete al repartidor o lo hace otra persona',
        'contacto_recogida_nombre' => 'el nombre de quien entrega el paquete en la recogida',
        'contacto_recogida_telefono' => 'el teléfono de quien entrega el paquete en la recogida (puede no saberlo)',
        'recogida' => 'la dirección de recogida',
        'indicaciones_recogida' => 'si hay algo que deba saber el repartidor al recoger',
        'registro' => 'el registro del cliente, que lo hace el bot de siempre',
        'quien_paga' => 'quién paga el envío (quien entrega no puede pagarlo si además se cobra un producto)',
        'cobro_producto' => 'si se cobra un producto al entregar',
        'importe_producto' => 'cuánto se cobra por el producto',
    ];

    public function __construct(protected readonly HojaEnvioService $hojas) {}

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Borrador;
    }

    public function segundosLimite(): int
    {
        return 20;
    }

    /**
     * La hoja abierta que puede tocar el agente; un resultado si no hay o es del bot (T-11).
     */
    protected function hojaAbierta(ContextoAgente $contexto): WhatsappSolicitud|ResultadoHerramienta
    {
        $hoja = $contexto->hojaAbierta();

        if ($hoja === null) {
            return ResultadoHerramienta::sinDatos('No hay una hoja de envío abierta en esta conversación.');
        }

        return $this->delBot($hoja) ?? $hoja;
    }

    /** Las hojas de comida, prueba o cotización las sigue atendiendo el bot (T-11). */
    protected function delBot(WhatsappSolicitud $hoja): ?ResultadoHerramienta
    {
        return $hoja->esComida() || $hoja->esComercial()
            ? ResultadoHerramienta::rechazado('HOJA_DEL_BOT', 'Esa hoja es de comida, de prueba o de cotización y la atiende el bot de siempre.')
            : null;
    }

    /**
     * @return list<array{dato: string, falta: string}>
     */
    protected function faltan(WhatsappSolicitud $hoja, ContextoAgente $contexto): array
    {
        return array_map(
            fn (string $dato) => ['dato' => $dato, 'falta' => self::FALTANTES[$dato] ?? $dato],
            $this->hojas->faltantes($hoja, $contexto->cliente),
        );
    }

    /**
     * Lo anotado en la hoja, sin coordenadas ni identificadores.
     *
     * @return array<string, mixed>
     */
    public static function vista(WhatsappSolicitud $hoja): array
    {
        return array_filter([
            'sentido' => match ($hoja->sentido) {
                WhatsappSolicitud::ENVIAR => 'el cliente envía',
                WhatsappSolicitud::RECIBIR => 'el cliente recibe',
                default => null,
            },
            'que_se_envia' => $hoja->descripcion_paquete,
            'recogida' => $hoja->tieneRecogida() ? $hoja->recogida_direccion : null,
            'indicaciones_recogida' => $hoja->recogida_referencias,
            'entrega' => $hoja->tieneEntrega() ? $hoja->entrega_direccion : null,
            'indicaciones_entrega' => $hoja->entrega_referencias,
            'quien_recibe' => $hoja->recibe() ? null : $hoja->destinatario_nombre,
            'telefono_de_quien_recibe' => $hoja->recibe() ? null : $hoja->destinatario_telefono,
            'quien_entrega' => match (true) {
                $hoja->recibe() => $hoja->contacto_recogida_nombre,
                $hoja->quien_entrega === WhatsappSolicitud::ENTREGA_CLIENTE => 'el cliente mismo',
                $hoja->quien_entrega === WhatsappSolicitud::ENTREGA_OTRA => $hoja->contacto_recogida_nombre ?? 'otra persona',
                default => null,
            },
            'telefono_de_quien_entrega' => $hoja->contacto_recogida_telefono === '' ? 'no lo sabe' : $hoja->contacto_recogida_telefono,
            'paga_el_envio' => match ($hoja->quien_paga) {
                ExtraccionPedido::PAGA_REMITENTE => 'el lado de la recogida',
                ExtraccionPedido::PAGA_DESTINATARIO => 'el lado de la entrega',
                default => null,
            },
            'cobro_producto' => $hoja->cobro_producto,
            'importe_producto' => $hoja->importe_producto,
            'programado' => $hoja->programada() ? "{$hoja->fecha_servicio} {$hoja->hora_desde}" : null,
            'resumen_mostrado' => $hoja->estado === WhatsappSolicitud::CONFIRMANDO ? true : null,
        ], fn ($valor) => $valor !== null && $valor !== '');
    }
}

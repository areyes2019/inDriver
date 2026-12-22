<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ObjetivosAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\Whatsapp\HojaEnvioService;

/**
 * Retoma o cierra el envío que el cliente dejó a medias (spec tenant/050, §5.7, E4-03).
 *
 * Solo el que el servidor puso en `<pendiente_anterior>`. Si el cliente quiere seguir, se abre una hoja
 * nueva con lo que tenía la vencida, sin su precio ni su promoción, y con la hora solo si todavía se
 * puede programar: el resumen vuelve a cotizar en ese momento. Si no quiere, el pendiente se cierra.
 */
class RetomarPendiente extends HerramientaDeHoja
{
    /** Lo que no pasa de la hoja vencida a la nueva. */
    private const NO_SE_COPIA = [
        'estado', 'paso', 'id_promocion', 'importe_envio', 'cotizado_en', 'tarifa_nocturna', 'km', 'id_pedido',
        'opciones', 'paso_al_cliente_dicho', 'fecha_servicio', 'hora_desde', 'pide_hora',
    ];

    public function __construct(HojaEnvioService $hojas, private readonly ObjetivosAgente $objetivos)
    {
        parent::__construct($hojas);
    }

    public function nombre(): string
    {
        return 'retomar_pendiente';
    }

    public function descripcion(): string
    {
        return 'Cuando el cliente contesta si quiere seguir con el envío de <pendiente_anterior>: seguir true abre la hoja con lo que tenía '
            .'(el precio se vuelve a calcular); seguir false lo cierra. Úsala solo con su respuesta, nunca sin preguntarle.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id_objetivo' => ['type' => 'integer', 'description' => 'El id_objetivo de <pendiente_anterior>.'],
                'seguir' => ['type' => 'boolean', 'description' => 'true si el cliente quiere seguir con ese envío; false si no.'],
            ],
            'required' => ['id_objetivo', 'seguir'],
            'additionalProperties' => false,
        ];
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $pendiente = $this->objetivos->pausado($contexto);

        if ($pendiente === null || $pendiente->id_objetivo !== (int) $entrada['id_objetivo']) {
            return ResultadoHerramienta::error('SIN_PENDIENTE', 'Ese envío ya no se puede retomar. Si el cliente lo quiere, empieza uno nuevo con anotar_en_hoja.', false);
        }

        if ($entrada['seguir'] !== true) {
            $pendiente->update(['estado' => 'descartado', 'resultado' => 'El cliente no quiso retomarlo.']);
            $contexto->marcarObjetivo($pendiente->id_objetivo);

            return ResultadoHerramienta::ok(['cerrado' => true]);
        }

        if ($contexto->hojaAbierta() !== null) {
            return ResultadoHerramienta::error('HOJA_ABIERTA', 'Ya hay otra hoja abierta: termínala o descártala antes de retomar.', true);
        }

        $hoja = $this->hojaNueva($pendiente->hoja);
        $pendiente->update(['id_solicitud' => $hoja->id_solicitud, 'estado' => 'esperando_informacion', 'resultado' => null]);
        $contexto->marcarObjetivo($pendiente->id_objetivo);

        $puntos = [];
        foreach (['recogida', 'entrega'] as $punto) {
            if ($hoja->{"{$punto}_lat"} !== null && $hoja->{"{$punto}_lng"} !== null) {
                $puntos["id_{$punto}"] = $contexto->registrarPunto((string) $hoja->{"{$punto}_direccion"}, (float) $hoja->{"{$punto}_lat"}, (float) $hoja->{"{$punto}_lng"}, 'pendiente_anterior');
            }
        }

        $faltan = $this->faltan($hoja, $contexto);

        return ResultadoHerramienta::ok([
            'hoja' => self::vista($hoja),
            ...$puntos,
            'faltan' => $faltan,
        ], [
            'El precio de antes ya no vale: el resumen lo vuelve a calcular. No digas un precio antes de mostrar_resumen o cotizar.',
            $faltan === []
                ? 'Ya no falta nada: usa mostrar_resumen para que el cliente confirme con el botón.'
                : 'Pregunta al cliente lo primero que falta, una sola cosa a la vez.',
        ]);
    }

    /** La hoja nueva, abierta, con lo que tenía la vencida. */
    private function hojaNueva(WhatsappSolicitud $vieja): WhatsappSolicitud
    {
        $hoja = $vieja->replicate(self::NO_SE_COPIA);
        $hoja->estado = WhatsappSolicitud::ABIERTA;
        $hoja->paso = null;
        $this->hojas->olvidarPrecio($hoja);

        // La hora de antes solo sirve si todavía se puede programar.
        if ($vieja->programada() && $this->hojas->problemaConLaHora((string) $vieja->fecha_servicio, (string) $vieja->hora_desde) === null) {
            $hoja->fill(['fecha_servicio' => $vieja->fecha_servicio, 'hora_desde' => $vieja->hora_desde, 'pide_hora' => false]);
        }

        $hoja->save();

        return $hoja;
    }
}

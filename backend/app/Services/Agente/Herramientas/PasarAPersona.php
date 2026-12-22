<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\AutomaticoBitacora;
use App\Models\Tenant\PedidoNota;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\ModoAutomaticoService;
use App\Services\PedidoEstadoService;
use App\Services\PedidoNotaService;
use App\Services\Whatsapp\FrasesBot;

/**
 * Deja la conversación para una persona, como el bot (`pedirPersona` y `pedirLlamada`), con el motivo
 * (spec tenant/050, §8): notificar al despachador, pedir cancelar un envío (T-07) o un cambio de
 * destino ya calculado (E1-04). Con un envío, el motivo queda como nota para el despachador.
 */
class PasarAPersona implements Herramienta
{
    public const MOTIVOS = [
        'pide_persona' => 'Pide hablar con una persona',
        'pide_llamada' => 'Pide que le llamen',
        'pide_cancelar' => 'Pide cancelar el envío',
        'cambio_destino' => 'Pide cambiar el destino',
        'incidencia' => 'Reporta un problema',
        'no_puedo_resolver' => 'El asistente no pudo resolverlo',
    ];

    public function __construct(
        private readonly PedidoNotaService $notas,
        private readonly ModoAutomaticoService $modoAutomatico,
        private readonly FrasesBot $frases,
    ) {}

    public function nombre(): string
    {
        return 'pasar_a_persona';
    }

    public function descripcion(): string
    {
        return 'Avisa al despachador para que una persona atienda: cuando el cliente lo pide, quiere que le llamen, '
            .'pide cancelar o cambiar el destino de un envío, reporta un problema o tú no puedes resolverlo.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'motivo' => ['type' => 'string', 'enum' => array_keys(self::MOTIVOS), 'description' => 'Por qué hace falta una persona.'],
                'detalle' => ['type' => 'string', 'maxLength' => 300, 'description' => 'Lo que el despachador necesita saber; para un cambio de destino, la nueva dirección y el incremento calculado.'],
                'folio' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Folio del envío del que se trata, o vacío para el activo más reciente si lo hay.'],
            ],
            'required' => ['motivo', 'detalle', 'folio'],
            'additionalProperties' => false,
        ];
    }

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Atencion;
    }

    public function segundosLimite(): int
    {
        return 15;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $conversacion = $contexto->conversacion;

        if ($conversacion === null) {
            return ResultadoHerramienta::error('SIN_CONVERSACION', 'No hay una conversación de WhatsApp con esta persona.', false);
        }

        $motivo = (string) $entrada['motivo'];
        $detalle = trim((string) $entrada['detalle']);
        $pedido = AnotarEnEnvio::envioDe($contexto, (string) $entrada['folio']);
        $abierto = $pedido !== null && ! in_array($pedido->estado, PedidoEstadoService::ESTADOS_FINALES, true);
        $automatico = $this->modoAutomatico->activo();

        if ($motivo === 'pide_llamada') {
            // 031 RN-111: queda marcado en la bandeja y, con un envío, como nota.
            $conversacion->update(['pide_llamada_en' => now()]);

            if ($abierto) {
                $this->notas->agregar($pedido, $this->frases->decir('nota_llamada'), PedidoNota::CLIENTE);
            }
        } else {
            $conversacion->pide_persona_en ??= now();

            // spec tenant/034, RN-12: en automático nadie va a contestar; el bot no se pausa.
            if (! $automatico) {
                $conversacion->pausarBot();
            }

            $conversacion->save();

            if ($pedido !== null) {
                $this->notas->agregar($pedido, mb_substr(self::MOTIVOS[$motivo].($detalle !== '' ? ": {$detalle}" : '.'), 0, PedidoNota::MAX_TEXTO), PedidoNota::CLIENTE);
            }

            if ($automatico) {
                $quien = $contexto->cliente?->nombre ?? $conversacion->nombre_perfil ?? 'Un cliente';
                $this->modoAutomatico->anotar(
                    AutomaticoBitacora::PERSONA,
                    "{$quien} pidió hablar con alguien por WhatsApp ({$motivo}). Su teléfono es ".($conversacion->telefono ?? $conversacion->usuario_whatsapp).'.',
                    $pedido,
                );
            }
        }

        $telefono = $contexto->telefonoFlotilla !== null && $contexto->telefonoFlotilla !== '' ? $contexto->telefonoFlotilla : null;

        return ResultadoHerramienta::ok([
            'avisado' => true,
            'folio' => $pedido?->numero_pedido,
            'modo_automatico' => $automatico,
            'telefono_de_la_flotilla' => $telefono,
        ], array_values(array_filter([
            $motivo === 'pide_llamada'
                ? 'Dile que le van a llamar.'
                : ($automatico
                    ? 'Ahora nadie atiende en persona: dale el teléfono de la flotilla si lo hay.'
                    : 'Dile que una persona le contesta pronto por aquí'.($telefono !== null ? ' y que si es urgente puede llamar al teléfono de la flotilla.' : '.')),
            $motivo === 'pide_cancelar' ? 'Tú no cancelas: lo cancela el despachador (T-07). No digas que ya está cancelado.' : null,
            $motivo === 'cambio_destino' ? 'El despachador le manda la solicitud con el nuevo precio para que la autorice (E1-04). No digas que ya cambió.' : null,
        ])));
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoHerramienta;
use Illuminate\Support\Str;

/**
 * Botones de respuesta en el mensaje del agente (spec tenant/050, §5.9, E6-06).
 *
 * De 2 a 3, de hasta 20 caracteres, solo para una decisión clara. Tocar uno equivale a escribir su
 * título: el enrutador se lo pasa al agente como texto. Nunca imitan los botones del resumen
 * (Confirmar, Corregir, Cancelar), que son del sistema: un envío no se crea por un botón del agente.
 */
class OfrecerBotones implements Herramienta
{
    /** El id de cada botón empieza así, para que el enrutador lo reconozca. */
    public const PREFIJO = 'agente_';

    public const MAX_BOTONES = 3;

    public const MAX_CARACTERES = 20;

    /** Títulos que solo pone el sistema. */
    private const RESERVADOS = ['confirmar', 'corregir', 'cancelar', 'cambiar', 'confirmar envio', 'cancelar envio'];

    public function nombre(): string
    {
        return 'ofrecer_botones';
    }

    public function descripcion(): string
    {
        return 'Pone de 2 a 3 botones cortos en tu respuesta cuando ofreces una decisión clara (sí o no, esta dirección u otra). '
            .'El cliente puede tocar uno o escribir. No sirve para confirmar envíos: eso lo hace el resumen.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'opciones' => [
                    'type' => 'array',
                    'description' => 'Los títulos de los botones, de hasta 20 caracteres cada uno.',
                    'items' => ['type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_CARACTERES],
                    'minItems' => 2,
                    'maxItems' => self::MAX_BOTONES,
                ],
            ],
            'required' => ['opciones'],
            'additionalProperties' => false,
        ];
    }

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Presentacion;
    }

    public function segundosLimite(): int
    {
        return 2;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $opciones = array_values(array_unique(array_filter(array_map(fn ($o) => trim((string) $o), (array) $entrada['opciones']), fn (string $o) => $o !== '')));

        if (count($opciones) < 2 || count($opciones) > self::MAX_BOTONES) {
            return ResultadoHerramienta::error('BOTONES_INVALIDOS', 'Pon de 2 a 3 opciones distintas.', true);
        }

        foreach ($opciones as $opcion) {
            if (mb_strlen($opcion) > self::MAX_CARACTERES) {
                return ResultadoHerramienta::error('BOTON_LARGO', "\"{$opcion}\" pasa de 20 caracteres: acórtalo.", true);
            }

            if (in_array(mb_strtolower(Str::ascii($opcion)), self::RESERVADOS, true)) {
                return ResultadoHerramienta::error('BOTON_RESERVADO', "\"{$opcion}\" es un botón del sistema: el envío se confirma en el resumen.", false);
            }
        }

        $botones = [];
        foreach ($opciones as $i => $opcion) {
            $botones[self::PREFIJO.($i + 1)] = $opcion;
        }

        $contexto->ofrecerBotones($botones);

        return ResultadoHerramienta::ok(['botones' => array_values($botones)], ['Escribe la pregunta en tu respuesta: los botones salen debajo.']);
    }
}

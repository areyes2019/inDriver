<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas\Eventos;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\HerramientaDeEventos;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ResultadoHerramienta;

/**
 * Lo que el agente deja para el despachador (spec tenant/050, §5.8, E5-01): qué pasa, qué revisó y
 * las opciones. No cambia el envío ni le escribe a nadie; el servidor lo guarda en el aviso y lo
 * muestra en el Panel.
 */
class DejarAviso implements Herramienta, HerramientaDeEventos
{
    public function nombre(): string
    {
        return 'dejar_aviso';
    }

    public function descripcion(): string
    {
        return 'Deja el aviso para el despachador: qué pasa, qué revisaste y de 1 a 4 opciones que él puede tomar. Úsala una vez, al final.';
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'que_pasa' => ['type' => 'string', 'description' => 'Qué pasa, en una o dos frases, con folio y minutos tal como vienen de las herramientas.', 'minLength' => 5, 'maxLength' => 300],
                'que_revise' => ['type' => 'string', 'description' => 'Qué revisaste y qué encontraste.', 'maxLength' => 300],
                'opciones' => [
                    'type' => 'array',
                    'description' => 'Acciones que el despachador puede tomar, cada una en una frase corta.',
                    'items' => ['type' => 'string', 'minLength' => 3, 'maxLength' => 120],
                    'minItems' => 1,
                    'maxItems' => 4,
                ],
            ],
            'required' => ['que_pasa', 'que_revise', 'opciones'],
            'additionalProperties' => false,
        ];
    }

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Atencion;
    }

    public function segundosLimite(): int
    {
        return 5;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        if ($contexto->aviso === null) {
            return ResultadoHerramienta::error('SIN_AVISO', 'No hay un aviso en esta tarea.', false);
        }

        $contexto->redactarAviso([
            'que_pasa' => trim((string) $entrada['que_pasa']),
            'que_revise' => trim((string) $entrada['que_revise']),
            'opciones' => array_values(array_map(fn ($o) => trim((string) $o), (array) $entrada['opciones'])),
        ]);

        return ResultadoHerramienta::ok(['guardado' => true], ['Ya quedó el aviso. Termina con una frase corta.']);
    }
}

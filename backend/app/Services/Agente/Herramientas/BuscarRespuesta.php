<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\PedidoEstadoService;
use App\Services\Whatsapp\FrasesBot;
use App\Services\Whatsapp\PreguntasFrecuentes;

/**
 * La respuesta aprobada de una pregunta frecuente (spec tenant/050, §8; spec tenant/042). Lo que no
 * está aquí el agente no lo inventa (C-06).
 */
class BuscarRespuesta extends HerramientaDeConsulta
{
    public function __construct(
        private readonly PreguntasFrecuentes $preguntas,
        private readonly FrasesBot $frases,
    ) {}

    public function nombre(): string
    {
        return 'buscar_respuesta';
    }

    public function descripcion(): string
    {
        return "La respuesta aprobada por la flotilla a una pregunta frecuente. Preguntas disponibles:\n".$this->preguntas->paraIa();
    }

    public function esquema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => ['type' => 'string', 'enum' => array_keys($this->preguntas->todas()), 'description' => 'El id de la pregunta.'],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $respuesta = $this->preguntas->responder(
            (string) $entrada['id'],
            $contexto->telefonoFlotilla,
            (string) (tenant()?->nombre_comercial ?? ''),
            PedidoEstadoService::PORCENTAJE_TARIFA_REGRESO,
            $this->frases->decir('contacto_sin_telefono'),
        );

        return ResultadoHerramienta::ok(
            ['texto_para_cliente' => $respuesta],
            ['Usa esta respuesta; si la pregunta no está en la lista, no inventes una política: pasa a una persona (C-06).'],
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\AgenteObjetivo;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Herramienta;
use App\Services\Agente\NivelHerramienta;
use App\Services\Agente\ObjetivosAgente;
use App\Services\Agente\ResultadoHerramienta;

/**
 * Registra o pone al día un objetivo del cliente (spec tenant/050, §5.6, E3-01).
 *
 * El servidor decide de quién es: la conversación y el cliente salen del contexto, y solo se puede
 * tocar un objetivo de la misma conversación. El de pedir un envío se liga a la hoja abierta y lo
 * que le falta sale de la hoja; se resuelve solo cuando el cliente toca Confirmar (E1-02). Un folio
 * tiene que ser de un envío de quien escribe.
 */
class ActualizarObjetivo implements Herramienta
{
    /** Los estados que puede poner el modelo; `vencido` lo pone el servidor (E3-02). */
    public const ESTADOS = [...AgenteObjetivo::ABIERTOS, 'resuelto', 'escalado', 'no_resoluble', 'descartado'];

    public const MAX_ELEMENTOS = 8;

    public function __construct(private readonly ObjetivosAgente $objetivos) {}

    public function nombre(): string
    {
        return 'actualizar_objetivo';
    }

    public function descripcion(): string
    {
        return 'Registra un objetivo nuevo del cliente (id_objetivo 0) o actualiza uno de <objetivos>: qué quiere lograr, '
            .'qué está confirmado, qué falta, qué queda pendiente, qué autorizaciones hacen falta y su estado. '
            .'Cada necesidad distinta es un objetivo aparte. Al cerrarlo, pon el resultado.';
    }

    public function esquema(): array
    {
        $lista = fn (string $descripcion) => [
            'type' => 'array',
            'maxItems' => self::MAX_ELEMENTOS,
            'items' => ['type' => 'string', 'maxLength' => 200],
            'description' => $descripcion,
        ];

        return [
            'type' => 'object',
            'properties' => [
                'id_objetivo' => ['type' => 'integer', 'minimum' => 0, 'description' => '0 para uno nuevo; si no, el id_objetivo de <objetivos>.'],
                'tipo' => ['type' => 'string', 'enum' => AgenteObjetivo::TIPOS, 'description' => 'Qué clase de necesidad es.'],
                'descripcion' => ['type' => 'string', 'maxLength' => 255, 'description' => 'Qué quiere lograr el cliente, en una frase.'],
                'prioridad' => ['type' => 'string', 'enum' => AgenteObjetivo::PRIORIDADES, 'description' => 'alta si es urgente o de un envío en curso.'],
                'estado' => ['type' => 'string', 'enum' => self::ESTADOS, 'description' => 'Cómo va el objetivo.'],
                'folio' => ['type' => 'string', 'maxLength' => 20, 'description' => 'Folio del envío del que se trata, o vacío.'],
                'datos_confirmados' => $lista('Lo que ya está confirmado (no para pedir_envio: eso vive en la hoja).'),
                'faltantes' => $lista('Lo que falta saber (no para pedir_envio: lo dice la hoja).'),
                'acciones_pendientes' => $lista('Lo que queda por hacer.'),
                'autorizaciones' => $lista('Lo que tiene que autorizar el cliente o el despachador.'),
                'restricciones' => $lista('Reglas de las herramientas que aplican a este objetivo.'),
                'resultado' => ['type' => 'string', 'maxLength' => 500, 'description' => 'Al cerrarlo: qué se logró o por qué no.'],
            ],
            'required' => [
                'id_objetivo', 'tipo', 'descripcion', 'prioridad', 'estado', 'folio', 'datos_confirmados',
                'faltantes', 'acciones_pendientes', 'autorizaciones', 'restricciones', 'resultado',
            ],
            'additionalProperties' => false,
        ];
    }

    public function nivel(): NivelHerramienta
    {
        return NivelHerramienta::Borrador;
    }

    public function segundosLimite(): int
    {
        return 10;
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $conversacion = $contexto->conversacion;

        if ($conversacion === null) {
            return ResultadoHerramienta::error('SIN_CONVERSACION', 'No hay una conversación de WhatsApp con esta persona.', false);
        }

        $id = (int) $entrada['id_objetivo'];
        $tipo = (string) $entrada['tipo'];
        $estado = (string) $entrada['estado'];
        $folio = strtoupper(trim((string) $entrada['folio']));

        // Ajuste 2 de la parte 3c: el de pedir un envío de la hoja abierta ya lo creó el servidor; se
        // actualiza ese en lugar de duplicarlo.
        if ($id === 0 && $tipo === 'pedir_envio') {
            $id = $this->objetivos->pedirEnvioDe($contexto, $contexto->hojaAbierta())?->id_objetivo ?? 0;
        }

        if ($id === 0) {
            if ($this->objetivos->abiertos($contexto)->count() >= AgenteObjetivo::MAX_ABIERTOS) {
                return ResultadoHerramienta::error('DEMASIADOS_OBJETIVOS', 'El cliente ya tiene '.AgenteObjetivo::MAX_ABIERTOS.' objetivos abiertos: cierra los que ya no apliquen.', true);
            }

            $objetivo = new AgenteObjetivo([
                'id_conversacion' => $conversacion->id_conversacion,
                'id_cliente' => $contexto->cliente?->id_cliente,
            ]);
        } else {
            $objetivo = AgenteObjetivo::where('id_conversacion', $conversacion->id_conversacion)->find($id);

            if ($objetivo === null) {
                return ResultadoHerramienta::rechazado('OBJETIVO_DESCONOCIDO', 'Ese objetivo no existe en esta conversación.');
            }

            if (! $objetivo->abierto() || ! $this->objetivos->ponerAlDia($objetivo)) {
                return ResultadoHerramienta::error('OBJETIVO_CERRADO', 'Ese objetivo ya está cerrado ('.$objetivo->estado.'). Si el cliente lo retoma, registra uno nuevo.', true);
            }
        }

        if ($folio !== '' && AnotarEnEnvio::envioDe($contexto, $folio) === null) {
            return ResultadoHerramienta::error('FOLIO_AJENO', "No hay un envío {$folio} de este cliente.", true);
        }

        $cambios = [
            'tipo' => $tipo,
            'descripcion' => trim((string) $entrada['descripcion']),
            'prioridad' => (string) $entrada['prioridad'],
            'estado' => $estado,
            'folio' => $folio !== '' ? $folio : $objetivo->folio,
            'datos_confirmados' => $this->lista($entrada['datos_confirmados']),
            'faltantes' => $this->lista($entrada['faltantes']),
            'acciones_pendientes' => $this->lista($entrada['acciones_pendientes']),
            'autorizaciones' => $this->lista($entrada['autorizaciones']),
            'restricciones' => $this->lista($entrada['restricciones']),
            'resultado' => trim((string) $entrada['resultado']) !== '' ? trim((string) $entrada['resultado']) : $objetivo->resultado,
        ];

        if ($tipo === 'pedir_envio') {
            // E1-02: el envío se crea solo con el botón Confirmar; ahí el servidor lo da por resuelto.
            if ($estado === 'resuelto') {
                return ResultadoHerramienta::error('SE_RESUELVE_AL_CONFIRMAR', 'Pedir un envío se resuelve solo cuando el cliente toca Confirmar en el resumen.', true);
            }

            $hoja = $contexto->hojaAbierta();
            $cambios['id_solicitud'] = $hoja !== null && ! $hoja->esComida() && ! $hoja->esComercial()
                ? $hoja->id_solicitud
                : $objetivo->id_solicitud;
            // E3-01: no copia los datos de la hoja.
            $cambios['datos_confirmados'] = [];
            $cambios['faltantes'] = [];
        }

        $objetivo->fill($cambios);
        // Aunque no cambie nada, cuenta como novedad para las 24 horas de E3-02.
        $objetivo->updated_at = now();
        $objetivo->save();
        $contexto->marcarObjetivo($objetivo->id_objetivo);

        return ResultadoHerramienta::ok($this->objetivos->vista($objetivo, $contexto), array_values(array_filter([
            $objetivo->abierto() ? null : 'El objetivo quedó cerrado: ya no aparece en <objetivos>.',
            $tipo === 'pedir_envio' && $objetivo->id_solicitud === null ? 'Todavía no hay hoja: anota los datos con anotar_en_hoja y vuelve a actualizar este objetivo para ligarlo.' : null,
        ])));
    }

    /**
     * @return list<string>
     */
    private function lista(mixed $valores): array
    {
        return array_values(array_filter(array_map(fn ($v) => trim((string) $v), (array) $valores), fn (string $v) => $v !== ''));
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Resources\Tenant;

use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lo que hizo el agente de logística con un mensaje, como se ve en "Ver detalle" de la bandeja (spec
 * tenant/047 v1.4 y spec 050, parte 3b). Sin la entrada de las herramientas: direcciones y teléfonos
 * ya están en el chat.
 *
 * @mixin AgenteEjecucion
 */
class AgenteEjecucionResource extends JsonResource
{
    /** Cada herramienta, en palabras del despachador. */
    public const HERRAMIENTAS = [
        'ver_cliente' => 'Revisó los datos del cliente',
        'ver_envios' => 'Revisó sus envíos',
        'ver_envio' => 'Revisó un envío',
        'ubicar_direccion' => 'Buscó una dirección',
        'cotizar' => 'Cotizó el viaje',
        'ver_tarifas' => 'Revisó las tarifas',
        'ver_restricciones' => 'Revisó el horario y las restricciones',
        'hay_repartidores' => 'Revisó si hay repartidores',
        'buscar_respuesta' => 'Buscó en las preguntas frecuentes',
        'calcular_cambio_destino' => 'Calculó un cambio de destino',
        'anotar_en_hoja' => 'Anotó datos del envío',
        'descartar_hoja' => 'Descartó el envío a medias',
        'mostrar_resumen' => 'Mandó el resumen con los botones',
        'anotar_en_envio' => 'Dejó una nota en el envío',
        'pasar_a_persona' => 'Pasó la conversación a una persona',
        'pasar_al_bot_comida' => 'Pasó el envío de comida al bot',
        'actualizar_objetivo' => 'Anotó lo que quiere lograr el cliente',
    ];

    /** Por qué contestó el bot de siempre (T-08). */
    public const MOTIVOS = [
        'falla_api' => 'Falló la conexión con la IA',
        'pausa_api' => 'La IA estaba en pausa por fallas recientes',
        'tope_del_dia' => 'Se llegó al tope de gasto del día',
        'tope_vueltas' => 'El agente llegó a uno de sus límites',
        'tope_tiempo' => 'El agente tardó demasiado',
        'tope_tokens' => 'El agente llegó a uno de sus límites',
        'tope_costo' => 'El agente llegó a uno de sus límites',
        'tope_herramientas' => 'El agente llegó a uno de sus límites',
        'sin_progreso' => 'El agente no avanzaba',
        'comida' => 'Envío de comida: lo atiende el bot',
        'filtro_salida' => 'La respuesta no pasó los filtros',
        'cifra_inventada' => 'La respuesta traía un precio sin respaldo',
        'negativa' => 'La IA no quiso contestar',
        'cortada' => 'La respuesta salió incompleta',
        'sin_texto' => 'La respuesta salió vacía',
        'excepcion' => 'Error inesperado',
    ];

    /**
     * @param  array<int, AgenteObjetivo>  $objetivos  id_objetivo => objetivo, de toda la conversación
     */
    public function __construct(AgenteEjecucion $ejecucion, private readonly array $objetivos = [])
    {
        parent::__construct($ejecucion);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $pasos = (array) $this->pasos;

        return [
            'resultado' => $this->resultado,
            'motivo' => $this->resultado === AgenteEjecucion::RESPALDO
                ? (self::MOTIVOS[$this->detalle] ?? 'No pudo contestar')
                : null,
            'herramientas' => array_map(fn (array $paso) => [
                'nombre' => self::HERRAMIENTAS[$paso['herramienta'] ?? ''] ?? (string) ($paso['herramienta'] ?? ''),
                'ok' => in_array($paso['estado'] ?? null, ['ok', 'sin_datos'], true),
            ], array_values((array) ($pasos['herramientas'] ?? []))),
            'objetivos' => array_values(array_filter(array_map(
                fn ($id) => isset($this->objetivos[$id]) ? [
                    'descripcion' => $this->objetivos[$id]->descripcion,
                    'estado' => $this->objetivos[$id]->estado,
                ] : null,
                (array) ($pasos['objetivos'] ?? []),
            ))),
            'segundos' => round($this->ms / 1000, 1),
            'costo_usd' => round((float) $this->costo_usd, 4),
        ];
    }
}

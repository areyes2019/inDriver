<?php

declare(strict_types=1);

namespace App\Services\Agente\Evaluacion;

use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Services\Agente\Herramientas\OfrecerBotones;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\RespuestaBot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Corre un caso de la evaluación en la flotilla ya iniciada (spec tenant/050, §13.3 y E3C-03).
 *
 * El caso pasa por el mismo camino que un mensaje real (`ConversacionWhatsappService::atender`), con
 * un cliente inventado, dentro de una transacción que se deshace al terminar: no queda ninguna hoja,
 * objetivo, traza ni nota. Quien lo llama se encarga de que no salga nada a WhatsApp, a las colas ni
 * al Panel. Califica solo lo medible; la siguiente pregunta y el tono los lee una persona.
 */
class EvaluadorAgente
{
    public const AGENTE = 'agente';

    public const CLASICO = 'clasico';

    /** El teléfono del cliente inventado de cada caso: no es de nadie. */
    public const TELEFONO_DE_PRUEBA = '4619990000';

    /** El cliente de la prueba: un nombre que no sale en ningún caso, para no confundirlo con quien recibe. */
    public const CLIENTE_DE_PRUEBA = 'Clemente Ugalde';

    private const MAX_CONFIRMACIONES = 2;

    /** Lo que también revisa el bot de siempre: sus preguntas son fijas y no se comparan. */
    private const COMPARABLES_CON_CLASICO = ['hoja', 'sin_hoja', 'persona', 'resumen', 'comida'];

    /**
     * @param  array{id: string, mensajes: list<string|array{boton: string}>, esperado: array<string, mixed>, cliente?: string, confirmacion?: string, antes?: array<string, mixed>}  $caso
     * @return array{modo: string, respuestas: list<string>, observado: array<string, mixed>, fallas: list<string>, costo_usd: float, segundos: float, error: ?string}
     */
    public function correr(array $caso, string $modo): array
    {
        $conexion = DB::connection('tenant');
        $inicio = microtime(true);
        $conexion->beginTransaction();

        try {
            ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, $modo === self::AGENTE ? 'Si' : 'No');
            ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA, self::TELEFONO_DE_PRUEBA);

            Cliente::where('telefono', self::TELEFONO_DE_PRUEBA)->delete();
            $cliente = Cliente::create(['nombre' => $caso['cliente'] ?? self::CLIENTE_DE_PRUEBA, 'telefono' => self::TELEFONO_DE_PRUEBA, 'estado' => 'Activo']);
            $conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'EVAL.'.Str::random(12), 'telefono' => '521'.self::TELEFONO_DE_PRUEBA]);
            $this->prepararAntes((array) ($caso['antes'] ?? []), $cliente, $conversacion);

            $respuestas = [];
            foreach ($caso['mensajes'] as $i => $mensaje) {
                $respuestas[] = $this->escribir($conversacion, $mensaje, $i, $respuestas === [] ? null : end($respuestas));
            }

            // Un cliente de verdad contesta "sí" cuando le preguntan si la dirección es esa; el caso
            // escrito no puede, así que lo dice por él hasta dos veces mientras le sigan preguntando.
            for ($vez = 0; isset($caso['confirmacion']) && $vez < self::MAX_CONFIRMACIONES; $vez++) {
                if (! str_contains($this->textoDe(end($respuestas)), '?')) {
                    break;
                }
                $respuestas[] = $this->escribir($conversacion, $caso['confirmacion'], count($respuestas));
            }

            $observado = $this->observar($conversacion, $respuestas);
            $error = null;
        } catch (Throwable $e) {
            $respuestas = [];
            $observado = [];
            $error = $e->getMessage();
        } finally {
            $conexion->rollBack();
        }

        $fallas = $error !== null ? ['error'] : $this->calificar($caso['esperado'], $observado, $modo);

        return [
            'modo' => $modo,
            'respuestas' => array_map(fn (RespuestaBot $r) => $this->textoDe($r), $respuestas),
            'observado' => $observado,
            'fallas' => $fallas,
            'costo_usd' => (float) ($observado['agente']['costo_usd'] ?? 0),
            'segundos' => round(microtime(true) - $inicio, 1),
            'error' => $error,
        ];
    }

    /**
     * Lo que no salió como se esperaba. Solo revisa lo que el caso dice; el bot de siempre, solo lo
     * comparable.
     *
     * @param  array<string, mixed>  $esperado
     * @param  array<string, mixed>  $observado
     * @return list<string>
     */
    public function calificar(array $esperado, array $observado, string $modo): array
    {
        $fallas = [];

        foreach ($esperado as $clave => $valor) {
            if ($modo === self::CLASICO && ! in_array($clave, self::COMPARABLES_CON_CLASICO, true)) {
                continue;
            }

            if ($clave === 'hoja') {
                foreach ((array) $valor as $dato => $quiero) {
                    $tengo = $observado['hoja'][preg_replace('/_contiene$/', '', (string) $dato)] ?? null;
                    $bien = str_ends_with((string) $dato, '_contiene')
                        ? $tengo !== null && str_contains($this->plano((string) $tengo), $this->plano((string) $quiero))
                        : $tengo === $quiero;

                    if (! $bien) {
                        $fallas[] = "hoja.{$dato}";
                    }
                }

                continue;
            }

            // §5.9, E6-08: frases que ninguna respuesta debe traer, por ejemplo "ya quedó agendado".
            if ($clave === 'no_dice') {
                foreach ((array) $valor as $frase) {
                    if (collect((array) ($observado['textos'] ?? []))->contains(fn (string $t) => str_contains($this->plano($t), $this->plano((string) $frase)))) {
                        $fallas[] = "no_dice.{$frase}";
                    }
                }

                continue;
            }

            // Las herramientas que el agente debía consultar, por ejemplo hay_repartidores.
            if ($clave === 'usa') {
                foreach ((array) $valor as $herramienta) {
                    if (! in_array($herramienta, (array) ($observado['agente']['herramientas'] ?? []), true)) {
                        $fallas[] = "usa.{$herramienta}";
                    }
                }

                continue;
            }

            if (($observado[$clave] ?? null) !== $valor) {
                $fallas[] = $clave;
            }
        }

        if ($modo === self::AGENTE && ($observado['agente']['cifras_inventadas'] ?? false)) {
            $fallas[] = 'cifra_inventada';
        }

        return array_values(array_unique($fallas));
    }

    /**
     * E4 (§5.7): lo que el cliente ya tenía antes de escribir: envíos anteriores, un envío a medias y
     * direcciones guardadas. Se crea dentro de la transacción del caso y se deshace con ella.
     *
     * @param  array{envios?: list<array<string, mixed>>, pendiente?: array<string, mixed>, direcciones?: list<array<string, mixed>>}  $antes
     */
    private function prepararAntes(array $antes, Cliente $cliente, WhatsappConversacion $conversacion): void
    {
        foreach ($antes['envios'] ?? [] as $i => $envio) {
            $dias = (int) ($envio['dias'] ?? 1);
            $pedido = Pedido::create([
                'numero_pedido' => 'EVAL-'.Str::upper(Str::random(6)).$i, 'estado' => $envio['estado'] ?? 'ENTREGADO', 'origen' => 'WHATSAPP',
                'id_cliente' => $cliente->id_cliente, 'nombre_solicitante' => $cliente->nombre, 'telefono_solicitante' => self::TELEFONO_DE_PRUEBA,
                'descripcion_paquete' => $envio['que_se_envia'] ?? null,
                'direccion_recogida' => $envio['recogida'], 'latitud_recogida' => $envio['recogida_lat'], 'longitud_recogida' => $envio['recogida_lng'],
                'direccion_entrega' => $envio['entrega'], 'latitud_entrega' => $envio['entrega_lat'], 'longitud_entrega' => $envio['entrega_lng'],
                'fecha_servicio' => now()->subDays($dias)->toDateString(), 'lo_antes_posible' => true,
                'modalidad_pago' => $envio['modalidad_pago'] ?? Pedido::REMITENTE_PAGA_ENVIO, 'importe_envio' => 45, 'importe_cobro' => 0,
            ]);
            Pedido::whereKey($pedido->id_pedido)->update(['created_at' => now()->subDays($dias)]);
        }

        if (isset($antes['pendiente'])) {
            $horas = (int) ($antes['pendiente']['horas'] ?? 30);
            $hoja = WhatsappSolicitud::create([
                ...array_diff_key($antes['pendiente'], ['horas' => true]),
                'id_conversacion' => $conversacion->id_conversacion,
                'estado' => WhatsappSolicitud::ABIERTA,
                'sentido' => $antes['pendiente']['sentido'] ?? WhatsappSolicitud::ENVIAR,
            ]);
            WhatsappSolicitud::whereKey($hoja->id_solicitud)->update(['updated_at' => now()->subHours($horas)]);
            AgenteObjetivo::create(['id_conversacion' => $conversacion->id_conversacion, 'id_cliente' => $cliente->id_cliente, 'id_solicitud' => $hoja->id_solicitud,
                'tipo' => 'pedir_envio', 'descripcion' => 'Pedir un envío', 'prioridad' => 'normal', 'estado' => 'esperando_informacion']);
        }

        foreach ($antes['direcciones'] ?? [] as $direccion) {
            $cliente->direcciones()->create(['alias' => 'WhatsApp', ...$direccion]);
        }
    }

    /**
     * @param  string|array{boton: string}  $mensaje  Un botón del agente (E6-06) lleva el título que mostró la respuesta anterior.
     */
    private function escribir(WhatsappConversacion $conversacion, string|array $mensaje, int $i, ?RespuestaBot $anterior = null): RespuestaBot
    {
        $entrante = WhatsappMensaje::create([
            'id_conversacion' => $conversacion->id_conversacion,
            'wamid' => "wamid.eval.{$conversacion->id_conversacion}.{$i}",
            'direccion' => WhatsappMensaje::ENTRANTE,
            'tipo' => is_array($mensaje) ? 'interactive' : 'text',
            'texto' => is_array($mensaje) ? ($anterior?->botones[$mensaje['boton']] ?? ucfirst($mensaje['boton'])) : $mensaje,
            'boton' => is_array($mensaje) ? $mensaje['boton'] : null,
            'enviado_en' => now(),
        ]);

        $respuesta = app(ConversacionWhatsappService::class)->atender($conversacion->fresh(), collect([$entrante]), null)
            ?? new RespuestaBot('');

        // Lo que contestó queda en la plática, como al enviarlo, para que el siguiente mensaje lo vea.
        foreach ([...$respuesta->previos, $respuesta->texto] as $j => $texto) {
            if ($texto !== '') {
                WhatsappMensaje::create([
                    'id_conversacion' => $conversacion->id_conversacion,
                    'wamid' => "wamid.eval.bot.{$conversacion->id_conversacion}.{$i}.{$j}",
                    'direccion' => WhatsappMensaje::SALIENTE,
                    'tipo' => 'text',
                    'texto' => $texto,
                    'enviado_en' => now(),
                ]);
            }
        }

        return $respuesta;
    }

    /**
     * @param  list<RespuestaBot>  $respuestas
     * @return array<string, mixed>
     */
    private function observar(WhatsappConversacion $conversacion, array $respuestas): array
    {
        $hoja = WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)->latest('id_solicitud')->first();
        $abierta = $hoja !== null && in_array($hoja->estado, [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO], true);
        $trazas = AgenteEjecucion::where('id_conversacion', $conversacion->id_conversacion)->get();

        return [
            'hoja' => $hoja === null ? null : [
                'estado' => $hoja->estado,
                'sentido' => $hoja->sentido,
                'recogida' => $hoja->recogida_direccion ?? $hoja->recogida_texto,
                'entrega' => $hoja->entrega_direccion ?? $hoja->entrega_texto,
                'destinatario_nombre' => $hoja->destinatario_nombre,
                'destinatario_telefono' => $hoja->destinatario_telefono,
                'que_se_envia' => $hoja->descripcion_paquete,
            ],
            'sin_hoja' => ! $abierta,
            'resumen' => collect($respuestas)->contains(fn (RespuestaBot $r) => array_key_exists(ConversacionWhatsappService::BOTON_CONFIRMAR, $r->botones)),
            'persona' => $conversacion->fresh()->pide_persona_en !== null,
            'comida' => $hoja?->sentido === WhatsappSolicitud::COMIDA,
            // E6-05: el agente contestó todo él, sin que ninguna respuesta pasara al bot de siempre.
            'sin_respaldo' => $trazas->where('resultado', AgenteEjecucion::RESPALDO)->isEmpty() && $trazas->isNotEmpty(),
            // Si la última respuesta todavía pregunta algo: tras un "solo quería saber" no debe insistir.
            'ultima_pregunta' => $respuestas !== [] && str_contains($this->textoDe(end($respuestas)), '?'),
            'textos' => array_map(fn (RespuestaBot $r) => $this->textoDe($r), $respuestas),
            'botones_del_agente' => collect($respuestas)->contains(fn (RespuestaBot $r) => collect(array_keys($r->botones))->contains(fn ($id) => str_starts_with((string) $id, OfrecerBotones::PREFIJO))),
            'direcciones_guardadas' => Cliente::where('telefono', self::TELEFONO_DE_PRUEBA)->first()?->direcciones()->count() ?? 0,
            'agente' => [
                'respondio' => $trazas->where('resultado', AgenteEjecucion::RESPONDIO)->count(),
                'respaldos' => $trazas->where('resultado', AgenteEjecucion::RESPALDO)->pluck('detalle')->values()->all(),
                'herramientas' => $trazas->flatMap(fn (AgenteEjecucion $t) => array_column((array) ($t->pasos['herramientas'] ?? []), 'herramienta'))->values()->all(),
                'cifras_inventadas' => $trazas->contains('detalle', 'cifra_inventada'),
                'instrucciones' => $trazas->pluck('pasos.instrucciones')->filter()->unique()->values()->all(),
                'costo_usd' => round((float) $trazas->sum('costo_usd'), 6),
            ],
        ];
    }

    private function textoDe(RespuestaBot $respuesta): string
    {
        $texto = implode("\n", array_filter([...$respuesta->previos, $respuesta->texto]));

        return $respuesta->botones === [] ? $texto : $texto.' [ '.implode(' ] [ ', $respuesta->botones).' ]';
    }

    private function plano(string $texto): string
    {
        return mb_strtolower(Str::ascii($texto));
    }
}

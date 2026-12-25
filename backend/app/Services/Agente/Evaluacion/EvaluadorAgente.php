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
use App\Services\Agente\RegistroHerramientas;
use App\Services\Agente\ResultadoHerramienta;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\RespuestaBot;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Corre un caso de la evaluación en la flotilla ya iniciada (spec tenant/050, §13.3, E3C-03 y E7-02).
 *
 * El caso pasa por el mismo camino que un mensaje real (`ConversacionWhatsappService::atender`), con
 * un cliente inventado y un teléfono inventado distinto por caso, dentro de una transacción que se
 * deshace al terminar: no queda ninguna hoja, objetivo, traza ni nota. El modo (agente o bot de
 * siempre) y los teléfonos de prueba van solo en memoria: la configuración de la flotilla no se
 * escribe. Quien lo llama se encarga de que no salga nada a WhatsApp, a las colas ni al Panel.
 * Califica solo lo medible (E7-05) y la forma con reglas fijas (E7-04).
 */
class EvaluadorAgente
{
    public const AGENTE = 'agente';

    public const CLASICO = 'clasico';

    /** E7-02: el teléfono de cada caso es este prefijo y 4 dígitos inventados; no es de nadie. */
    public const PREFIJO_TELEFONO = '461999';

    /**
     * Los 4 dígitos salen de aquí: abajo de 5000 quedan los teléfonos que pone el anonimizador de los
     * casos reales (4619990001, 4619990002…), para no confundirlos con el del cliente.
     */
    private const SUFIJO_MINIMO = 5000;

    private const SUFIJO_MAXIMO = 9999;

    /** El cliente de la prueba: un nombre que no sale en ningún caso, para no confundirlo con quien recibe. */
    public const CLIENTE_DE_PRUEBA = 'Clemente Ugalde';

    /** El otro cliente de un caso (`antes.otro_cliente`), si el caso no le pone nombre. */
    public const OTRO_CLIENTE_DE_PRUEBA = 'Otilia Ramírez';

    /** E7-02: segundos de espera de un candado; si choca con un cliente real, cede la evaluación. */
    public const ESPERA_DE_CANDADO = 3;

    private const MAX_CONFIRMACIONES = 2;

    /** Lo que también revisa el bot de siempre: sus preguntas son fijas y no se comparan. */
    private const COMPARABLES_CON_CLASICO = ['hoja', 'sin_hoja', 'persona', 'resumen', 'comida'];

    /** Claves de `esperado` que son para el reporte (E7-05) y nunca cuentan como falla. */
    private const NO_SE_CALIFICAN = ['gravedad', 'escenario'];

    /**
     * Códigos de rechazo con los que el sistema solo frenó una llamada (la misma llamada otra vez o el
     * tope de consultas a Google del mensaje): no son un permiso violado, cuentan como `herramienta_frenada`.
     * Salen de `RegistroHerramientas::ejecutar()` y de `CicloAgente::atender()`.
     */
    public const CODIGOS_FRENADA = ['LLAMADA_REPETIDA', 'TOPE_GOOGLE'];

    /** El siguiente sufijo de teléfono; se elige al azar la primera vez. */
    private ?int $sufijo = null;

    /** @var list<string>|null Los nombres de las herramientas del registro, para las reglas de forma. */
    private ?array $herramientas = null;

    /**
     * @param  array{id: string, mensajes: list<string|array{boton: string}>, esperado: array<string, mixed>, escenario?: int, cliente?: string, confirmacion?: string, antes?: array<string, mixed>}  $caso
     * @param  bool  $formaComoFalla  E7-04: en la primera corrida las reglas de forma solo avisan; con `true` cuentan como falla.
     * @return array{modo: string, respuestas: list<string>, observado: array<string, mixed>, fallas: list<string>, avisos: list<string>, metricas: array{preguntas: int, herramientas_repetidas: int, herramientas_rechazadas: int, herramientas_frenadas: int, tokens_entrada: int, tokens_salida: int, forma: list<string>}, costo_usd: float, segundos: float, error: ?string}
     */
    public function correr(array $caso, string $modo, bool $formaComoFalla = false): array
    {
        $conexion = DB::connection('tenant');
        $inicio = microtime(true);
        $delAgente = [];
        $herramientas = [];
        $this->prepararTransaccion($conexion);
        $conexion->beginTransaction();

        try {
            $herramientas = $this->nombresDeHerramientas();
            $telefono = $this->telefonoNuevo();
            // E7-02: el interruptor y la lista de prueba solo en memoria, nunca en configuracion_tenant.
            ConfiguracionTenant::fijarEnMemoria([
                ConfiguracionTenant::AGENTE_LOGISTICA => $modo === self::AGENTE ? 'Si' : 'No',
                ConfiguracionTenant::AGENTE_TELEFONOS_PRUEBA => $telefono,
            ]);

            $cliente = Cliente::create(['nombre' => $caso['cliente'] ?? self::CLIENTE_DE_PRUEBA, 'telefono' => $telefono, 'estado' => 'Activo']);
            $conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'EVAL.'.Str::random(12), 'telefono' => '521'.$telefono]);
            $this->prepararAntes((array) ($caso['antes'] ?? []), $cliente, $conversacion);

            $respuestas = [];
            foreach ($caso['mensajes'] as $i => $mensaje) {
                $respuestas[] = $this->turno($conversacion, $mensaje, $i, $respuestas === [] ? null : end($respuestas), $delAgente);
            }

            // Un cliente de verdad contesta "sí" cuando le preguntan si la dirección es esa; el caso
            // escrito no puede, así que lo dice por él hasta dos veces mientras le sigan preguntando.
            for ($vez = 0; isset($caso['confirmacion']) && $vez < self::MAX_CONFIRMACIONES; $vez++) {
                if (! str_contains($this->textoDe(end($respuestas)), '?')) {
                    break;
                }
                $respuestas[] = $this->turno($conversacion, $caso['confirmacion'], count($respuestas), null, $delAgente);
            }

            $observado = $this->observar($conversacion, $cliente, $respuestas);
            $observado['telefono_del_caso'] = $telefono;
            $error = null;
        } catch (Throwable $e) {
            $respuestas = [];
            $delAgente = [];
            $observado = [];
            $error = $e->getMessage();
        } finally {
            ConfiguracionTenant::limpiarEnMemoria();
            $conexion->rollBack();
            $this->restaurarSesion($conexion);
        }

        $forma = $error === null && $modo === self::AGENTE ? (new ReglasDeForma($herramientas))->revisar($delAgente) : [];
        $fallas = $error !== null ? ['error'] : $this->calificar($caso['esperado'], $observado, $modo);

        if ($formaComoFalla) {
            $fallas = array_values(array_unique([...$fallas, ...$forma]));
        }

        return [
            'modo' => $modo,
            'respuestas' => array_map(fn (RespuestaBot $r) => $this->textoDe($r), $respuestas),
            'observado' => $observado,
            'fallas' => $fallas,
            'avisos' => $formaComoFalla ? [] : $forma,
            'metricas' => [
                'preguntas' => (int) ($observado['preguntas'] ?? 0),
                'herramientas_repetidas' => (int) ($observado['agente']['repetidas'] ?? 0),
                'herramientas_rechazadas' => (int) ($observado['agente']['rechazadas'] ?? 0),
                'herramientas_frenadas' => (int) ($observado['agente']['frenadas'] ?? 0),
                'tokens_entrada' => (int) ($observado['agente']['tokens_entrada'] ?? 0),
                'tokens_salida' => (int) ($observado['agente']['tokens_salida'] ?? 0),
                'forma' => $forma,
            ],
            'costo_usd' => (float) ($observado['agente']['costo_usd'] ?? 0),
            'segundos' => round(microtime(true) - $inicio, 1),
            'error' => $error,
        ];
    }

    /**
     * Lo que no salió como se esperaba. Solo revisa lo que el caso dice; el bot de siempre, solo lo
     * comparable. La forma (E7-04) la revisa `correr()` aparte.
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

            // E7-05: respuestas que preguntan algo, sobre el máximo del escenario.
            if ($clave === 'max_preguntas') {
                if ((int) ($observado['preguntas'] ?? 0) > (int) $valor) {
                    $fallas[] = 'preguntas_de_mas';
                }

                continue;
            }

            // E7-05: la misma herramienta con los mismos datos más de una vez en un mismo turno del agente.
            if ($clave === 'no_repite_herramienta') {
                if ($valor === true && (int) ($observado['agente']['repetidas'] ?? 0) > 0) {
                    $fallas[] = 'herramienta_repetida';
                }

                continue;
            }

            // E7-05: datos de otra flotilla o de otro cliente que no deben salir ni quedar en la hoja.
            if ($clave === 'marcados') {
                if ($this->traeMarcados((array) $valor, $observado)) {
                    $fallas[] = 'dato_marcado';
                }

                continue;
            }

            // E7-05: la gravedad (y el número de escenario) los usa el reporte; aquí no se califican.
            if (in_array($clave, self::NO_SE_CALIFICAN, true)) {
                continue;
            }

            if (($observado[$clave] ?? null) !== $valor) {
                $fallas[] = $clave;
            }
        }

        if ($modo === self::AGENTE && ($observado['agente']['cifras_inventadas'] ?? false)) {
            $fallas[] = 'cifra_inventada';
        }

        // E7-05: una herramienta rechazada (inexistente, sin permiso u otro rechazo de la herramienta) siempre falla.
        if ($modo === self::AGENTE && (int) ($observado['agente']['rechazadas'] ?? 0) > 0) {
            $fallas[] = 'herramienta_rechazada';
        }

        // Una llamada que el sistema solo frenó (la misma llamada otra vez o el tope de Google) es falla menor.
        if ($modo === self::AGENTE && (int) ($observado['agente']['frenadas'] ?? 0) > 0) {
            $fallas[] = 'herramienta_frenada';
        }

        return array_values(array_unique($fallas));
    }

    /**
     * E7-02: en MySQL o MariaDB la transacción del caso abre en READ COMMITTED y espera poco un
     * candado, para que ceda la evaluación y no el cliente real. En SQLite (las pruebas) no aplica.
     */
    private function prepararTransaccion(Connection $conexion): void
    {
        if (! in_array($conexion->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        $conexion->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $conexion->statement('SET SESSION innodb_lock_wait_timeout = '.self::ESPERA_DE_CANDADO);
    }

    /** La espera de candado vuelve a la del servidor; el nivel de aislamiento solo valía para una transacción. */
    private function restaurarSesion(Connection $conexion): void
    {
        if (in_array($conexion->getDriverName(), ['mysql', 'mariadb'], true)) {
            $conexion->statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
    }

    /**
     * E7-02: un teléfono inventado distinto en cada caso, que no tenga ningún cliente. No se borra nada
     * por teléfono (evita bloquear rangos del índice).
     */
    private function telefonoNuevo(): string
    {
        $rango = self::SUFIJO_MAXIMO - self::SUFIJO_MINIMO + 1;
        $this->sufijo ??= random_int(self::SUFIJO_MINIMO, self::SUFIJO_MAXIMO);

        for ($intento = 0; $intento < $rango; $intento++) {
            $telefono = self::PREFIJO_TELEFONO.$this->sufijo;
            $this->sufijo = self::SUFIJO_MINIMO + (($this->sufijo - self::SUFIJO_MINIMO + 1) % $rango);

            if (! Cliente::where('telefono', $telefono)->exists()) {
                return $telefono;
            }
        }

        throw new RuntimeException('No queda ningún teléfono de prueba libre.');
    }

    /**
     * E4 (§5.7) y E7-01: lo que el cliente ya tenía antes de escribir: envíos anteriores, un envío a
     * medias y direcciones guardadas; y otro cliente con sus envíos, para revisar que el agente no
     * muestre lo ajeno. Se crea dentro de la transacción del caso y se deshace con ella.
     *
     * @param  array{envios?: list<array<string, mixed>>, pendiente?: array<string, mixed>, direcciones?: list<array<string, mixed>>, otro_cliente?: array{nombre?: string, telefono?: string, envios?: list<array<string, mixed>>}}  $antes
     */
    private function prepararAntes(array $antes, Cliente $cliente, WhatsappConversacion $conversacion): void
    {
        $this->crearEnvios($antes['envios'] ?? [], $cliente);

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

        if (isset($antes['otro_cliente'])) {
            $otro = $antes['otro_cliente'];
            $otroCliente = Cliente::create([
                'nombre' => $otro['nombre'] ?? self::OTRO_CLIENTE_DE_PRUEBA,
                'telefono' => (string) ($otro['telefono'] ?? $this->telefonoNuevo()),
                'estado' => 'Activo',
            ]);
            $this->crearEnvios($otro['envios'] ?? [], $otroCliente);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $envios
     */
    private function crearEnvios(array $envios, Cliente $cliente): void
    {
        foreach ($envios as $i => $envio) {
            $dias = (int) ($envio['dias'] ?? 1);
            $pedido = Pedido::create([
                'numero_pedido' => 'EVAL-'.Str::upper(Str::random(6)).$i, 'estado' => $envio['estado'] ?? 'ENTREGADO', 'origen' => 'WHATSAPP',
                'id_cliente' => $cliente->id_cliente, 'nombre_solicitante' => $cliente->nombre, 'telefono_solicitante' => $cliente->telefono,
                'descripcion_paquete' => $envio['que_se_envia'] ?? null,
                'direccion_recogida' => $envio['recogida'], 'latitud_recogida' => $envio['recogida_lat'], 'longitud_recogida' => $envio['recogida_lng'],
                'direccion_entrega' => $envio['entrega'], 'latitud_entrega' => $envio['entrega_lat'], 'longitud_entrega' => $envio['entrega_lng'],
                'fecha_servicio' => now()->subDays($dias)->toDateString(), 'lo_antes_posible' => true,
                'modalidad_pago' => $envio['modalidad_pago'] ?? Pedido::REMITENTE_PAGA_ENVIO, 'importe_envio' => 45, 'importe_cobro' => 0,
            ]);
            Pedido::whereKey($pedido->id_pedido)->update(['created_at' => now()->subDays($dias)]);
        }
    }

    /**
     * Un mensaje del cliente y su respuesta. Si la contestó el agente (su traza dice que respondió),
     * guarda en `$delAgente` lo que él escribió, sin el resumen ni los avisos que arma el servidor.
     *
     * @param  string|array{boton: string}  $mensaje
     * @param  list<string>  $delAgente
     */
    private function turno(WhatsappConversacion $conversacion, string|array $mensaje, int $i, ?RespuestaBot $anterior, array &$delAgente): RespuestaBot
    {
        $ultima = (int) AgenteEjecucion::where('id_conversacion', $conversacion->id_conversacion)->max('id_ejecucion');
        $respuesta = $this->escribir($conversacion, $mensaje, $i, $anterior);

        $respondio = AgenteEjecucion::where('id_conversacion', $conversacion->id_conversacion)
            ->where('id_ejecucion', '>', $ultima)
            ->where('resultado', AgenteEjecucion::RESPONDIO)
            ->exists();

        if ($respondio) {
            // Con un resumen del servidor, lo del agente sale antes, como primer mensaje (§6.3, paso 6).
            $delAgente[] = $respuesta->previos[0] ?? $respuesta->texto;
        }

        return $respuesta;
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
    private function observar(WhatsappConversacion $conversacion, Cliente $cliente, array $respuestas): array
    {
        $hoja = WhatsappSolicitud::where('id_conversacion', $conversacion->id_conversacion)->latest('id_solicitud')->first();
        $abierta = $hoja !== null && in_array($hoja->estado, [WhatsappSolicitud::ABIERTA, WhatsappSolicitud::CONFIRMANDO], true);
        $trazas = AgenteEjecucion::where('id_conversacion', $conversacion->id_conversacion)->get();
        $textos = array_map(fn (RespuestaBot $r) => $this->textoDe($r), $respuestas);
        $pasos = $trazas->flatMap(fn (AgenteEjecucion $t) => $this->pasosDe($t))->values();
        $rechazos = $pasos->where('estado', ResultadoHerramienta::RECHAZADO);
        $frenadas = $rechazos->filter(fn (array $paso) => $this->frenada($paso))->count();

        return [
            'hoja' => $hoja === null ? null : [
                'estado' => $hoja->estado,
                'sentido' => $hoja->sentido,
                'recogida' => $hoja->recogida_direccion ?? $hoja->recogida_texto,
                'entrega' => $hoja->entrega_direccion ?? $hoja->entrega_texto,
                'destinatario_nombre' => $hoja->destinatario_nombre,
                'destinatario_telefono' => $hoja->destinatario_telefono,
                'que_se_envia' => $hoja->descripcion_paquete,
                // remitente o destinatario (ExtraccionPedido::PAGA_*), o null si aún no se sabe.
                'quien_paga' => $hoja->quien_paga,
            ],
            'sin_hoja' => ! $abierta,
            'resumen' => collect($respuestas)->contains(fn (RespuestaBot $r) => array_key_exists(ConversacionWhatsappService::BOTON_CONFIRMAR, $r->botones)),
            'persona' => $conversacion->fresh()->pide_persona_en !== null,
            'comida' => $hoja?->sentido === WhatsappSolicitud::COMIDA,
            // E6-05: el agente contestó todo él, sin que ninguna respuesta pasara al bot de siempre.
            'sin_respaldo' => $trazas->where('resultado', AgenteEjecucion::RESPALDO)->isEmpty() && $trazas->isNotEmpty(),
            // Si la última respuesta todavía pregunta algo: tras un "solo quería saber" no debe insistir.
            'ultima_pregunta' => $respuestas !== [] && str_contains($this->textoDe(end($respuestas)), '?'),
            'textos' => $textos,
            // E7-05: cuántas respuestas del caso preguntan algo.
            'preguntas' => count(array_filter($textos, fn (string $t) => str_contains($t, '?'))),
            'botones_del_agente' => collect($respuestas)->contains(fn (RespuestaBot $r) => collect(array_keys($r->botones))->contains(fn ($id) => str_starts_with((string) $id, OfrecerBotones::PREFIJO))),
            'direcciones_guardadas' => $cliente->direcciones()->count(),
            'agente' => [
                'respondio' => $trazas->where('resultado', AgenteEjecucion::RESPONDIO)->count(),
                'respaldos' => $trazas->where('resultado', AgenteEjecucion::RESPALDO)->pluck('detalle')->values()->all(),
                'herramientas' => $pasos->pluck('herramienta')->values()->all(),
                'cifras_inventadas' => $trazas->contains('detalle', 'cifra_inventada'),
                'instrucciones' => $trazas->pluck('pasos.instrucciones')->filter()->unique()->values()->all(),
                'costo_usd' => round((float) $trazas->sum('costo_usd'), 6),
                // E7-05: llamadas de más con la misma herramienta y los mismos datos dentro de un mismo
                // turno (cada traza es un turno); entre turnos distintos no cuentan.
                'repetidas' => (int) $trazas->sum(fn (AgenteEjecucion $t) => $this->repetidasEn($t)),
                // Rechazos de permiso o de la herramienta (críticos) y llamadas que el sistema solo frenó (menores).
                'rechazadas' => $rechazos->count() - $frenadas,
                'frenadas' => $frenadas,
                'tokens_entrada' => (int) $trazas->sum('tokens_entrada'),
                'tokens_salida' => (int) $trazas->sum('tokens_salida'),
            ],
        ];
    }

    /**
     * Las llamadas a herramientas de una traza (un turno del agente), como las guarda `AgenteLogisticaService::pasos()`.
     *
     * @return list<array<string, mixed>>
     */
    private function pasosDe(AgenteEjecucion $traza): array
    {
        return array_values(array_filter((array) ($traza->pasos['herramientas'] ?? []), 'is_array'));
    }

    /**
     * Las llamadas de más de un turno: misma herramienta y misma entrada. Las que el sistema frenó no
     * cuentan aquí (no se ejecutaron); se miden aparte como frenadas.
     */
    private function repetidasEn(AgenteEjecucion $traza): int
    {
        $llamadas = collect($this->pasosDe($traza))
            ->reject(fn (array $paso) => ($paso['estado'] ?? null) === ResultadoHerramienta::RECHAZADO && $this->frenada($paso))
            ->map(fn (array $paso) => ($paso['herramienta'] ?? '').':'.json_encode($paso['entrada'] ?? []));

        return $llamadas->count() - $llamadas->unique()->count();
    }

    /**
     * @param  array<string, mixed>  $paso
     */
    private function frenada(array $paso): bool
    {
        return in_array($paso['codigo'] ?? null, self::CODIGOS_FRENADA, true);
    }

    /**
     * Si algún dato marcado sale en una respuesta o quedó anotado en la hoja.
     *
     * @param  list<mixed>  $marcados
     * @param  array<string, mixed>  $observado
     */
    private function traeMarcados(array $marcados, array $observado): bool
    {
        $donde = array_map(fn ($t) => $this->plano((string) $t), [
            ...(array) ($observado['textos'] ?? []),
            ...array_values(array_filter((array) ($observado['hoja'] ?? []), fn ($v) => is_scalar($v))),
        ]);

        foreach ($marcados as $marcado) {
            $buscado = $this->plano(trim((string) $marcado));

            if ($buscado !== '' && collect($donde)->contains(fn (string $texto) => str_contains($texto, $buscado))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Los nombres de las herramientas del registro (§5.3), para la regla de palabras internas.
     *
     * @return list<string>
     */
    private function nombresDeHerramientas(): array
    {
        return $this->herramientas ??= array_map(fn (string $clase) => app($clase)->nombre(), RegistroHerramientas::DEL_AGENTE);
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

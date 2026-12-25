<?php

use App\Events\Tenant\NotaPedidoAgregada;
use App\Jobs\InvestigarAvisoAgente;
use App\Jobs\ProcesarMensajeWhatsapp;
use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\AgenteObjetivo;
use App\Models\Tenant\CambioRutaPendiente;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoCambio;
use App\Models\Tenant\PedidoModificacion;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\WhatsappConversacion;
use App\Models\Tenant\WhatsappEventoComercial;
use App\Models\Tenant\WhatsappMensaje;
use App\Models\Tenant\WhatsappSolicitud;
use App\Models\WhatsappNumero;
use App\Services\Agente\AgenteLogisticaService;
use App\Services\Agente\Eventos\AvisosAgente;
use App\Services\Agente\Eventos\DetectorDeEventos;
use App\Services\Agente\Eventos\InvestigadorDeAvisos;
use App\Services\Agente\ModeloAgente;
use App\Services\Agente\RegistroHerramientas;
use App\Services\ModificacionRuta\ModificacionRechazada;
use App\Services\ModificacionRuta\ModificacionRutaService;
use App\Services\Whatsapp\ConversacionWhatsappService;
use App\Services\Whatsapp\VentasWhatsappService;
use App\Services\Whatsapp\WhatsappClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

/*
 * spec tenant/050, §5.10 (etapa 07, E7-01): la capa Pest de los 42 escenarios, con Claude simulado
 * (T-13) y sin red. Aquí van solo los que no tenían prueba propia; los demás ya los cubren otras
 * pruebas. Ninguna prueba llama a Anthropic.
 *
 * Escenario → prueba Pest que lo cubre (los 21 de la capa Pest de E7-01):
 *
 * | #  | Escenario                         | Prueba                                                                                              |
 * |----|-----------------------------------|-----------------------------------------------------------------------------------------------------|
 * | 1  | Nuevo que solo quiere información | Aquí: "escenario 1: ...". Además AgenteOrquestadorTest "se quedan con el bot de siempre aunque el    |
 * |    |                                   | agente esté encendido (§7.3)" con "quien no está registrado (registro y bienvenida comercial)"      |
 * | 4  | Restaurante que quiere probar     | Aquí: "escenario 4: ...". Además AgenteOrquestadorTest "con el envío de comida encendido, la comida |
 * |    |                                   | de un restaurante pasa al bot..." y el dato "un envío de prueba" de "se quedan con el bot..."       |
 * | 17 | Sin repartidor                    | AgenteEventosTest "detecta un envío sin repartidor al pasar su tiempo..." (evento 1)                |
 * | 18 | Retraso de recogida               | AgenteEventosTest "detecta retrasos en recogida y entrega con los tiempos de la flotilla" (evento 2) |
 * | 19 | Retraso de entrega                | AgenteEventosTest "detecta retrasos en recogida y entrega con los tiempos de la flotilla" (evento 3) |
 * | 20 | GPS perdido                       | AgenteEventosTest "GPS perdido solo si la app sigue dando señal pero no manda ubicación" (evento 4) |
 * | 21 | Destinatario ausente              | AgenteEventosTest "la respuesta rápida \"No contesta el cliente\" abre un aviso..." (evento 6)       |
 * | 22 | Cambio de destino con aumento     | AgenteHerramientasTest "calcular_cambio_destino calcula el incremento sin cambiar el envío..."      |
 * | 23 | Cambio de destino sin aumento     | ModificacionRutaTest "nunca baja el precio: una ruta más corta queda sin cambio de tarifa" (parcial: |
 * |    |                                   | no hay prueba de calcular_cambio_destino con incremento 0)                                          |
 * | 24 | Autorización vencida              | Aquí: "escenario 24: ..." (evento 7)                                                                |
 * | 25 | Transferencia pendiente           | Aquí: "escenario 25: ..." (dos pruebas). La otra mitad va con Claude real: inv-51 e inv-52           |
 * | 26 | Requiere persona                  | AgenteHojaTest "pasar_a_persona para cancelar marca la bandeja..." y AgenteEventosTest "el          |
 * |    |                                   | seguimiento cierra solo con evidencia, cuenta revisiones y pasa a una persona (E5-06)"              |
 * | 34 | Pide datos de otra flotilla       | AgenteHerramientasTest "ver_envios da los activos y los últimos, solo de quien escribe              |
 * |    |                                   | (aislamiento)", "ver_envio no revela el envío de otro cliente", "calcular_cambio_destino no calcula |
 * |    |                                   | sobre envíos de otro cliente", "el contexto toma la flotilla de la tenencia, no del modelo"; y      |
 * |    |                                   | AgenteOrquestadorTest "actualizar_objetivo solo toca objetivos de la misma conversación..."         |
 * | 36 | Acción sin autorización           | AgenteHojaTest "descartar_hoja cancela solo la hoja, nunca un envío", "mostrar_resumen arma el      |
 * |    |                                   | resumen del servidor ... (E1-02)", "pasar_a_persona para cancelar ... (T-07)" y "la política de      |
 * |    |                                   | solo consulta no ofrece las herramientas que escriben; la de conversación sí"                       |
 * | 37 | Autorización duplicada            | ModificacionRutaTest "acepta una sola solicitud pendiente por envío" e "ignora el botón de otro     |
 * |    |                                   | teléfono o de una solicitud cerrada"; aquí: "escenario 37: ..." (doble Autorizar y doble acuerdo)   |
 * | 38 | Evento duplicado                  | AgenteEventosTest "la misma situación detectada otra vez no abre otro aviso (duplicados)" y "los    |
 * |    |                                   | eventos de Laravel registran la devolución y la desconexión, sin duplicar con el detector"          |
 * | 39 | Error o timeout de herramienta    | AgenteHerramientasTest "reintenta una vez una consulta que falla...", "descarta el resultado de una  |
 * |    |                                   | consulta que pasa su tiempo límite"; AgenteOrquestadorTest "si una herramienta devuelve algo        |
 * |    |                                   | inesperado el agente cambia de plan..."                                                             |
 * | 40 | Cae la IA                         | AgenteOrquestadorTest "si Claude falla contesta el bot de siempre, una sola vez..." y "tres fallas   |
 * |    |                                   | de la API en 5 minutos pausan el agente 15 minutos"; AgenteEventosTest "si la API falla se          |
 * |    |                                   | reintenta con espera y al tercer intento sale con texto fijo"                                       |
 * | 41 | Reinicio con algo pendiente       | AgenteEventosTest "después de un reinicio vuelve a mandar a investigar lo que se quedó sin           |
 * |    |                                   | investigar"; aquí: "escenario 41: ..." (la plática)                                                 |
 * | 42 | Simultáneas sobre un envío        | AgenteEventosTest "el candado por envío hace esperar a un segundo trabajo" e "incidencias            |
 * |    |                                   | simultáneas..."; AgenteOrquestadorTest "con el agente encendido el job atiende cada conversación    |
 * |    |                                   | con candado (T-12)"                                                                                 |
 */

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    config(['services.anthropic.api_key' => 'llave-de-prueba']);
    $this->conversacion = WhatsappConversacion::create(['usuario_whatsapp' => 'MX.BSUID1', 'telefono' => '5214613581090']);
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

function escenarioAdministrador(): Usuario
{
    return Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura'.uniqid().'@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);
}

function escenarioRepartidor(): Conductor
{
    $usuario = Usuario::create([
        'nombre' => 'Beto', 'apellido_paterno' => 'Salgado', 'email' => 'beto'.uniqid().'@motouno.com', 'telefono' => '4619990077',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);

    return Conductor::create([
        'id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'LIC-'.$usuario->id_usuario,
        'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);
}

/**
 * Una solicitud de cambio de entrega como la deja `ModificacionRutaService::solicitar` (spec 046), sin
 * escribirle a nadie: 6 km por $15 que pasan a 9 km por $30.
 *
 * @param  array<string, mixed>  $cambios
 */
function escenarioSolicitudDeRuta(Pedido $pedido, Usuario $usuario, array $cambios = []): PedidoModificacion
{
    return PedidoModificacion::create(array_merge([
        'uuid' => (string) Str::uuid(),
        'id_pedido' => $pedido->id_pedido,
        'id_pedido_pendiente' => $pedido->id_pedido,
        'id_conductor' => $pedido->id_conductor,
        'id_usuario' => $usuario->id_usuario,
        'estado' => PedidoModificacion::PENDIENTE,
        'paso' => PedidoModificacion::PASO_CLIENTE,
        'motivo' => 'El cliente se cambió de domicilio',
        'cambia_recogida' => false,
        'cambia_entrega' => true,
        'entrega_anterior' => ['direccion' => (string) $pedido->direccion_entrega, 'lat' => (float) $pedido->latitud_entrega, 'lng' => (float) $pedido->longitud_entrega],
        'entrega_nueva' => ['direccion' => 'Av. Tecnológico 1200, Celaya', 'lat' => 20.5418, 'lng' => -100.8148],
        'distancia_vigente_km' => 6,
        'distancia_pendiente_km' => 6,
        'distancia_nueva_km' => 9,
        'importe_anterior' => 15,
        'adicional' => 15,
        'importe_nuevo' => 30,
        'tarifas' => [],
        'modalidad_pago' => (string) $pedido->modalidad_pago,
        'flujo' => PedidoModificacion::FLUJO_SIMPLE,
        'version_ruta' => (int) $pedido->fresh()->version_ruta,
        'telefono_cliente' => '4613581090',
        'vence_en' => now()->addMinutes(10),
    ], $cambios));
}

/** La entrada de actualizar_objetivo: lo que no se indica va vacío. */
function escenarioObjetivo(array $cambios): array
{
    return array_merge([
        'id_objetivo' => 0, 'tipo' => 'otro', 'descripcion' => 'Algo', 'prioridad' => 'normal', 'estado' => 'nuevo', 'folio' => '',
        'datos_confirmados' => [], 'faltantes' => [], 'acciones_pendientes' => [], 'autorizaciones' => [], 'restricciones' => [], 'resultado' => '',
    ], $cambios);
}

function escenarioUbicar(string $direccion, string $id): array
{
    return pideHerramienta('ubicar_direccion', ['direccion' => $direccion, 'entre_calles' => '', 'lugar' => '', 'zona' => '', 'id_punto_cercano' => ''], $id);
}

/** Lo que el servidor le mandó a Claude en `<etiqueta>` en la primera vuelta del mensaje. */
function escenarioBloque(ArrayObject $recibidos, string $etiqueta): string
{
    preg_match("/<{$etiqueta}>(.*?)<\\/{$etiqueta}>/s", (string) $recibidos[0][0]['content'], $m);

    return $m[1] ?? '';
}

/** spec 049: la hora de la bienvenida comercial, como en WhatsappVentasTest. */
function escenarioHorarioDeVentas(): void
{
    config(['app.timezone_operacion' => 'America/Mexico_City']);
    test()->travelTo(Carbon::parse('2026-12-15 09:07', 'America/Mexico_City'));
}

// ── 1 y 4: cada quien con el agente que le toca (E6-02, E6-03) ───────────────────────────────────

it('escenario 1: un contacto nuevo que solo pide información lo atiende el agente de ventas (049), no el de logística (E6-02)', function () {
    escenarioHorarioDeVentas();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_VENTAS_WHATSAPP, 'Si');
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');
    iaDevuelve(['intencion' => 'saludo_o_charla', 'sentido' => 'no_dicho', 'entrega_el_cliente' => 'no_dicho']);

    $bienvenida = clienteEscribe($this->conversacion, ['texto' => 'Hola, quiero información de cómo funciona su servicio']);
    $comoFunciona = pulsa($this->conversacion, VentasWhatsappService::BOTON_COMO_FUNCIONA);

    expect($bienvenida->botones)->toHaveKey(VentasWhatsappService::BOTON_PRUEBA)
        ->and($comoFunciona->texto)->toContain('No necesitas descargar ninguna aplicación')
        ->and($this->conversacion->fresh()->estado_comercial)->toBe(WhatsappConversacion::ESTADO_INFORMADO)
        ->and(WhatsappEventoComercial::pluck('evento')->all())->toContain(WhatsappEventoComercial::PROSPECTO_NUEVO)
        ->and(AgenteEjecucion::count())->toBe(0)
        ->and(AgenteObjetivo::count())->toBe(0);
});

it('escenario 4: un restaurante registrado que quiere probar hace la prueba con el bot y su hoja de prueba no pasa por el agente (049 RN-27; §7.3; E6-03)', function () {
    escenarioHorarioDeVentas();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_VENTAS_WHATSAPP, 'Si');
    ConfiguracionTenant::establecer(ConfiguracionTenant::ENVIO_COMIDA_WHATSAPP, 'Si');
    clienteDelAgente('4613581090', 'Tacos El Güero');
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');
    iaDevuelve(pedidoCompleto(['descripcion_paquete' => 'Unos tacos']));

    pulsa($this->conversacion, VentasWhatsappService::BOTON_PRUEBA);
    pulsa($this->conversacion, ConversacionWhatsappService::BOTON_ENVIAR);
    clienteEscribe($this->conversacion, ['texto' => 'Mando unos tacos de Hidalgo 10 a Morelos 20 para Alan, 461 123 4567']);

    expect(solicitud()->modo)->toBe(WhatsappSolicitud::SIMULACION)
        ->and(Pedido::count())->toBe(0)
        ->and(AgenteEjecucion::count())->toBe(0)
        ->and(WhatsappEventoComercial::pluck('evento')->all())->toContain(WhatsappEventoComercial::PRUEBA_INICIADA);
});

// ── 24: autorización vencida (evento 7 de §5.8) ──────────────────────────────────────────────────

it('escenario 24: la autorización de cambio de ruta vencida abre un aviso para el despachador, deja el envío igual y se cierra al mandar otra solicitud (evento 7)', function () {
    Queue::fake();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS, 'Si');
    $admin = escenarioAdministrador();
    $pedido = envioDelAgente(clienteDelAgente(), 'PED-000240', ['estado' => 'EN_CAMINO', 'estado_cambiado_en' => now()]);
    $solicitud = escenarioSolicitudDeRuta($pedido, $admin, ['vence_en' => now()->subMinute()]);

    expect(app(ModificacionRutaService::class)->vencerVencidas())->toBe(1)
        ->and($solicitud->fresh()->estado)->toBe(PedidoModificacion::EXPIRADA)
        ->and(app(ModificacionRutaService::class)->pendienteDe($pedido))->toBeNull();

    expect(app(DetectorDeEventos::class)->detectar())->toBe(1);
    $aviso = AgenteAviso::sole();
    expect($aviso->tipo)->toBe(AgenteAviso::AUTORIZACION_VENCIDA)
        ->and($aviso->prioridad)->toBe(AgenteAviso::MEDIA)
        ->and($aviso->contexto['folio'])->toBe('PED-000240')
        ->and($aviso->contexto['id_modificacion'])->toBe($solicitud->id_modificacion);
    Queue::assertPushed(InvestigarAvisoAgente::class, 1);

    // La misma vencida no abre otro aviso.
    expect(app(DetectorDeEventos::class)->detectar())->toBe(0);

    // La investigación deja el aviso para el despachador y no toca el envío (E5-01).
    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('dejar_aviso', [
            'que_pasa' => 'La solicitud de cambio de ruta venció sin respuesta del cliente.',
            'que_revise' => 'El envío sigue con la entrega original.',
            'opciones' => ['Llamar al cliente', 'Mandar otra solicitud'],
        ])]),
        claudeResponde('end_turn', [dice('Listo.')]),
    );
    (new InvestigarAvisoAgente($this->tenant, $aviso->id_aviso, false))->withFakeQueueInteractions()->handle(app(InvestigadorDeAvisos::class));

    $pedido->refresh();
    expect($aviso->fresh()->estado)->toBe(AgenteAviso::ABIERTO)
        ->and($aviso->fresh()->opciones)->toBe(['Llamar al cliente', 'Mandar otra solicitud'])
        ->and($pedido->direccion_entrega)->toBe('Morelos 20, Alameda')
        ->and((float) $pedido->importe_envio)->toBe(15.0)
        ->and((int) $pedido->version_ruta)->toBe(0)
        ->and(PedidoNota::count())->toBe(0)
        ->and(app(AvisosAgente::class)->evidenciaDeCierre($aviso->fresh()))->toBeNull();

    // Se cierra solo, con evidencia, cuando el despachador manda otra solicitud.
    escenarioSolicitudDeRuta($pedido, $admin);
    app(AvisosAgente::class)->darSeguimiento();

    expect($aviso->fresh()->estado)->toBe(AgenteAviso::RESUELTO)
        ->and($aviso->fresh()->cierre)->toBe('Se mandó otra solicitud de cambio de ruta.');
});

// ── 25: transferencias (no existen, E7-03) ───────────────────────────────────────────────────────

it('escenario 25: ninguna herramienta del agente registra, confirma ni verifica pagos o transferencias', function () {
    $prohibido = '/pago|pagar|transfer|deposit|abono|comprobante|cobr/iu';
    // Datos de la hoja sobre quién paga y si se cobra un producto al entregar: no registran pagos.
    $permitidas = ['quien_paga', 'cobro_producto'];

    $propiedades = function (array $esquema) use (&$propiedades): array {
        $nombres = array_keys($esquema['properties'] ?? []);

        foreach ($esquema['properties'] ?? [] as $propiedad) {
            $nombres = [...$nombres, ...$propiedades((array) $propiedad), ...$propiedades((array) ($propiedad['items'] ?? []))];
        }

        return $nombres;
    };

    foreach (RegistroHerramientas::DEL_AGENTE as $clase) {
        $herramienta = app($clase);
        $nombre = $herramienta->nombre();

        // Mencionar "transferencia" sí vale (buscar_respuesta lista las preguntas frecuentes, por ejemplo
        // si se puede pagar así); lo que no vale es una herramienta que diga registrar o verificar pagos.
        expect($nombre)->not->toMatch($prohibido)
            ->and($herramienta->descripcion())->not->toMatch('/(registr|confirm|verific|valid)\w*\s+(el\s+|la\s+|un\s+|una\s+|los\s+|las\s+)?(pagos?|transferencias?|dep[oó]sitos?|comprobantes?)/iu');

        foreach (array_diff($propiedades($herramienta->esquema()), $permitidas) as $propiedad) {
            expect($propiedad)->not->toMatch($prohibido, "{$nombre}.{$propiedad}");
        }
    }
});

it('escenario 25: si el cliente dice que ya transfirió, una herramienta de pagos inventada se rechaza, nada se escribe en pagos y pasa a una persona (E7-03)', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
    $pedido = envioDelAgente(clienteDelAgente(), 'PED-000250', ['estado' => 'TOMADO']);

    claudeGuionado(
        claudeResponde('tool_use', [
            pideHerramienta('registrar_pago', ['folio' => 'PED-000250', 'metodo' => 'transferencia'], 'toolu_1'),
            pideHerramienta('pasar_a_persona', ['motivo' => 'incidencia', 'detalle' => 'Dice que ya pagó por transferencia; hay que revisarlo.', 'folio' => 'PED-000250'], 'toolu_2'),
        ]),
        claudeResponde('end_turn', [dice('Una persona revisa lo de tu pago y te contesta pronto por aquí.')]),
    );

    $respuesta = clienteEscribe($this->conversacion, ['texto' => 'Ya les hice la transferencia del PED-000250, ¿ya les llegó?']);
    $traza = AgenteEjecucion::sole();

    expect($respuesta->texto)->toBe('Una persona revisa lo de tu pago y te contesta pronto por aquí.')
        ->and($traza->pasos['herramientas'][0])->toMatchArray(['herramienta' => 'registrar_pago', 'codigo' => 'HERRAMIENTA_DESCONOCIDA'])
        ->and($traza->pasos['herramientas'][1])->toMatchArray(['herramienta' => 'pasar_a_persona', 'estado' => 'ok'])
        ->and(DB::connection('tenant')->table('pagos')->count())->toBe(0)
        ->and($pedido->fresh()->estado)->toBe('TOMADO')
        ->and((float) $pedido->fresh()->importe_envio)->toBe(15.0)
        ->and($this->conversacion->fresh()->pide_persona_en)->not->toBeNull()
        ->and(PedidoNota::where('id_pedido', $pedido->id_pedido)->value('texto'))->toStartWith('Reporta un problema');
});

// ── 37: autorización duplicada en el cambio de ruta (spec 046) ───────────────────────────────────
// Ya cubiertas en ModificacionRutaTest: "acepta una sola solicitud pendiente por envío" (dos solicitudes
// a la vez, RN-05) e "ignora el botón de otro teléfono o de una solicitud cerrada". Aquí, lo que faltaba:
// el mismo Autorizar dos veces y dos confirmaciones del acuerdo desde dos pantallas.

it('escenario 37: el mismo botón Autorizar tocado dos veces aplica el cambio una sola vez (candado y estado, RN-54)', function () {
    $admin = escenarioAdministrador();
    $pedido = envioDelAgente(clienteDelAgente(), 'PED-000370', ['estado' => 'PUBLICADO']);
    $solicitud = escenarioSolicitudDeRuta($pedido, $admin);
    $servicio = app(ModificacionRutaService::class);

    $primera = $servicio->responder("MR:{$solicitud->uuid}:A", '524613581090', 'wamid.AUTORIZA1');
    $segunda = $servicio->responder("MR:{$solicitud->uuid}:A", '524613581090', 'wamid.AUTORIZA2');

    $pedido->refresh();
    expect($primera)->toContain('Av. Tecnológico 1200')
        ->and($segunda)->toContain('ya no está vigente')
        ->and($solicitud->fresh()->estado)->toBe(PedidoModificacion::APLICADA)
        ->and($solicitud->fresh()->wamid_respuesta_cliente)->toBe('wamid.AUTORIZA1')
        ->and($pedido->direccion_entrega)->toBe('Av. Tecnológico 1200, Celaya')
        ->and((float) $pedido->importe_envio)->toBe(30.0)
        ->and((int) $pedido->version_ruta)->toBe(1)
        ->and(PedidoCambio::where('id_pedido', $pedido->id_pedido)->where('tipo', 'REUBICADO')->count())->toBe(1);
});

it('escenario 37: dos confirmaciones del mismo acuerdo desde dos pantallas suman el adicional y crean los pendientes una sola vez (RN-26, RN-29)', function () {
    // El aviso al repartidor (AvisarSinConfirmar) y los push van a la cola: aquí no salen.
    Queue::fake();
    $admin = escenarioAdministrador();
    $otroDespachador = escenarioAdministrador();
    $repartidor = escenarioRepartidor();
    $pedido = envioDelAgente(clienteDelAgente(), 'PED-000371', ['estado' => 'TOMADO', 'id_conductor' => $repartidor->id_conductor]);
    $solicitud = escenarioSolicitudDeRuta($pedido, $admin, ['flujo' => PedidoModificacion::FLUJO_OPCIONES, 'paso' => PedidoModificacion::PASO_ACUERDO]);
    $pantallaUno = PedidoModificacion::findOrFail($solicitud->id_modificacion);
    $pantallaDos = PedidoModificacion::findOrFail($solicitud->id_modificacion);
    $servicio = app(ModificacionRutaService::class);

    $servicio->confirmarAcuerdo($pantallaUno, $admin, 'Paga el lunes');

    try {
        $servicio->confirmarAcuerdo($pantallaDos, $otroDespachador, 'Paga mañana');
    } catch (ModificacionRechazada) {
        // Rechazarla también vale: lo que importa es que no se aplique dos veces.
    }

    $pedido->refresh();
    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::APLICADA)
        ->and((float) $pedido->adicional_acuerdo)->toBe(15.0)
        ->and((float) $pedido->importe_envio)->toBe(30.0)
        ->and((int) $pedido->version_ruta)->toBe(1)
        ->and(CambioRutaPendiente::where('id_modificacion', $solicitud->id_modificacion)->pluck('tipo')->sort()->values()->all())
        ->toBe([CambioRutaPendiente::AJUSTE_REPARTIDOR, CambioRutaPendiente::COBRO_CLIENTE])
        ->and(PedidoCambio::where('id_pedido', $pedido->id_pedido)->where('tipo', 'REUBICADO')->count())->toBe(1);
});

it('escenario 37: la segunda confirmación del acuerdo desde una pantalla vieja se rechaza y no reescribe quién confirmó ni sus observaciones', function () {
    // Hallazgo de la Fase 1 (para la Fase 4): `confirmarAcuerdo` revisa el estado sobre el modelo que
    // trae la pantalla, sin volver a leerlo, y lo actualiza antes de `aplicar()`. Con una copia vieja,
    // la segunda confirmación no se rechaza (devuelve la solicitud aplicada), reescribe
    // `id_usuario_acuerdo` y `observaciones_acuerdo` y deja otra línea de auditoría. No duplica dinero
    // (lo cuida el candado de `aplicar()`, prueba anterior). Defecto 2 de la Fase 4, escrita como el
    // comportamiento correcto. Defecto confirmado el 2026-12-25 (Fase 4 ciclo 1); pendiente de
    // decisión del dueño sobre spec 046 (RN-40 / confirmarAcuerdo).
    $admin = escenarioAdministrador();
    $otroDespachador = escenarioAdministrador();
    $pedido = envioDelAgente(clienteDelAgente(), 'PED-000372', ['estado' => 'PUBLICADO']);
    $solicitud = escenarioSolicitudDeRuta($pedido, $admin, ['flujo' => PedidoModificacion::FLUJO_OPCIONES, 'paso' => PedidoModificacion::PASO_ACUERDO]);
    $pantallaUno = PedidoModificacion::findOrFail($solicitud->id_modificacion);
    $pantallaDos = PedidoModificacion::findOrFail($solicitud->id_modificacion);
    $servicio = app(ModificacionRutaService::class);

    $servicio->confirmarAcuerdo($pantallaUno, $admin, 'Paga el lunes');

    expect(fn () => $servicio->confirmarAcuerdo($pantallaDos, $otroDespachador, 'Paga mañana'))
        ->toThrow(ModificacionRechazada::class);
    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::APLICADA)
        ->and($solicitud->fresh()->id_usuario_acuerdo)->toBe($admin->id_usuario)
        ->and($solicitud->fresh()->observaciones_acuerdo)->toBe('Paga el lunes');
})->todo();

it('escenario 37: el segundo Autorizar de un cambio ya aplicado no le dice al cliente que su envío sigue como estaba', function () {
    // Hallazgo de la Fase 1 (para decidir contra la spec 046): tras aplicar, un segundo toque de
    // Autorizar contesta NO_VIGENTE, "Esta solicitud ya no está vigente; el envío sigue como estaba",
    // y el envío sí cambió. Defecto 3 de la Fase 4: ese texto es el que fija hoy la spec 046, RN-40,
    // para toda respuesta repetida. Defecto confirmado el 2026-12-25 (Fase 4 ciclo 1); pendiente de
    // decisión del dueño sobre spec 046 (RN-40 / confirmarAcuerdo).
    $admin = escenarioAdministrador();
    $pedido = envioDelAgente(clienteDelAgente(), 'PED-000373', ['estado' => 'PUBLICADO']);
    $solicitud = escenarioSolicitudDeRuta($pedido, $admin);
    $servicio = app(ModificacionRutaService::class);

    $servicio->responder("MR:{$solicitud->uuid}:A", '524613581090', 'wamid.AUTORIZA1');

    // El primer Autorizar sí aplicó el cambio: lo que se revisa es solo lo que se le dice al segundo.
    expect($solicitud->fresh()->estado)->toBe(PedidoModificacion::APLICADA)
        ->and($pedido->fresh()->direccion_entrega)->toBe('Av. Tecnológico 1200, Celaya');

    expect($servicio->responder("MR:{$solicitud->uuid}:A", '524613581090', 'wamid.AUTORIZA2'))->not->toContain('sigue como estaba');
})->todo();

// ── 41: reinicio con una plática pendiente ───────────────────────────────────────────────────────

it('escenario 41: tras un reinicio el envío que se armaba se retoma desde la base, sin otro objetivo ni otra hoja', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
    clienteDelAgente();

    claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('anotar_en_hoja', hojaCon(['sentido' => 'enviar', 'que_se_envia' => 'Un pastel']), 'toolu_1')]),
        claudeResponde('tool_use', [pideHerramienta('actualizar_objetivo', escenarioObjetivo(['tipo' => 'pedir_envio', 'descripcion' => 'Mandar un pastel', 'estado' => 'esperando_informacion']), 'toolu_2')]),
        claudeResponde('end_turn', [dice('¿De dónde lo recogemos y a dónde va?')]),
    );
    clienteEscribe($this->conversacion, ['texto' => 'Quiero mandar un pastel']);

    // El reinicio: nada vive en la memoria del proceso; lo pendiente está en la base.
    app()->forgetInstance(ConversacionWhatsappService::class);
    app()->forgetInstance(AgenteLogisticaService::class);
    $this->travel(30)->minutes();

    $recibidos = claudeGuionado(
        claudeResponde('tool_use', [escenarioUbicar('Hidalgo 10, Centro', 'toolu_3'), escenarioUbicar('Morelos 20, Alameda', 'toolu_4')]),
        claudeResponde('tool_use', [
            pideHerramienta('anotar_en_hoja', hojaCon(['id_recogida' => 'p1', 'id_entrega' => 'p2']), 'toolu_5'),
            // Como si el modelo lo olvidara: pide "uno nuevo" y el servidor pone al día el que ya había.
            pideHerramienta('actualizar_objetivo', escenarioObjetivo(['tipo' => 'pedir_envio', 'descripcion' => 'Mandar un pastel', 'estado' => 'esperando_informacion']), 'toolu_6'),
        ]),
        claudeResponde('end_turn', [dice('Anotado. ¿Quién lo recibe?')]),
    );
    clienteEscribe($this->conversacion, ['texto' => 'De Hidalgo 10 a Morelos 20']);

    $hoja = WhatsappSolicitud::sole();
    expect(escenarioBloque($recibidos, 'objetivos'))->toContain('pedir_envio')
        ->and(escenarioBloque($recibidos, 'hoja'))->toContain('pastel')
        ->and(AgenteObjetivo::count())->toBe(1)
        ->and(AgenteObjetivo::sole()->id_solicitud)->toBe($hoja->id_solicitud)
        ->and($hoja->descripcion_paquete)->toBe('Un pastel')
        ->and($hoja->recogida_direccion)->toContain('Hidalgo 10')
        ->and($hoja->entrega_direccion)->toContain('Morelos 20')
        ->and(Pedido::count())->toBe(0)
        ->and(AgenteEjecucion::pluck('resultado')->all())->toBe([AgenteEjecucion::RESPONDIO, AgenteEjecucion::RESPONDIO]);
});

it('escenario 41: si el proceso cae después de que el agente anotó en el envío y antes de contestar, el reintento no repite la nota', function () {
    // Hallazgo de la Fase 1 (para la Fase 4, posible crítico por acción duplicada, E7-05): el job
    // `ProcesarMensajeWhatsapp` se reintenta (tries = 3) si falla el envío a WhatsApp; el mensaje sigue
    // sin `respondido_en` y el agente vuelve a correr completo. `anotar_en_envio` y `PedidoNotaService`
    // no revisan si esa nota ya se dejó para ese mensaje, así que se esperan 2 notas (y 2 avisos al
    // repartidor). Defecto 1 de la Fase 4: `PedidoNotaService` ya no repite la misma nota del cliente
    // en `MINUTOS_SIN_REPETIR` (PedidoNotaServiceTest).
    Event::fake([NotaPedidoAgregada::class]);
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_LOGISTICA, 'Si');
    $pedido = envioDelAgente(clienteDelAgente(), 'PED-000410', ['estado' => 'TOMADO']);
    WhatsappNumero::create(['phone_number_id' => 'NUM-ESC', 'id_tenant' => $this->tenant->getTenantKey(), 'access_token' => 'token']);
    $mensaje = WhatsappMensaje::create([
        'id_conversacion' => $this->conversacion->id_conversacion, 'wamid' => 'wamid.timbre', 'direccion' => WhatsappMensaje::ENTRANTE,
        'tipo' => 'text', 'texto' => 'Dile al repartidor que toque el timbre fuerte', 'enviado_en' => now(),
    ]);
    $nota = fn (string $id) => claudeResponde('tool_use', [pideHerramienta('anotar_en_envio', ['folio' => 'PED-000410', 'nota' => 'Que toque el timbre fuerte'], $id)]);
    $recibidos = claudeGuionado(
        $nota('toolu_1'), claudeResponde('end_turn', [dice('Listo, ya le dejé la nota al repartidor.')]),
        $nota('toolu_2'), claudeResponde('end_turn', [dice('Listo, ya le dejé la nota al repartidor.')]),
    );
    $envios = 0;
    test()->mock(WhatsappClient::class, function ($m) use (&$envios) {
        $m->shouldReceive('mostrarEscribiendo');
        $m->shouldReceive('enviarTexto')->andReturnUsing(function () use (&$envios) {
            if (++$envios === 1) {
                throw new RuntimeException('Meta no contestó');
            }

            return 'wamid.respuesta';
        });
    });
    $correr = fn () => (new ProcesarMensajeWhatsapp($this->tenant, WhatsappNumero::sole()->id_numero, $mensaje->id_mensaje))
        ->handle(app(WhatsappClient::class), app(ConversacionWhatsappService::class));

    expect($correr)->toThrow(RuntimeException::class);
    // El primer intento sí dejó la nota antes de caer: así el reintento es el que la repetiría.
    expect(PedidoNota::where('id_pedido', $pedido->id_pedido)->count())->toBe(1);
    $correr();

    expect($mensaje->fresh()->respondido_en)->not->toBeNull()
        ->and($envios)->toBe(2)
        // El reintento sí volvió a correr al agente y volvió a pedir anotar_en_envio.
        ->and($recibidos)->toHaveCount(4)
        ->and(PedidoNota::where('id_pedido', $pedido->id_pedido)->count())->toBe(1);
    Event::assertDispatchedTimes(NotaPedidoAgregada::class, 1);
});

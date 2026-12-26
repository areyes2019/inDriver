<?php

use Anthropic\Core\Exceptions\APIConnectionException;
use App\Events\Tenant\ConductorDesconectadoPorInactividad;
use App\Events\Tenant\PedidoDevuelto;
use App\Jobs\InvestigarAvisoAgente;
use App\Models\Tenant\AgenteAviso;
use App\Models\Tenant\AgenteEjecucion;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\ConductorMensaje;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\Usuario;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\Eventos\AvisosAgente;
use App\Services\Agente\Eventos\DetectorDeEventos;
use App\Services\Agente\Eventos\InvestigadorDeAvisos;
use App\Services\Agente\Herramientas\Eventos\VerEnvioOperativo;
use App\Services\ConductorMensajeService;
use App\Services\Agente\ModeloAgente;
use App\Services\Agente\PoliticaAutonomia;
use App\Services\Agente\RegistroHerramientas;
use GuzzleHttp\Psr7\Request as PeticionPsr;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/AgenteAyudantes.php';

uses(RefreshDatabase::class);

// spec tenant/050, §5.8 (etapa 05): avisos del agente por eventos operativos. Detección con reglas
// fijas, sin duplicados, investigación en la cola con Claude simulado (T-13), seguimiento, cierre
// automático con evidencia y paso a una persona. Ninguna prueba llama a Anthropic.

beforeEach(function () {
    $this->tenant = iniciarFlotillaDelAgente();
    config(['services.anthropic.api_key' => 'llave-de-prueba']);
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS, 'Si');
    $this->cliente = clienteDelAgente();
});

afterEach(function () {
    cerrarFlotillaDelAgente();
});

function repartidorDelAviso(array $estado = []): Conductor
{
    $usuario = Usuario::create([
        'nombre' => 'Juan', 'apellido_paterno' => 'Pérez', 'email' => 'juan'.uniqid().'@moto.mx', 'telefono' => '4617001122',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $conductor = Conductor::create([
        'id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'LIC-'.$usuario->id_usuario,
        'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);
    ConductorEstado::create(array_merge([
        'id_conductor' => $conductor->id_conductor, 'estado' => 'ONLINE', 'ultima_conexion' => now(),
        'ultima_actualizacion' => now(), 'ultima_posicion_en' => now(), 'ultima_latitud' => 20.525, 'ultima_longitud' => -100.815,
    ], $estado));

    return $conductor;
}

/** Publicado hace `$minutos` y sin repartidor. */
function publicadoHace(?Pedido $pedido, int $minutos, string $folio = 'PED-000060'): Pedido
{
    $pedido ??= envioDelAgente(test()->cliente, $folio);
    $pedido->forceFill(['estado' => 'PUBLICADO', 'fecha_publicacion' => now()->subMinutes($minutos), 'estado_cambiado_en' => now()->subMinutes($minutos)])->save();

    return $pedido;
}

function investigarAviso(AgenteAviso $aviso, bool $escalar = false): InvestigarAvisoAgente
{
    $trabajo = (new InvestigarAvisoAgente(test()->tenant, $aviso->id_aviso, $escalar))->withFakeQueueInteractions();
    $trabajo->handle(app(InvestigadorDeAvisos::class));

    return $trabajo;
}

function avisoRedactado(): array
{
    return pideHerramienta('dejar_aviso', [
        'que_pasa' => 'PED-000060 lleva 12 minutos sin repartidor.',
        'que_revise' => 'Hay 1 repartidor libre: Juan Pérez a 0.6 km de la recogida.',
        'opciones' => ['Asignarlo a mano a Juan Pérez', 'Llamar al cliente'],
    ]);
}

it('detecta un envío sin repartidor al pasar su tiempo y lo manda a investigar (eventos 1, E5-06)', function () {
    Queue::fake();
    publicadoHace(null, 9);

    expect(app(DetectorDeEventos::class)->detectar())->toBe(0);

    Pedido::first()->forceFill(['fecha_publicacion' => now()->subMinutes(11)])->save();

    expect(app(DetectorDeEventos::class)->detectar())->toBe(1);
    $aviso = AgenteAviso::sole();
    expect($aviso->tipo)->toBe(AgenteAviso::SIN_REPARTIDOR)
        ->and($aviso->estado)->toBe(AgenteAviso::NUEVO)
        ->and($aviso->prioridad)->toBe(AgenteAviso::MEDIA)
        ->and($aviso->contexto['folio'])->toBe('PED-000060');
    Queue::assertPushed(InvestigarAvisoAgente::class, 1);
});

it('un programado que nadie toma es su propio tipo (evento 8)', function () {
    Queue::fake();
    publicadoHace(envioDelAgente($this->cliente, 'PED-000061', ['lo_antes_posible' => false, 'hora_desde' => '10:00', 'hora_hasta' => '11:00']), 15);

    app(DetectorDeEventos::class)->detectar();

    expect(AgenteAviso::sole()->tipo)->toBe(AgenteAviso::PROGRAMADO_SIN_TOMAR);
});

it('la misma situación detectada otra vez no abre otro aviso (duplicados)', function () {
    Queue::fake();
    publicadoHace(null, 12);

    app(DetectorDeEventos::class)->detectar();
    app(DetectorDeEventos::class)->detectar();
    app(DetectorDeEventos::class)->detectar();

    expect(AgenteAviso::count())->toBe(1);
    Queue::assertPushed(InvestigarAvisoAgente::class, 1);
});

it('con los avisos apagados no detecta nada (E5-02)', function () {
    Queue::fake();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS, 'No');
    publicadoHace(null, 30);

    app(DetectorDeEventos::class)->detectar();

    expect(AgenteAviso::count())->toBe(0);
});

it('detecta retrasos en recogida y entrega con los tiempos de la flotilla (eventos 2 y 3)', function () {
    Queue::fake();
    $conductor = repartidorDelAviso();
    envioDelAgente($this->cliente, 'PED-000070', ['estado' => 'TOMADO', 'id_conductor' => $conductor->id_conductor, 'estado_cambiado_en' => now()->subMinutes(31)]);
    $otro = repartidorDelAviso();
    envioDelAgente($this->cliente, 'PED-000071', ['estado' => 'EN_CAMINO', 'id_conductor' => $otro->id_conductor, 'estado_cambiado_en' => now()->subMinutes(45)]);

    app(DetectorDeEventos::class)->detectar();
    expect(AgenteAviso::pluck('tipo')->all())->toBe([AgenteAviso::RETRASO_RECOGIDA]);

    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS_TIEMPOS, json_encode(['retraso_entrega' => 40]));
    app(DetectorDeEventos::class)->detectar();

    expect(AgenteAviso::where('tipo', AgenteAviso::RETRASO_ENTREGA)->first()->prioridad)->toBe(AgenteAviso::ALTA);
});

it('GPS perdido solo si la app sigue dando señal pero no manda ubicación (evento 4)', function () {
    Queue::fake();
    $conPosicion = repartidorDelAviso();
    envioDelAgente($this->cliente, 'PED-000080', ['estado' => 'EN_CAMINO', 'id_conductor' => $conPosicion->id_conductor, 'estado_cambiado_en' => now()->subMinutes(20)]);
    $sinPosicion = repartidorDelAviso(['ultima_posicion_en' => now()->subMinutes(15)]);
    envioDelAgente($this->cliente, 'PED-000081', ['estado' => 'EN_CAMINO', 'id_conductor' => $sinPosicion->id_conductor, 'estado_cambiado_en' => now()->subMinutes(20)]);
    $sinSenal = repartidorDelAviso(['ultima_actualizacion' => now()->subMinutes(15), 'ultima_posicion_en' => now()->subMinutes(15)]);
    envioDelAgente($this->cliente, 'PED-000082', ['estado' => 'EN_CAMINO', 'id_conductor' => $sinSenal->id_conductor, 'estado_cambiado_en' => now()->subMinutes(20)]);

    app(DetectorDeEventos::class)->detectar();

    $gps = AgenteAviso::where('tipo', AgenteAviso::GPS_PERDIDO)->get();
    expect($gps)->toHaveCount(1)
        ->and($gps->first()->id_conductor)->toBe($sinPosicion->id_conductor);
});

it('"No contesta el cliente" en el chat único durante el viaje abre un aviso de entrega (evento 6); sin viaje o en pedido_notas no', function () {
    Queue::fake();
    $conductor = repartidorDelAviso();
    $pedido = envioDelAgente($this->cliente, 'PED-000090', ['estado' => 'ARRIBADO_A_ENTREGA', 'id_conductor' => $conductor->id_conductor, 'estado_cambiado_en' => now()]);
    // spec 047 v1.12, §5.8 de la 050: lo viejo de pedido_notas ya no se lee; sin viaje no hay envío.
    PedidoNota::create(['id_pedido' => $pedido->id_pedido, 'texto' => 'No encuentro la dirección', 'origen' => PedidoNota::REPARTIDOR]);
    ConductorMensaje::create(['id_conductor' => $conductor->id_conductor, 'texto' => 'No contesta el cliente', 'origen' => ConductorMensaje::REPARTIDOR]);
    ConductorMensaje::create(['id_conductor' => $conductor->id_conductor, 'id_pedido' => $pedido->id_pedido, 'texto' => 'Enterado 👍', 'origen' => ConductorMensaje::REPARTIDOR]);

    app(DetectorDeEventos::class)->detectar();
    expect(AgenteAviso::count())->toBe(0);

    app(ConductorMensajeService::class)->escribirDelRepartidor($conductor, 'No contesta el cliente');
    app(DetectorDeEventos::class)->detectar();
    app(DetectorDeEventos::class)->detectar();

    expect(AgenteAviso::sole()->tipo)->toBe(AgenteAviso::DESTINATARIO_AUSENTE)
        ->and(AgenteAviso::sole()->id_pedido)->toBe($pedido->id_pedido);
});

it('ver_envio_operativo enseña las notas del cliente y los mensajes del chat único de ese envío (§5.8)', function () {
    $conductor = repartidorDelAviso();
    $pedido = envioDelAgente($this->cliente, 'PED-000091', ['estado' => 'ARRIBADO_A_ENTREGA', 'id_conductor' => $conductor->id_conductor, 'estado_cambiado_en' => now()]);
    PedidoNota::create(['id_pedido' => $pedido->id_pedido, 'texto' => 'Que toque fuerte', 'origen' => PedidoNota::CLIENTE]);
    PedidoNota::create(['id_pedido' => $pedido->id_pedido, 'texto' => 'Viejo del chat del envío', 'origen' => PedidoNota::DESPACHADOR]);
    ConductorMensaje::create(['id_conductor' => $conductor->id_conductor, 'texto' => 'Sin viaje', 'origen' => ConductorMensaje::REPARTIDOR]);
    ConductorMensaje::create(['id_conductor' => $conductor->id_conductor, 'id_pedido' => $pedido->id_pedido, 'texto' => 'No contesta el cliente', 'origen' => ConductorMensaje::REPARTIDOR]);
    $aviso = AgenteAviso::create(['tipo' => AgenteAviso::DESTINATARIO_AUSENTE, 'id_pedido' => $pedido->id_pedido, 'id_conductor' => $conductor->id_conductor, 'llave' => 'prueba', 'correlacion' => 'prueba', 'estado' => AgenteAviso::ABIERTO, 'prioridad' => AgenteAviso::ALTA, 'detectado_en' => now()]);

    $notas = app(VerEnvioOperativo::class)->ejecutar([], ContextoAgente::paraAviso($aviso))->datos['notas_recientes'];

    expect(array_column($notas, 'texto'))->toBe(['Que toque fuerte', 'No contesta el cliente'])
        ->and(array_column($notas, 'de'))->toBe(['cliente', 'repartidor']);
});

it('el envío cerrado por incidencia deja un resumen sin seguimiento (evento 9)', function () {
    Queue::fake();
    envioDelAgente($this->cliente, 'PED-000095', ['estado' => 'INCIDENCIA', 'estado_cambiado_en' => now()]);

    app(DetectorDeEventos::class)->detectar();

    expect(AgenteAviso::sole()->tipo)->toBe(AgenteAviso::CERRADO_CON_PROBLEMA)
        ->and(AgenteAviso::sole()->prioridad)->toBe(AgenteAviso::BAJA);
});

it('los eventos de Laravel registran la devolución y la desconexión, sin duplicar con el detector (evento 5)', function () {
    Queue::fake();
    $conductor = repartidorDelAviso();
    $pedido = publicadoHace(null, 1);

    event(new PedidoDevuelto($pedido->id_pedido, 'moto-uno', $conductor->id_conductor));
    event(new PedidoDevuelto($pedido->id_pedido, 'moto-uno', $conductor->id_conductor));

    $otro = repartidorDelAviso();
    envioDelAgente($this->cliente, 'PED-000100', ['estado' => 'TOMADO', 'id_conductor' => $otro->id_conductor, 'estado_cambiado_en' => now()]);
    ConductorEstado::where('id_conductor', $otro->id_conductor)->update([
        'estado' => 'OFFLINE', 'motivo_desconexion' => ConductorEstado::MOTIVO_INACTIVIDAD, 'ultima_desconexion' => now(),
    ]);
    event(new ConductorDesconectadoPorInactividad($otro->id_conductor));
    app(DetectorDeEventos::class)->detectar();

    expect(AgenteAviso::where('tipo', AgenteAviso::DEVUELTO_POR_REPARTIDOR)->count())->toBe(1)
        ->and(AgenteAviso::where('tipo', AgenteAviso::REPARTIDOR_DESCONECTADO)->count())->toBe(1);
});

it('investiga con las herramientas de eventos y deja el aviso para el despachador sin tocar el envío (E5-01)', function () {
    Queue::fake();
    repartidorDelAviso();
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();

    $recibidos = claudeGuionado(
        claudeResponde('tool_use', [pideHerramienta('ver_envio_operativo'), pideHerramienta('repartidores_cerca')]),
        claudeResponde('tool_use', [avisoRedactado()]),
        claudeResponde('end_turn', [dice('Listo.')]),
    );

    investigarAviso(AgenteAviso::sole());

    $aviso = AgenteAviso::sole();
    expect($aviso->estado)->toBe(AgenteAviso::ABIERTO)
        ->and($aviso->con_ia)->toBeTrue()
        ->and($aviso->resumen)->toContain('Juan Pérez a 0.6 km')
        ->and($aviso->opciones)->toBe(['Asignarlo a mano a Juan Pérez', 'Llamar al cliente'])
        ->and($aviso->proxima_revision)->not->toBeNull()
        ->and(Pedido::sole()->estado)->toBe('PUBLICADO')
        ->and(PedidoNota::count())->toBe(0);

    $resultados = json_decode($recibidos[1][2]['content'][1]['content'], true);
    expect($resultados['datos']['libres_en_linea'])->toBe(1)
        ->and($resultados['datos']['mas_cercanos'][0]['km_a_la_recogida'])->toBeFloat();

    $traza = AgenteEjecucion::sole();
    expect($traza->origen)->toBe(AgenteEjecucion::ORIGEN_EVENTO)
        ->and($traza->id_aviso)->toBe($aviso->id_aviso)
        ->and(AgenteEjecucion::gastoDeHoy())->toBe(0.0)
        ->and(AgenteEjecucion::gastoDeHoy(AgenteEjecucion::ORIGEN_EVENTO))->toBeGreaterThan(0.0);
});

it('un aviso que llega tarde se descarta sin llamar a Claude si el envío ya avanzó (fuera de orden)', function () {
    Queue::fake();
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();
    $conductor = repartidorDelAviso();
    Pedido::sole()->forceFill(['estado' => 'TOMADO', 'id_conductor' => $conductor->id_conductor])->save();
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');

    investigarAviso(AgenteAviso::sole());

    expect(AgenteAviso::sole()->estado)->toBe(AgenteAviso::DESCARTADO)
        ->and(AgenteAviso::sole()->cierre)->toBe('Ya lo tomó un repartidor.');
});

it('si la API falla se reintenta con espera y al tercer intento sale con texto fijo (errores del proveedor)', function () {
    Queue::fake();
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();
    test()->mock(ModeloAgente::class)->shouldReceive('responder')
        ->andThrow(new APIConnectionException(new PeticionPsr('POST', 'https://api.anthropic.com/v1/messages'), message: 'sin red'));

    investigarAviso(AgenteAviso::sole())->assertReleased(delay: 30);
    investigarAviso(AgenteAviso::sole())->assertReleased(delay: 120);
    expect(AgenteAviso::sole()->estado)->toBe(AgenteAviso::NUEVO);

    investigarAviso(AgenteAviso::sole())->assertNotReleased();

    $aviso = AgenteAviso::sole();
    expect($aviso->estado)->toBe(AgenteAviso::ABIERTO)
        ->and($aviso->con_ia)->toBeFalse()
        ->and($aviso->resumen)->toContain('PED-000060')
        ->and($aviso->opciones)->not->toBeEmpty();
});

it('pasado el tope del día el aviso sale igual con texto fijo y sin IA (E5-07)', function () {
    Queue::fake();
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS_TOPE_USD_DIA, '0.01');
    AgenteEjecucion::create(['origen' => 'evento', 'resultado' => 'respondio', 'costo_usd' => 0.02, 'tokens_salida' => 10]);
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');

    investigarAviso(AgenteAviso::sole());

    expect(AgenteAviso::sole()->estado)->toBe(AgenteAviso::ABIERTO)
        ->and(AgenteAviso::sole()->contexto['sin_ia'])->toBe('tope_del_dia');
});

it('el tope de WhatsApp no cuenta lo gastado en eventos ni al revés (E5-07)', function () {
    AgenteEjecucion::create(['origen' => 'whatsapp', 'resultado' => 'respondio', 'costo_usd' => 0.5]);
    AgenteEjecucion::create(['origen' => 'evento', 'resultado' => 'respondio', 'costo_usd' => 0.25]);

    expect(AgenteEjecucion::gastoDeHoy())->toBe(0.5)
        ->and(AgenteEjecucion::gastoDeHoy(AgenteEjecucion::ORIGEN_EVENTO))->toBe(0.25);
});

it('incidencias simultáneas: cada envío su aviso y su correlación; dos del mismo envío comparten correlación y no repiten la consulta', function () {
    Queue::fake();
    publicadoHace(null, 12, 'PED-000060');
    publicadoHace(null, 12, 'PED-000062');
    $conductor = repartidorDelAviso();
    $tercero = envioDelAgente($this->cliente, 'PED-000063', ['estado' => 'TOMADO', 'id_conductor' => $conductor->id_conductor, 'estado_cambiado_en' => now()->subMinutes(35)]);

    app(DetectorDeEventos::class)->detectar();
    expect(AgenteAviso::count())->toBe(3)
        ->and(AgenteAviso::distinct()->count('correlacion'))->toBe(3);

    ConductorMensaje::create(['id_conductor' => $conductor->id_conductor, 'id_pedido' => $tercero->id_pedido, 'texto' => 'No encuentro la dirección', 'origen' => ConductorMensaje::REPARTIDOR]);
    app(DetectorDeEventos::class)->detectar();
    $delTercero = AgenteAviso::where('id_pedido', $tercero->id_pedido)->get();
    expect($delTercero)->toHaveCount(2)
        ->and($delTercero->pluck('correlacion')->unique())->toHaveCount(1);

    claudeGuionado(claudeResponde('tool_use', [avisoRedactado()]), claudeResponde('end_turn', [dice('Listo.')]));
    investigarAviso($delTercero[0]);
    investigarAviso($delTercero[1]);

    expect($delTercero[0]->fresh()->con_ia)->toBeTrue()
        ->and($delTercero[1]->fresh()->contexto['sin_ia'])->toBe('agrupado');
});

it('el candado por envío hace esperar a un segundo trabajo (concurrencia)', function () {
    Queue::fake();
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();
    $aviso = AgenteAviso::sole();
    $candado = Cache::store(config('cache.default'))->lock('agente:'.$this->tenant->getTenantKey().':aviso-envio:'.$aviso->id_pedido, 60);
    $candado->get();
    test()->mock(ModeloAgente::class)->shouldNotReceive('responder');

    investigarAviso($aviso)->assertReleased(delay: InvestigarAvisoAgente::ESPERA_CANDADO);

    expect($aviso->fresh()->estado)->toBe(AgenteAviso::NUEVO);
    $candado->release();
});

it('el seguimiento cierra solo con evidencia, cuenta revisiones y pasa a una persona (E5-06)', function () {
    Queue::fake();
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();
    $aviso = AgenteAviso::sole();
    $aviso->update(['estado' => AgenteAviso::ABIERTO, 'proxima_revision' => now()->subMinute(), 'resumen' => 'Sin repartidor.']);

    app(AvisosAgente::class)->darSeguimiento();
    expect($aviso->fresh()->revisiones)->toBe(1)
        ->and($aviso->fresh()->estado)->toBe(AgenteAviso::ABIERTO);

    AgenteAviso::whereKey($aviso->id_aviso)->update(['proxima_revision' => now()->subMinute()]);
    app(AvisosAgente::class)->darSeguimiento();
    AgenteAviso::whereKey($aviso->id_aviso)->update(['proxima_revision' => now()->subMinute()]);
    app(AvisosAgente::class)->darSeguimiento();

    expect($aviso->fresh()->estado)->toBe(AgenteAviso::NECESITA_PERSONA)
        ->and($aviso->fresh()->revisiones)->toBe(3);
    Queue::assertPushed(InvestigarAvisoAgente::class, 2);

    $conductor = repartidorDelAviso();
    Pedido::sole()->forceFill(['estado' => 'TOMADO', 'id_conductor' => $conductor->id_conductor])->save();
    app(AvisosAgente::class)->darSeguimiento();

    expect($aviso->fresh()->estado)->toBe(AgenteAviso::RESUELTO)
        ->and($aviso->fresh()->cierre)->toBe('Ya lo tomó un repartidor.');
});

it('al pasar a una persona la IA deja el aviso final una sola vez', function () {
    Queue::fake();
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();
    $aviso = AgenteAviso::sole();
    $aviso->update(['estado' => AgenteAviso::NECESITA_PERSONA, 'revisiones' => 3, 'resumen' => 'Sin repartidor.']);
    $recibidos = claudeGuionado(claudeResponde('tool_use', [avisoRedactado()]), claudeResponde('end_turn', [dice('Listo.')]));

    investigarAviso($aviso, escalar: true);
    investigarAviso($aviso, escalar: true);

    expect($recibidos)->toHaveCount(2)
        ->and($aviso->fresh()->estado)->toBe(AgenteAviso::NECESITA_PERSONA)
        ->and($aviso->fresh()->contexto['escalado'])->toBeTrue()
        ->and($aviso->fresh()->proxima_revision)->toBeNull();
});

it('después de un reinicio vuelve a mandar a investigar lo que se quedó sin investigar', function () {
    Queue::fake();
    publicadoHace(null, 12);
    app(DetectorDeEventos::class)->detectar();
    AgenteAviso::query()->update(['updated_at' => now()->subMinutes(6)]);

    app(AvisosAgente::class)->darSeguimiento();

    Queue::assertPushed(InvestigarAvisoAgente::class, 2);
});

it('las herramientas de eventos nunca se ofrecen en la plática y las de la plática no en los eventos', function () {
    $registro = app(RegistroHerramientas::class);
    $platica = array_column($registro->definiciones(PoliticaAutonomia::conversacion()), 'name');
    $eventos = array_column($registro->definiciones(PoliticaAutonomia::eventos()), 'name');

    expect($eventos)->toBe(['dejar_aviso', 'repartidores_cerca', 'ver_envio_operativo', 'ver_repartidor'])
        ->and(array_intersect($platica, $eventos))->toBe([])
        ->and(array_column($registro->definiciones(PoliticaAutonomia::soloConsulta()), 'name'))->not->toContain('ver_repartidor');

    $sinAviso = usarHerramienta('dejar_aviso', ['que_pasa' => 'Algo pasa', 'que_revise' => '', 'opciones' => ['Llamar']], new ContextoAgente('moto-uno', null, null, null), PoliticaAutonomia::eventos());
    expect($sinAviso->resultado->errores[0]['codigo'])->toBe('SIN_AVISO');
});

it('el Panel lista los avisos abiertos primero y el despachador los marca como atendidos (E5-05)', function () {
    Queue::fake();
    $this->withHeader('Referer', 'http://localhost:5173')->withoutMiddleware(ValidateCsrfToken::class);
    $despachador = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);
    publicadoHace(null, 12);
    envioDelAgente($this->cliente, 'PED-000095', ['estado' => 'INCIDENCIA', 'estado_cambiado_en' => now()]);
    app(DetectorDeEventos::class)->detectar();

    $lista = $this->actingAs($despachador, 'usuario')->getJson('/api/v1/t/moto-uno/agente-avisos')->assertOk()->json();
    expect($lista['abiertos'])->toBe(2)
        ->and($lista['avisos'][0]['prioridad'])->toBe('media');

    $id = $lista['avisos'][0]['id_aviso'];
    $this->actingAs($despachador, 'usuario')->patchJson("/api/v1/t/moto-uno/agente-avisos/{$id}/atender")
        ->assertOk()->assertJsonPath('estado', 'atendido');
    $this->actingAs($despachador, 'usuario')->patchJson("/api/v1/t/moto-uno/agente-avisos/{$id}/atender")->assertStatus(422);

    $delEnvio = $this->actingAs($despachador, 'usuario')->getJson('/api/v1/t/moto-uno/agente-avisos?id_pedido='.Pedido::where('numero_pedido', 'PED-000095')->value('id_pedido'))->json('avisos');
    expect($delEnvio)->toHaveCount(1);
});

it('el administrador prende los avisos y ajusta tope y tiempos dentro de su rango (E5-06 y E5-07)', function () {
    $this->withHeader('Referer', 'http://localhost:5173')->withoutMiddleware(ValidateCsrfToken::class);
    ConfiguracionTenant::establecer(ConfiguracionTenant::AGENTE_EVENTOS, 'No');
    $admin = Usuario::create([
        'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'email' => 'ana@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);
    $tiempos = ConfiguracionTenant::AGENTE_EVENTOS_TIEMPOS_OMISION;

    $this->actingAs($admin, 'usuario')->putJson('/api/v1/t/moto-uno/configuracion/agente-eventos', ['agente_eventos' => 'Si'])->assertOk();
    $this->actingAs($admin, 'usuario')->putJson('/api/v1/t/moto-uno/configuracion/agente-eventos-ajustes', [
        'agente_eventos_tope_usd_dia' => 0.5, 'tiempos' => [...$tiempos, 'sin_repartidor' => 15],
    ])->assertOk()->assertJsonPath('agente_eventos_tiempos.sin_repartidor', 15);
    $this->actingAs($admin, 'usuario')->putJson('/api/v1/t/moto-uno/configuracion/agente-eventos-ajustes', [
        'agente_eventos_tope_usd_dia' => 0.5, 'tiempos' => [...$tiempos, 'revisiones_max' => 0],
    ])->assertStatus(422);

    expect(ConfiguracionTenant::agenteEventos())->toBeTrue()
        ->and(ConfiguracionTenant::agenteEventosTopeUsdDia())->toBe(0.5)
        ->and(ConfiguracionTenant::agenteEventosTiempos()['sin_repartidor'])->toBe(15);
});

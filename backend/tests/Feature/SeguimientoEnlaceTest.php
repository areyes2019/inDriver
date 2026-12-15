<?php

use App\Events\Tenant\EnvioActualizado;
use App\Events\Tenant\PosicionEnvioActualizada;
use App\Models\Tenant;
use App\Models\Tenant\Cliente;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConductorEstado;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoSeguimiento;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\PromocionUso;
use App\Models\Tenant\Usuario;
use App\Services\Seguimiento\PosicionSeguimiento;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;

/*
| spec tenant/043: enlace de seguimiento de los pedidos de WhatsApp. La ruta de Google es el
| ejemplo de su documentación de polilíneas: (38.5, -120.2) → (40.7, -120.95) → (43.252, -126.453).
*/

uses(RefreshDatabase::class);

const POLILINEA_DE_PRUEBA = '_p~iF~ps|U_ulLnnqC_mqNvxq`@';

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    config(['services.google_maps.key' => 'llave-de-prueba', 'app.frontend_url' => 'https://motopanda.mx']);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    Http::fake(['maps.googleapis.com/*' => Http::response([
        'status' => 'OK',
        'routes' => [['overview_polyline' => ['points' => POLILINEA_DE_PRUEBA], 'legs' => [['duration' => ['value' => 600]]]]],
    ])]);

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Moto Uno', 'razon_social' => 'Moto Uno SA de CV', 'slug' => 'moto-uno',
        'estado' => 'Activo', 'telefono' => '4613581090',
    ]);
    tenancy()->initialize($this->tenant);
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

function repartidorDePrueba(?array $posicion = ['lat' => 38.5, 'lng' => -120.2]): Conductor
{
    $usuario = Usuario::create([
        'nombre' => 'Juan', 'apellido_paterno' => 'Pérez', 'email' => 'juan'.uniqid().'@moto.mx', 'telefono' => '4617001122',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $conductor = Conductor::create([
        'id_usuario' => $usuario->id_usuario, 'numero_licencia' => 'LIC-'.$usuario->id_usuario,
        'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);
    ConductorEstado::create([
        'id_conductor' => $conductor->id_conductor, 'estado' => 'ONLINE', 'ultima_conexion' => now(), 'ultima_actualizacion' => now(),
        'ultima_latitud' => $posicion['lat'] ?? null, 'ultima_longitud' => $posicion['lng'] ?? null,
    ]);

    return $conductor;
}

function envioDeWhatsapp(string $origen = 'WHATSAPP', string $folio = 'PED-000012'): Pedido
{
    $cliente = Cliente::firstOrCreate(['telefono' => '4619998877'], ['nombre' => 'Abdias', 'estado' => 'Activo']);

    return Pedido::create([
        'numero_pedido' => $folio, 'estado' => 'PUBLICADO', 'origen' => $origen, 'id_cliente' => $cliente->id_cliente,
        'nombre_solicitante' => 'María', 'telefono_solicitante' => '4611234567',
        'direccion_recogida' => 'Hidalgo 10, Celaya', 'latitud_recogida' => 40.7, 'longitud_recogida' => -120.95,
        'direccion_entrega' => 'Morelos 20, Celaya', 'latitud_entrega' => 43.252, 'longitud_entrega' => -126.453,
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true,
        'modalidad_pago' => 'REMITENTE_PAGA_ENVIO', 'importe_envio' => 50, 'importe_cobro' => 0,
    ]);
}

function pasarA(Pedido $pedido, string $estado, ?Conductor $conductor = null): Pedido
{
    $pedido->forceFill(array_filter(['estado' => $estado, 'id_conductor' => $conductor?->id_conductor]))->save();

    return $pedido->refresh();
}

/** La petición sale sin la tenencia iniciada, como la de un navegador. */
function abrirEnlace(string $clave, string $metodo = 'getJson', string $sufijo = '')
{
    tenancy()->end();
    $respuesta = test()->{$metodo}("/api/v1/t/moto-uno/envio/{$clave}{$sufijo}");
    tenancy()->initialize(test()->tenant);

    return $respuesta;
}

it('crea el enlace al asignar repartidor, solo en pedidos de WhatsApp, y pide la ruta del tramo', function () {
    $conductor = repartidorDePrueba();
    $deWhatsapp = pasarA(envioDeWhatsapp(), 'TOMADO', $conductor);
    $delPanel = pasarA(envioDeWhatsapp('PANEL', 'PED-000013'), 'TOMADO', repartidorDePrueba());

    $seguimiento = PedidoSeguimiento::sole();

    expect($seguimiento->id_pedido)->toBe($deWhatsapp->id_pedido)
        ->and(strlen($seguimiento->clave))->toBe(24)
        ->and($seguimiento->clave)->not->toContain('PED-000012')
        ->and($seguimiento->tramo)->toBe(PedidoSeguimiento::TRAMO_RECOGIDA)
        ->and($seguimiento->ruta_puntos)->toHaveCount(3)
        ->and($seguimiento->ruta_segundos)->toBe(600)
        ->and(PedidoSeguimiento::where('id_pedido', $delPanel->id_pedido)->exists())->toBeFalse();
});

it('pide una sola ruta por tramo, la comparte con todos, y una más al pasar al regreso', function () {
    $pedido = pasarA(envioDeWhatsapp(), 'TOMADO', repartidorDePrueba());
    pasarA($pedido, 'ARRIBADO');
    $clave = PedidoSeguimiento::sole()->clave;

    foreach (range(1, 10) as $ignorar) {
        abrirEnlace($clave)->assertOk();
    }

    Http::assertSentCount(1);

    pasarA($pedido, 'EN_CAMINO');
    pasarA($pedido, 'ARRIBADO_A_ENTREGA');
    pasarA($pedido, 'EN_REGRESO');

    Http::assertSentCount(3);
    expect(PedidoSeguimiento::sole()->tramo)->toBe(PedidoSeguimiento::TRAMO_REGRESO);
});

it('muestra repartidor, posición, ruta y tiempo mientras el envío está activo', function () {
    $pedido = pasarA(envioDeWhatsapp(), 'TOMADO', repartidorDePrueba());

    abrirEnlace(PedidoSeguimiento::sole()->clave)
        ->assertOk()
        ->assertJsonPath('numero', 'PED-000012')
        ->assertJsonPath('terminado', false)
        ->assertJsonPath('flotilla.nombre', 'Moto Uno')
        ->assertJsonPath('repartidor.nombre', 'Juan Pérez')
        ->assertJsonPath('repartidor.telefono', '4617001122')
        ->assertJsonPath('posicion', ['lat' => 38.5, 'lng' => -120.2])
        ->assertJsonPath('tramo', PedidoSeguimiento::TRAMO_RECOGIDA)
        ->assertJsonPath('ruta.segundos', 600)
        ->assertJsonMissingPath('cliente');
});

it('en el regreso muestra la ruta por calles sin tiempo y conserva el contacto', function () {
    $pedido = pasarA(envioDeWhatsapp(), 'TOMADO', repartidorDePrueba());
    pasarA($pedido, 'EN_CAMINO');
    pasarA($pedido, 'EN_REGRESO');

    abrirEnlace(PedidoSeguimiento::sole()->clave)
        ->assertOk()
        ->assertJsonPath('tramo', PedidoSeguimiento::TRAMO_REGRESO)
        ->assertJsonPath('ruta.segundos', null)
        ->assertJsonCount(3, 'ruta.puntos')
        ->assertJsonPath('repartidor.telefono', '4617001122');
});

it('al terminar solo muestra el estado, y a los 30 minutos responde igual que una clave inventada', function () {
    $pedido = pasarA(envioDeWhatsapp(), 'TOMADO', repartidorDePrueba());
    pasarA($pedido, 'ENTREGADO');
    $clave = PedidoSeguimiento::sole()->clave;

    abrirEnlace($clave)
        ->assertOk()
        ->assertJsonPath('estado', 'ENTREGADO')
        ->assertJsonPath('terminado', true)
        ->assertJsonPath('repartidor', null)
        ->assertJsonPath('posicion', null)
        ->assertJsonPath('recogida', null)
        ->assertJsonPath('ruta', null);

    $this->travel(31)->minutes();

    $vencido = abrirEnlace($clave)->assertNotFound();
    $inventado = abrirEnlace(str_repeat('x', 24))->assertNotFound();

    expect($vencido->json())->toBe($inventado->json())
        ->and($vencido->json('message'))->toBe('Este seguimiento ya no está disponible.');
});

it('recalcula solo si la moto se desvió, una vez cada 30 segundos y hasta veinte veces', function () {
    $conductor = repartidorDePrueba();
    $pedido = pasarA(envioDeWhatsapp(), 'TOMADO', $conductor);
    $clave = PedidoSeguimiento::sole()->clave;
    $this->travel(2)->minutes();

    // Sobre la ruta: no se pide otra.
    abrirEnlace($clave, 'postJson', '/recalcular')->assertOk()->assertJsonPath('recalculada', false);

    // Lejos de la ruta: sí, pero no dos veces en menos de 30 segundos.
    $conductor->estadoActual->update(['ultima_latitud' => 20.52, 'ultima_longitud' => -100.81]);
    abrirEnlace($clave, 'postJson', '/recalcular')->assertJsonPath('recalculada', true);
    $this->travel(20)->seconds();
    abrirEnlace($clave, 'postJson', '/recalcular')->assertJsonPath('recalculada', false);

    PedidoSeguimiento::sole()->update(['recalculos' => 20]);
    $this->travel(1)->minutes();
    abrirEnlace($clave, 'postJson', '/recalcular')->assertJsonPath('recalculada', false);

    Http::assertSentCount(2);
});

it('"Avísale a quien recibe" abre su chat con el mensaje ya escrito', function () {
    pasarA(envioDeWhatsapp(), 'TOMADO', repartidorDePrueba());
    $clave = PedidoSeguimiento::sole()->clave;

    $destino = abrirEnlace($clave, 'get', '/avisar')->assertRedirect()->headers->get('Location');

    expect($destino)->toStartWith('https://wa.me/524611234567?text=')
        ->and(rawurldecode(substr($destino, strpos($destino, '=') + 1)))
        ->toBe("Hola, te mandé un envío con Moto Uno, folio PED-000012. Lo lleva Juan. Puedes seguirlo aquí: https://motopanda.mx/envio/moto-uno/{$clave}");
});

it('reenvía la posición a la página solo con enlace activo y sin repetir', function () {
    Event::fake([PosicionEnvioActualizada::class]);
    $conductor = repartidorDePrueba();
    $libre = repartidorDePrueba();
    $pedido = pasarA(envioDeWhatsapp(), 'TOMADO', $conductor);
    $reenvio = app(PosicionSeguimiento::class);

    $reenvio->reenviar('moto-uno', $conductor->id_conductor, 20.52, -100.81);
    $reenvio->reenviar('moto-uno', $conductor->id_conductor, 20.52, -100.81);
    $reenvio->reenviar('moto-uno', $libre->id_conductor, 20.52, -100.81);

    Event::assertDispatchedTimes(PosicionEnvioActualizada::class, 1);
    Event::assertDispatched(PosicionEnvioActualizada::class, fn ($e) => $e->broadcastOn()[0]->name === 'envio.moto-uno.'.PedidoSeguimiento::sole()->clave);

    // Al terminar, la caché se borra y ya no se reenvía nada.
    pasarA($pedido, 'ENTREGADO');
    $this->travel(5)->seconds();
    $reenvio->reenviar('moto-uno', $conductor->id_conductor, 20.53, -100.82);

    Event::assertDispatchedTimes(PosicionEnvioActualizada::class, 1);
});

it('avisa a la página abierta cuando el envío cambia de estado', function () {
    Event::fake([EnvioActualizado::class]);
    $pedido = pasarA(envioDeWhatsapp(), 'TOMADO', repartidorDePrueba());
    pasarA($pedido, 'EN_CAMINO');

    Event::assertDispatched(EnvioActualizado::class);
});

it('con envío gratis muestra el código de la promoción y ningún precio (spec 044, RN-09a)', function () {
    $sinPromo = pasarA(envioDeWhatsapp(folio: 'PED-000013'), 'TOMADO', repartidorDePrueba());
    $pedido = envioDeWhatsapp();
    $promocion = Promocion::create([
        'nombre' => 'Lanzamiento', 'codigo' => 'PANDA04', 'envios_por_cliente' => 3, 'tope_envios' => 50,
        'fecha_inicio' => now()->toDateString(), 'fecha_fin' => now()->toDateString(), 'estado' => 'ACTIVA',
    ]);
    PromocionUso::create([
        'id_promocion' => $promocion->id_promocion, 'id_pedido' => $pedido->id_pedido,
        'telefono' => '+524619998877', 'importe_normal' => 50, 'estado' => 'APARTADO',
    ]);
    pasarA($pedido, 'TOMADO', Conductor::first());

    abrirEnlace(PedidoSeguimiento::where('id_pedido', $pedido->id_pedido)->value('clave'))
        ->assertOk()
        ->assertJsonPath('promocion_codigo', 'PANDA04')
        ->assertJsonMissingPath('importe_envio');
    abrirEnlace(PedidoSeguimiento::where('id_pedido', $sinPromo->id_pedido)->value('clave'))
        ->assertJsonPath('promocion_codigo', null);
});

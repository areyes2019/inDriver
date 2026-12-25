<?php

use App\Events\Tenant\NotaPedidoAgregada;
use App\Models\Tenant;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoNota;
use App\Models\Tenant\Usuario;
use App\Services\PedidoNotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

// spec tenant/050, §5.10 (etapa 07, defecto 1): la misma nota del cliente no se repite si el bot o el
// agente la vuelven a dejar al reintentarse el mensaje; lo que escriben a propósito el despachador y
// el repartidor se guarda siempre.

beforeEach(function () {
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    $this->tenant = Tenant::create(['nombre_comercial' => 'Moto Uno', 'razon_social' => 'Moto Uno SA de CV', 'slug' => 'moto-uno']);
    tenancy()->initialize($this->tenant);
    Event::fake([NotaPedidoAgregada::class]);

    $repartidor = Usuario::create([
        'nombre' => 'Beto', 'apellido_paterno' => 'Ruiz', 'email' => 'beto@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);
    $this->conductor = Conductor::create([
        'id_usuario' => $repartidor->id_usuario, 'numero_licencia' => 'LIC-1', 'estado' => 'ACTIVO', 'disponibilidad' => 'DISPONIBLE',
    ]);
    $this->admin = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@motouno.com',
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);

    $this->pedido = notaServicioPedido('PED-000047', $this->conductor->id_conductor);
    $this->notas = app(PedidoNotaService::class);
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

function notaServicioPedido(string $folio, ?int $idConductor = null): Pedido
{
    return Pedido::create([
        'numero_pedido' => $folio, 'nombre_solicitante' => 'Abdias', 'telefono_solicitante' => '4613581090',
        'direccion_recogida' => 'Sayer, Av. Tecnológico 52', 'latitud_recogida' => 20.54, 'longitud_recogida' => -100.82,
        'direccion_entrega' => 'Arce 200, Arboledas', 'latitud_entrega' => 20.53, 'longitud_entrega' => -100.81,
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true, 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 50, 'estado' => 'TOMADO', 'id_conductor' => $idConductor,
    ]);
}

it('la misma nota del cliente dentro del intervalo devuelve la primera, no crea otra ni avisa otra vez al repartidor', function () {
    $primera = $this->notas->agregar($this->pedido, 'Que toque el timbre fuerte', PedidoNota::CLIENTE);

    $this->travel(PedidoNotaService::MINUTOS_SIN_REPETIR - 1)->minutes();
    $segunda = $this->notas->agregar($this->pedido, "  Que toque el timbre fuerte \n", PedidoNota::CLIENTE);

    expect($segunda->id_nota)->toBe($primera->id_nota)
        ->and(PedidoNota::where('id_pedido', $this->pedido->id_pedido)->count())->toBe(1);
    Event::assertDispatchedTimes(NotaPedidoAgregada::class, 1);
    Event::assertDispatched(NotaPedidoAgregada::class, fn (NotaPedidoAgregada $e) => $e->idConductor === $this->conductor->id_conductor
        && $e->idNota === $primera->id_nota);
});

it('pasado el intervalo la misma nota del cliente sí se crea y avisa', function () {
    $this->notas->agregar($this->pedido, 'Que toque el timbre fuerte', PedidoNota::CLIENTE);

    $this->travel(PedidoNotaService::MINUTOS_SIN_REPETIR + 1)->minutes();
    $this->notas->agregar($this->pedido, 'Que toque el timbre fuerte', PedidoNota::CLIENTE);

    expect(PedidoNota::where('id_pedido', $this->pedido->id_pedido)->count())->toBe(2);
    Event::assertDispatchedTimes(NotaPedidoAgregada::class, 2);
});

it('otro texto u otro envío sí crean su nota aunque sea dentro del intervalo', function () {
    $otroPedido = notaServicioPedido('PED-000048', $this->conductor->id_conductor);

    $this->notas->agregar($this->pedido, 'Que toque el timbre fuerte', PedidoNota::CLIENTE);
    $this->notas->agregar($this->pedido, 'Que toque el timbre fuerte, por favor', PedidoNota::CLIENTE);
    $this->notas->agregar($otroPedido, 'Que toque el timbre fuerte', PedidoNota::CLIENTE);

    expect(PedidoNota::where('id_pedido', $this->pedido->id_pedido)->count())->toBe(2)
        ->and(PedidoNota::where('id_pedido', $otroPedido->id_pedido)->count())->toBe(1);
    Event::assertDispatchedTimes(NotaPedidoAgregada::class, 3);
});

it('lo que escriben a propósito el despachador en el Panel y el repartidor en la app se guarda aunque se repita', function () {
    $this->notas->agregar($this->pedido, '¿Ya llegaste?', PedidoNota::DESPACHADOR, $this->admin->id_usuario);
    $this->notas->agregar($this->pedido, '¿Ya llegaste?', PedidoNota::DESPACHADOR, $this->admin->id_usuario);
    $this->notas->agregar($this->pedido, 'Ya llegué', PedidoNota::REPARTIDOR);
    $this->notas->agregar($this->pedido, 'Ya llegué', PedidoNota::REPARTIDOR);
    // La misma frase con otro origen tampoco cuenta como repetida.
    $this->notas->agregar($this->pedido, 'Ya llegué', PedidoNota::CLIENTE);

    expect(PedidoNota::where('origen', PedidoNota::DESPACHADOR)->count())->toBe(2)
        ->and(PedidoNota::where('origen', PedidoNota::REPARTIDOR)->count())->toBe(2)
        ->and(PedidoNota::where('origen', PedidoNota::CLIENTE)->count())->toBe(1);
    Event::assertDispatchedTimes(NotaPedidoAgregada::class, 5);
});

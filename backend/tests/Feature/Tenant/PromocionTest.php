<?php

use App\Http\Resources\Tenant\Conductor\PedidoOfertaResource;
use App\Http\Resources\Tenant\Conductor\PedidoResource as ConductorPedidoResource;
use App\Models\AdminCentral;
use App\Models\Tenant;
use App\Models\Tenant\ComisionConductor;
use App\Models\Tenant\Conductor;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\PedidoOferta;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\PromocionPago;
use App\Models\Tenant\PromocionUso;
use App\Models\Tenant\Usuario;
use App\Models\Tenant\VentaViajeConductor;
use App\Services\PedidoEstadoService;
use App\Services\Promociones\PromocionNoDisponible;
use App\Services\Promociones\PromocionService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * spec tenant/044 — promociones de envío gratis: topes, ciclo del pedido, app del repartidor,
 * reporte, pagos, interruptor central y aislamiento. El canal WhatsApp se prueba en
 * `WhatsappAsistenteTest`.
 */
uses(RefreshDatabase::class);

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

/** Flotilla con promociones habilitadas y su AdminCliente. La tenencia queda iniciada. */
function promoFlotilla(string $slug = 'promo-express', bool $habilitada = true, string $modalidad = 'Prepago'): Usuario
{
    $tenant = Tenant::create([
        'nombre_comercial' => 'Promo Express '.$slug,
        'razon_social' => 'Promo Express SA de CV',
        'slug' => $slug,
    ]);
    tenancy()->initialize($tenant);

    ConfiguracionTenant::establecer(ConfiguracionTenant::MODALIDAD, $modalidad);
    ConfiguracionTenant::establecer(ConfiguracionTenant::COMISION_PORCENTAJE, '20');
    ConfiguracionTenant::establecer(ConfiguracionTenant::PROMOCIONES, $habilitada ? 'Si' : 'No');

    return Usuario::create([
        'nombre' => 'Ana', 'apellido_paterno' => 'Ruiz', 'email' => "ana@{$slug}.com",
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);
}

function promoCrear(array $cambios = []): Promocion
{
    return Promocion::create(array_merge([
        'nombre' => 'Lanzamiento',
        'codigo' => 'PANDA04',
        'envios_por_cliente' => 3,
        'tope_envios' => 50,
        'fecha_inicio' => now()->subDay()->toDateString(),
        'fecha_fin' => now()->addMonth()->toDateString(),
        'estado' => Promocion::ACTIVA,
    ], $cambios));
}

function promoConductor(string $nombre): Conductor
{
    $usuario = Usuario::create([
        'nombre' => $nombre, 'apellido_paterno' => 'Lara', 'email' => strtolower($nombre).'@promo.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Conductor', 'estado' => 'Activo',
    ]);

    return Conductor::create([
        'id_usuario' => $usuario->id_usuario,
        'numero_licencia' => 'LIC-'.$usuario->id_usuario,
        'estado' => 'ACTIVO',
        'disponibilidad' => 'DISPONIBLE',
    ]);
}

function promoPedido(array $cambios = []): Pedido
{
    return Pedido::create(array_merge([
        'numero_pedido' => 'PED-'.random_int(100000, 999999),
        'nombre_solicitante' => 'Mario',
        'telefono_solicitante' => '5511223344',
        'direccion_recogida' => 'Av. Reforma 100', 'latitud_recogida' => 19.43, 'longitud_recogida' => -99.13,
        'direccion_entrega' => 'Av. Insurgentes 200', 'latitud_entrega' => 19.42, 'longitud_entrega' => -99.16,
        'fecha_servicio' => now()->toDateString(), 'lo_antes_posible' => true, 'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO',
        'importe_envio' => 45, 'estado' => 'ARRIBADO_A_ENTREGA',
    ], $cambios));
}

/** Pedido con su envío gratis apartado, como lo deja `confirmar()` del bot. */
function promoApartado(Promocion $promocion, string $telefono = '+524611111111', array $cambios = []): Pedido
{
    return DB::transaction(function () use ($promocion, $telefono, $cambios) {
        $pedido = promoPedido($cambios);
        app(PromocionService::class)->apartar($promocion->id_promocion, $pedido, $telefono);

        return $pedido;
    });
}

function promoTransicionar(Pedido $pedido, string $estado): Pedido
{
    app(PedidoEstadoService::class)->transicionar($pedido, $estado);
    $pedido->save();

    return $pedido;
}

function promoUso(Pedido $pedido): PromocionUso
{
    return PromocionUso::where('id_pedido', $pedido->id_pedido)->sole();
}

it('reconoce el código escrito de varias formas y no adivina uno mal escrito', function () {
    promoFlotilla();
    $promocion = promoCrear();
    $servicio = app(PromocionService::class);

    expect($servicio->buscarEnTexto('Panda 04')?->codigo)->toBe('PANDA04')
        ->and($servicio->buscarEnTexto('panda-04')?->codigo)->toBe('PANDA04')
        ->and($servicio->buscarEnTexto('Hola, mi código es panda04 😀')?->codigo)->toBe('PANDA04')
        ->and($servicio->buscarEnTexto('pandda04'))->toBeNull()
        ->and($servicio->buscarEnTexto('panda4'))->toBeNull()
        ->and($servicio->mencionaCodigo('Tengo el cupón pandda04'))->toBeTrue()
        ->and($servicio->mencionaCodigo('mi código'))->toBeTrue()
        ->and($servicio->mencionaCodigo('¿Tienen alguna promo para hoy en la tarde?'))->toBeFalse()
        ->and($servicio->quitarDelTexto('Tengo el código Panda-04, quiero mandar un pastel', $promocion))
        ->toBe('Tengo el código  , quiero mandar un pastel');
});

it('un teléfono usa sus 3 envíos gratis y el cuarto ya no se aparta', function () {
    promoFlotilla();
    $promocion = promoCrear();

    promoApartado($promocion);
    promoApartado($promocion);
    promoApartado($promocion);

    expect(fn () => promoApartado($promocion))->toThrow(PromocionNoDisponible::class)
        ->and(Pedido::count())->toBe(3)
        ->and(app(PromocionService::class)->restantesDe($promocion, '+524611111111'))->toBe(0)
        // Otro teléfono sí.
        ->and(promoApartado($promocion, '+524612222222'))->toBeInstanceOf(Pedido::class);
});

it('con el tope total lleno el siguiente envío ya no es gratis y la promoción se ve terminada', function () {
    promoFlotilla();
    $promocion = promoCrear(['tope_envios' => 2]);

    promoApartado($promocion, '+524611111111');
    promoApartado($promocion, '+524612222222');

    expect(fn () => promoApartado($promocion, '+524613333333'))->toThrow(PromocionNoDisponible::class)
        ->and(app(PromocionService::class)->estadoDe($promocion))->toBe(PromocionService::ESTADO_TERMINADA)
        ->and(app(PromocionService::class)->promocionPara('+524613333333'))->toBeNull();
});

it('cuando queda un solo envío, la segunda confirmación vuelve a contar y no lo obtiene', function () {
    promoFlotilla();
    $promocion = promoCrear(['tope_envios' => 1]);

    // Las dos vieron la promoción disponible antes de confirmar.
    expect(app(PromocionService::class)->usable($promocion))->toBeTrue();

    promoApartado($promocion, '+524611111111');

    expect(fn () => promoApartado($promocion, '+524612222222'))->toThrow(PromocionNoDisponible::class)
        ->and(PromocionUso::count())->toBe(1);
});

it('cancelar o terminar en incidencia libera el envío gratis; entregar y devolver lo confirman una sola vez', function () {
    promoFlotilla();
    $promocion = promoCrear(['tope_envios' => 4]);
    $beto = promoConductor('Beto');

    $cancelado = promoApartado($promocion, '+524611111111', ['estado' => 'PUBLICADO']);
    $incidencia = promoApartado($promocion, '+524612222222', ['id_conductor' => $beto->id_conductor]);
    $entregado = promoApartado($promocion, '+524613333333', ['id_conductor' => $beto->id_conductor]);
    $devuelto = promoApartado($promocion, '+524614444444', [
        'id_conductor' => $beto->id_conductor, 'estado' => 'EN_REGRESO',
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS', 'importe_cobro' => 300, 'tarifa_regreso' => 13.5,
    ]);

    promoTransicionar($cancelado, 'CANCELADO');
    promoTransicionar($incidencia, 'INCIDENCIA');
    promoTransicionar($entregado, 'ENTREGADO');
    promoTransicionar($devuelto, 'DEVUELTO');
    // Un `saved()` repetido no cambia nada.
    $entregado->save();

    expect(promoUso($cancelado)->estado)->toBe(PromocionUso::LIBERADO)
        ->and(promoUso($incidencia)->estado)->toBe(PromocionUso::LIBERADO)
        ->and(promoUso($entregado)->estado)->toBe(PromocionUso::CONFIRMADO)
        ->and(promoUso($entregado)->id_conductor)->toBe($beto->id_conductor)
        ->and(promoUso($devuelto)->estado)->toBe(PromocionUso::CONFIRMADO)
        // Los liberados vuelven al tope y al cliente.
        ->and(app(PromocionService::class)->vigentes($promocion))->toBe(2)
        ->and(app(PromocionService::class)->restantesDe($promocion, '+524611111111'))->toBe(3);
});

it('una promoción pausada o vencida no se aparta, pero un envío apartado antes se respeta', function () {
    promoFlotilla();
    $beto = promoConductor('Beto');
    $promocion = promoCrear();
    $apartado = promoApartado($promocion, '+524611111111', ['id_conductor' => $beto->id_conductor]);

    $promocion->update(['estado' => Promocion::PAUSADA]);
    expect(fn () => promoApartado($promocion, '+524612222222'))->toThrow(PromocionNoDisponible::class);

    $promocion->update(['estado' => Promocion::ACTIVA, 'fecha_fin' => now()->subDay()->toDateString()]);
    expect(fn () => promoApartado($promocion, '+524612222222'))->toThrow(PromocionNoDisponible::class)
        ->and(app(PromocionService::class)->estadoDe($promocion))->toBe(PromocionService::ESTADO_TERMINADA);

    promoTransicionar($apartado, 'ENTREGADO');

    expect(promoUso($apartado)->estado)->toBe(PromocionUso::CONFIRMADO);
});

it('el repartidor ve +$45 en la oferta, cobra $0 al tomarlo y su viaje prepagado se descuenta como siempre', function () {
    promoFlotilla();
    $beto = promoConductor('Beto');
    VentaViajeConductor::create([
        'id_conductor' => $beto->id_conductor, 'cantidad_viajes' => 5, 'monto_pagado' => 100,
        'id_usuario' => Usuario::where('rol', 'AdminCliente')->value('id_usuario'), 'fecha_venta' => now(),
    ]);
    $promocion = promoCrear();
    $pedido = promoApartado($promocion, '+524611111111', ['estado' => 'PUBLICADO']);

    $oferta = PedidoOferta::create([
        'id_pedido' => $pedido->id_pedido, 'id_conductor' => $beto->id_conductor, 'estado' => 'PENDIENTE',
        'ofrecida_en' => now(), 'expira_en' => now()->addSeconds(45),
    ]);
    $enOferta = (new PedidoOfertaResource($oferta->load('pedido')))->resolve();

    $pedido->update(['estado' => 'ARRIBADO_A_ENTREGA', 'id_conductor' => $beto->id_conductor]);
    $tomado = (new ConductorPedidoResource($pedido->fresh()))->resolve();

    promoTransicionar($pedido->fresh(), 'ENTREGADO');

    expect((string) $enOferta['importe_envio'])->toBe('45.00')
        ->and($enOferta['promocion'])->toBe(['codigo' => 'PANDA04', 'importe_normal' => '45.00'])
        ->and($tomado['importe_envio'])->toBe('0.00')
        ->and($tomado['promocion']['codigo'])->toBe('PANDA04')
        // La tarifa en la base no cambia.
        ->and((float) $pedido->fresh()->importe_envio)->toBe(45.0)
        ->and((bool) $pedido->fresh()->prepago_descontado)->toBeTrue();
});

it('en modalidad Comisión la comisión se calcula sobre la tarifa normal', function () {
    promoFlotilla(modalidad: 'Comision');
    $beto = promoConductor('Beto');
    $pedido = promoApartado(promoCrear(), '+524611111111', ['id_conductor' => $beto->id_conductor]);

    promoTransicionar($pedido, 'ENTREGADO');

    $comision = ComisionConductor::where('id_pedido', $pedido->id_pedido)->sole();

    expect((float) $comision->importe_envio)->toBe(45.0)
        ->and((float) $comision->importe_comision)->toBe(9.0);
});

it('en contra entrega el repartidor cobra solo el producto y la tarifa de regreso sigue sobre la tarifa normal', function () {
    promoFlotilla();
    $beto = promoConductor('Beto');
    $pedido = promoApartado(promoCrear(), '+524611111111', [
        'id_conductor' => $beto->id_conductor, 'estado' => 'ARRIBADO_A_ENTREGA',
        'modalidad_pago' => 'RECEPTOR_PAGA_ENVIO_PRODUCTOS', 'importe_cobro' => 300,
    ]);

    promoTransicionar($pedido, 'EN_REGRESO');
    $enRegreso = (new ConductorPedidoResource($pedido->fresh()))->resolve();

    expect($enRegreso['importe_envio'])->toBe('0.00')
        ->and((string) $enRegreso['importe_cobro'])->toBe('300.00')
        // 30% de 45.
        ->and((float) $enRegreso['tarifa_regreso'])->toBe(13.5);
});

it('reporta por repartidor lo generado: A 20, B 20 y C 10 envíos de $45', function () {
    $admin = promoFlotilla();
    $promocion = promoCrear();
    $repartidores = ['A' => promoConductor('Alma'), 'B' => promoConductor('Bruno'), 'C' => promoConductor('Ceci')];
    $reparto = ['A' => 20, 'B' => 20, 'C' => 10];
    $cliente = 0;

    foreach ($reparto as $letra => $envios) {
        for ($i = 0; $i < $envios; $i++) {
            $cliente++;
            $pedido = promoApartado($promocion, '+52461'.str_pad((string) $cliente, 7, '0', STR_PAD_LEFT), [
                'id_conductor' => $repartidores[$letra]->id_conductor,
            ]);
            promoTransicionar($pedido, 'ENTREGADO');
        }
    }

    $reporte = $this->actingAs($admin, 'usuario')
        ->getJson("/api/v1/t/promo-express/promociones/{$promocion->id_promocion}")
        ->assertOk()
        ->json('data');

    $porNombre = collect($reporte['reporte']['conductores'])->keyBy('nombre');

    expect($porNombre['Alma Lara']['generado'])->toEqual(900)
        ->and($porNombre['Alma Lara']['envios'])->toBe(20)
        ->and($porNombre['Bruno Lara']['generado'])->toEqual(900)
        ->and($porNombre['Ceci Lara']['generado'])->toEqual(450)
        ->and($reporte['generado'])->toEqual(2250)
        ->and($reporte['usados'])->toBe(50)
        ->and($reporte['disponibles'])->toBe(0)
        ->and($reporte['estado_visible'])->toBe(PromocionService::ESTADO_TERMINADA);
});

it('registrar un pago baja lo pendiente y no deja pagar cero ni de más', function () {
    $admin = promoFlotilla();
    $promocion = promoCrear();
    $beto = promoConductor('Beto');
    promoTransicionar(promoApartado($promocion, '+524611111111', ['id_conductor' => $beto->id_conductor]), 'ENTREGADO');
    promoTransicionar(promoApartado($promocion, '+524612222222', ['id_conductor' => $beto->id_conductor]), 'ENTREGADO');
    $ruta = "/api/v1/t/promo-express/promociones/{$promocion->id_promocion}/conductores/{$beto->id_conductor}";

    $this->actingAs($admin, 'usuario')->postJson("{$ruta}/pagos", ['monto' => 50, 'nota' => 'Efectivo'])
        ->assertCreated()
        ->assertJsonPath('data.cuenta.pendiente', 40);

    $this->actingAs($admin, 'usuario')->postJson("{$ruta}/pagos", ['monto' => 40.01])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('monto');
    $this->actingAs($admin, 'usuario')->postJson("{$ruta}/pagos", ['monto' => 0])
        ->assertUnprocessable();

    $detalle = $this->actingAs($admin, 'usuario')->getJson($ruta)->assertOk()->json('data');

    expect(PromocionPago::count())->toBe(1)
        ->and($detalle['cuenta'])->toEqual(['envios' => 2, 'generado' => 90, 'pagado' => 50, 'pendiente' => 40])
        ->and($detalle['envios'])->toHaveCount(2)
        ->and($detalle['pagos'][0]['nota'])->toBe('Efectivo');
});

it('crea la promoción con el código normalizado y, con usos, ya no deja cambiar el código ni bajar el tope', function () {
    $admin = promoFlotilla();

    $creada = $this->actingAs($admin, 'usuario')->postJson('/api/v1/t/promo-express/promociones', [
        'nombre' => 'Lanzamiento', 'codigo' => 'Panda 04', 'envios_por_cliente' => 3, 'tope_envios' => 50,
        'fecha_inicio' => now()->toDateString(), 'fecha_fin' => now()->addMonth()->toDateString(),
    ])->assertCreated()->json('data');

    expect($creada['codigo'])->toBe('PANDA04')->and($creada['estado_visible'])->toBe('ACTIVA');

    $this->actingAs($admin, 'usuario')->postJson('/api/v1/t/promo-express/promociones', [
        'nombre' => 'Solo números', 'codigo' => '2024', 'envios_por_cliente' => 1, 'tope_envios' => 5,
        'fecha_inicio' => now()->toDateString(), 'fecha_fin' => now()->toDateString(),
    ])->assertUnprocessable()->assertJsonValidationErrors('codigo');

    $promocion = Promocion::findOrFail($creada['id_promocion']);
    promoApartado($promocion, '+524611111111');
    promoApartado($promocion, '+524612222222');
    $base = ['nombre' => 'Lanzamiento 2', 'codigo' => 'PANDA04', 'envios_por_cliente' => 3, 'tope_envios' => 60,
        'fecha_inicio' => now()->toDateString(), 'fecha_fin' => now()->addMonths(2)->toDateString()];
    $ruta = "/api/v1/t/promo-express/promociones/{$promocion->id_promocion}";

    $this->actingAs($admin, 'usuario')->putJson($ruta, [...$base, 'codigo' => 'PANDA05'])->assertUnprocessable();
    $this->actingAs($admin, 'usuario')->putJson($ruta, [...$base, 'tope_envios' => 1])->assertUnprocessable()->assertJsonValidationErrors('tope_envios');
    $this->actingAs($admin, 'usuario')->putJson($ruta, $base)->assertOk()->assertJsonPath('data.tope_envios', 60);
    $this->actingAs($admin, 'usuario')->patchJson("{$ruta}/estado")->assertOk()->assertJsonPath('data.estado_visible', 'PAUSADA');
});

it('sin habilitar, el Panel responde 403 y ningún envío sale gratis; Moto Panda la habilita desde el central', function () {
    $admin = promoFlotilla(habilitada: false);
    $promocion = promoCrear();

    $this->actingAs($admin, 'usuario')->getJson('/api/v1/t/promo-express/promociones')->assertForbidden();
    expect(app(PromocionService::class)->promocionPara('+524611111111'))->toBeNull()
        ->and(fn () => promoApartado($promocion))->toThrow(PromocionNoDisponible::class);

    $tenant = tenant();
    tenancy()->end();

    $central = AdminCentral::create([
        'nombre' => 'Moto', 'apellido_paterno' => 'Panda', 'email' => 'central@motopanda.mx',
        'password' => bcrypt('Password123!'), 'estado' => 'Activo',
    ]);

    $this->actingAs($central, 'admin')
        ->patchJson("/api/v1/admin/tenants/{$tenant->id_tenant}/promociones", ['habilitado' => true])
        ->assertOk();
    $this->actingAs($central, 'admin')
        ->getJson("/api/v1/admin/tenants/{$tenant->id_tenant}")
        ->assertJsonPath('promociones_habilitadas', true);

    tenancy()->initialize($tenant);
    expect(ConfiguracionTenant::promocionesHabilitadas())->toBeTrue();
});

it('el código de una flotilla no existe en otra', function () {
    promoFlotilla('flotilla-uno');
    promoCrear();
    tenancy()->end();

    promoFlotilla('flotilla-dos');

    expect(app(PromocionService::class)->buscarEnTexto('PANDA04'))->toBeNull();
});

it('el Panel recibe la promoción del envío para la etiqueta y el desglose', function () {
    $admin = promoFlotilla();
    $conPromo = promoApartado(promoCrear(), '+524611111111', ['estado' => 'PUBLICADO']);
    promoPedido(['estado' => 'PUBLICADO']);

    $enTurno = collect($this->actingAs($admin, 'usuario')
        ->getJson('/api/v1/t/promo-express/pedidos/en-turno')
        ->assertOk()
        ->json('data'))->keyBy('id_pedido');

    expect($enTurno[$conPromo->id_pedido]['promocion'])->toBe(['codigo' => 'PANDA04', 'importe_normal' => '45.00'])
        ->and((string) $enTurno[$conPromo->id_pedido]['importe_envio'])->toBe('45.00')
        ->and($enTurno->where('id_pedido', '!=', $conPromo->id_pedido)->first()['promocion'])->toBeNull();
});

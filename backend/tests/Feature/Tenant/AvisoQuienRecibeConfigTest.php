<?php

use App\Models\Tenant;
use App\Models\Tenant\Auditoria;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Despachador;
use App\Models\Tenant\Usuario;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

// spec tenant/031, D30 y RN-82: el interruptor del aviso a quien recibe.

beforeEach(function () {
    $this->withHeader('Referer', 'http://localhost:5173')
        ->withoutMiddleware(ValidateCsrfToken::class);

    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => 'cafe-luna',
        'estado' => 'Activo',
    ]);

    tenancy()->initialize($this->tenant);
    $this->admin = Usuario::create([
        'nombre' => 'Laura', 'apellido_paterno' => 'Torres', 'email' => 'laura@cafeluna.com',
        'password' => bcrypt('Password123!'), 'rol' => 'AdminCliente', 'estado' => 'Activo',
    ]);
    $this->despachador = Usuario::create([
        'nombre' => 'Ana', 'apellido_paterno' => 'Gómez', 'email' => 'ana@cafeluna.com',
        'password' => bcrypt('Password123!'), 'rol' => 'Despachador', 'estado' => 'Activo',
    ]);
    Despachador::create(['id_usuario' => $this->despachador->id_usuario, 'estado' => 'Activo']);
    tenancy()->end();
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

it('llega apagado y solo el AdminCliente lo prende', function () {
    $this->actingAs($this->admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('avisar_quien_recibe', 'No');

    $this->actingAs($this->despachador, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/avisar-quien-recibe', ['avisar_quien_recibe' => 'Si'])
        ->assertForbidden();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/avisar-quien-recibe', ['avisar_quien_recibe' => 'Quizá'])
        ->assertUnprocessable();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/avisar-quien-recibe', ['avisar_quien_recibe' => 'Si'])
        ->assertOk()
        ->assertJsonPath('avisar_quien_recibe', 'Si');

    tenancy()->initialize($this->tenant);
    expect(ConfiguracionTenant::avisarQuienRecibe())->toBeTrue()
        ->and(Auditoria::where('descripcion', 'Se prendió el aviso por WhatsApp a quien recibe')->exists())->toBeTrue();
});

it('el interruptor de los audios llega apagado y solo el AdminCliente lo prende (031 v1.10, RN-149)', function () {
    $this->actingAs($this->admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('audios_whatsapp', 'No');

    $this->actingAs($this->despachador, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/audios-whatsapp', ['audios_whatsapp' => 'Si'])
        ->assertForbidden();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/audios-whatsapp', ['audios_whatsapp' => 'Quizá'])
        ->assertUnprocessable();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/audios-whatsapp', ['audios_whatsapp' => 'Si'])
        ->assertOk()
        ->assertJsonPath('audios_whatsapp', 'Si');

    tenancy()->initialize($this->tenant);
    expect(ConfiguracionTenant::audiosWhatsapp())->toBeTrue()
        ->and(Auditoria::where('descripcion', 'Se prendió pasar a texto los audios de WhatsApp')->exists())->toBeTrue();
});

it('el interruptor del envío de comida llega apagado y solo el AdminCliente lo prende (048, D-07)', function () {
    $this->actingAs($this->admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('envio_comida_whatsapp', 'No');

    $this->actingAs($this->despachador, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/envio-comida-whatsapp', ['envio_comida_whatsapp' => 'Si'])
        ->assertForbidden();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/envio-comida-whatsapp', ['envio_comida_whatsapp' => 'Quizá'])
        ->assertUnprocessable();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/envio-comida-whatsapp', ['envio_comida_whatsapp' => 'Si'])
        ->assertOk()
        ->assertJsonPath('envio_comida_whatsapp', 'Si');

    tenancy()->initialize($this->tenant);
    expect(ConfiguracionTenant::envioComidaWhatsapp())->toBeTrue()
        ->and(Auditoria::where('descripcion', 'Se prendió el envío de comida por WhatsApp')->exists())->toBeTrue();
});

it('el interruptor del agente de ventas llega apagado y solo el AdminCliente lo prende (049, RN-01)', function () {
    $this->actingAs($this->admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('agente_ventas_whatsapp', 'No');

    $this->actingAs($this->despachador, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/agente-ventas-whatsapp', ['agente_ventas_whatsapp' => 'Si'])
        ->assertForbidden();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/agente-ventas-whatsapp', ['agente_ventas_whatsapp' => 'Quizá'])
        ->assertUnprocessable();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/agente-ventas-whatsapp', ['agente_ventas_whatsapp' => 'Si'])
        ->assertOk()
        ->assertJsonPath('agente_ventas_whatsapp', 'Si');

    tenancy()->initialize($this->tenant);
    expect(ConfiguracionTenant::agenteVentasWhatsapp())->toBeTrue()
        ->and(Auditoria::where('descripcion', 'Se prendió el agente de ventas por WhatsApp')->exists())->toBeTrue();
});

it('el agente de logística llega apagado con tope de 2 dólares; solo el AdminCliente lo prende y cambia el tope (050, parte 3b)', function () {
    $this->actingAs($this->admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('agente_logistica', 'No')
        ->assertJsonPath('agente_tope_usd_dia', 2)
        ->assertJsonPath('agente_gasto_hoy_usd', 0);

    foreach (['agente-logistica' => ['agente_logistica' => 'Si'], 'agente-tope' => ['agente_tope_usd_dia' => 5]] as $ruta => $cuerpo) {
        $this->actingAs($this->despachador, 'usuario')
            ->putJson("/api/v1/t/cafe-luna/configuracion/{$ruta}", $cuerpo)
            ->assertForbidden();
    }

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/agente-logistica', ['agente_logistica' => 'Quizá'])
        ->assertUnprocessable();
    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/agente-tope', ['agente_tope_usd_dia' => 500])
        ->assertUnprocessable();

    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/agente-logistica', ['agente_logistica' => 'Si'])
        ->assertOk()
        ->assertJsonPath('agente_logistica', 'Si');
    $this->actingAs($this->admin, 'usuario')
        ->putJson('/api/v1/t/cafe-luna/configuracion/agente-tope', ['agente_tope_usd_dia' => 3.5])
        ->assertOk()
        ->assertJsonPath('agente_tope_usd_dia', 3.5);

    tenancy()->initialize($this->tenant);
    expect(ConfiguracionTenant::agenteLogistica())->toBeTrue()
        ->and(ConfiguracionTenant::agenteTopeUsdDia())->toBe(3.5)
        ->and(Auditoria::where('descripcion', 'Se prendió el agente de logística por WhatsApp')->exists())->toBeTrue()
        ->and(Auditoria::where('descripcion', 'Tope diario del agente de logística: USD 3.50')->exists())->toBeTrue();
});

it('los teléfonos de prueba del agente: solo el AdminCliente, 10 dígitos, hasta 10, y vacío atiende a todos (031 v1.17, RN-176)', function () {
    $ruta = '/api/v1/t/cafe-luna/configuracion/agente-telefonos-prueba';

    $this->actingAs($this->admin, 'usuario')
        ->getJson('/api/v1/t/cafe-luna/configuracion')
        ->assertOk()
        ->assertJsonPath('agente_telefonos_prueba', []);

    $this->actingAs($this->despachador, 'usuario')
        ->putJson($ruta, ['agente_telefonos_prueba' => '4613581090'])
        ->assertForbidden();

    $this->actingAs($this->admin, 'usuario')
        ->putJson($ruta, ['agente_telefonos_prueba' => '4613581090, 12345'])
        ->assertUnprocessable();
    $this->actingAs($this->admin, 'usuario')
        ->putJson($ruta, ['agente_telefonos_prueba' => implode(',', array_map(fn (int $i) => '46100000'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), range(1, 11)))])
        ->assertUnprocessable();

    $this->actingAs($this->admin, 'usuario')
        ->putJson($ruta, ['agente_telefonos_prueba' => '+52 1 461 358 1090; 461-000-0000, 4613581090'])
        ->assertOk()
        ->assertJsonPath('agente_telefonos_prueba', ['4613581090', '4610000000']);

    tenancy()->initialize($this->tenant);
    expect(ConfiguracionTenant::agenteTelefonosPrueba())->toBe(['4613581090', '4610000000'])
        ->and(ConfiguracionTenant::agenteAtiendeA('5214613581090'))->toBeTrue()
        ->and(ConfiguracionTenant::agenteAtiendeA('5214619999999'))->toBeFalse()
        ->and(Auditoria::where('descripcion', 'like', 'El agente de logística solo atiende a:%')->exists())->toBeTrue();
    tenancy()->end();

    $this->actingAs($this->admin, 'usuario')
        ->putJson($ruta, ['agente_telefonos_prueba' => ''])
        ->assertOk()
        ->assertJsonPath('agente_telefonos_prueba', []);

    tenancy()->initialize($this->tenant);
    expect(ConfiguracionTenant::agenteAtiendeA('5214619999999'))->toBeTrue();
});

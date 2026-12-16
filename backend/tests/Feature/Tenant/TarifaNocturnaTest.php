<?php

use App\Models\Tenant;
use App\Models\Tenant\ConfiguracionTenant;
use App\Services\TarifaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/*
 * Tarifa nocturna (spec tenant/045): el horario, la tarifa que toca, el precio respetado 5 minutos
 * y las tarifas de un cambio de ruta (spec tenant/046).
 */

uses(RefreshDatabase::class);

beforeEach(function () {
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    tenancy()->initialize(Tenant::create([
        'nombre_comercial' => 'Moto Celaya',
        'razon_social' => 'Moto Celaya SA de CV',
        'slug' => 'moto-celaya',
    ]));

    // phpunit.xml fija UTC; aquí importa que no sea la misma que la del servidor.
    config(['app.timezone_operacion' => 'America/Mexico_City']);

    ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '35');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '3');
    ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '8');
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

function encenderNocturna(string $desde = '22:00', string $hasta = '06:00'): void
{
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_ACTIVA, '1');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_DESDE, $desde);
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_HASTA, $hasta);
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_BANDERAZO, '45');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_KM_ADICIONAL, '10');
}

/** Una hora del centro de México, como la vería la flotilla. */
function horaMexico(string $hora, string $fecha = '2026-12-15'): Carbon
{
    return Carbon::parse("{$fecha} {$hora}", 'America/Mexico_City');
}

it('cobra la de día a cualquier hora si la tarifa nocturna está apagada', function () {
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_ACTIVA, '0');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_DESDE, '22:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_HASTA, '06:00');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_BANDERAZO, '45');
    ConfiguracionTenant::establecer(ConfiguracionTenant::NOCTURNA_KM_ADICIONAL, '10');

    $tarifas = app(TarifaService::class)->vigentes(horaMexico('23:30'));

    expect($tarifas['nocturna'])->toBeFalse()
        ->and($tarifas['banderazo'])->toBe(35.0)
        ->and(app(TarifaService::class)->importe(5, $tarifas))->toBe(50.0);
});

it('aplica la nocturna de 22:00 a 06:00, con el inicio como noche y el fin como día', function (string $hora, bool $nocturna) {
    encenderNocturna();

    expect(app(TarifaService::class)->vigentes(horaMexico($hora))['nocturna'])->toBe($nocturna);
})->with([
    '21:59 es día' => ['21:59', false],
    '22:00 es noche' => ['22:00', true],
    '02:00 cruza la medianoche' => ['02:00', true],
    '05:59 es noche' => ['05:59', true],
    '06:00 es día' => ['06:00', false],
    '14:00 es día' => ['14:00', false],
]);

it('aplica la nocturna sin cruzar la medianoche', function (string $hora, bool $nocturna) {
    encenderNocturna('00:00', '06:00');

    expect(app(TarifaService::class)->esNocturno(horaMexico($hora)))->toBe($nocturna);
})->with([
    '23:59 es día' => ['23:59', false],
    '00:00 es noche' => ['00:00', true],
    '06:00 es día' => ['06:00', false],
]);

it('cobra con el banderazo y el kilómetro nocturnos, y los kilómetros incluidos de día', function () {
    encenderNocturna();
    $servicio = app(TarifaService::class);

    $tarifas = $servicio->vigentes(horaMexico('23:15'));

    // 45 + (5 − 3) × 10 = 65, el ejemplo de la spec.
    expect($tarifas)->toBe(['banderazo' => 45.0, 'km_incluidos' => 3.0, 'km_adicional' => 10.0, 'nocturna' => true])
        ->and($servicio->importe(5, $tarifas))->toBe(65.0);
});

it('usa la hora del centro de México, no la del servidor', function () {
    encenderNocturna();

    // 04:30 UTC son las 22:30 en el centro de México.
    expect(app(TarifaService::class)->esNocturno(Carbon::parse('2026-12-16 04:30', 'UTC')))->toBeTrue();
});

it('cobra la de día si la nocturna está encendida pero incompleta', function () {
    encenderNocturna();
    ConfiguracionTenant::query()->where('clave', ConfiguracionTenant::NOCTURNA_BANDERAZO)->delete();

    expect(app(TarifaService::class)->vigentes(horaMexico('23:00'))['nocturna'])->toBeFalse();
});

it('respeta el precio 5 minutos aunque cambie el horario y después pide volver a cotizar', function () {
    encenderNocturna();
    $servicio = app(TarifaService::class);
    $cotizadoEn = horaMexico('21:58');

    $this->travelTo(horaMexico('22:02'));
    expect($servicio->hayQueRecotizar($cotizadoEn, false, now()))->toBeFalse();

    $this->travelTo(horaMexico('22:04'));
    expect($servicio->hayQueRecotizar($cotizadoEn, false, now()))->toBeTrue();
});

it('no vuelve a cotizar pasados 5 minutos si el horario es el mismo', function () {
    encenderNocturna();

    $this->travelTo(horaMexico('22:30'));

    expect(app(TarifaService::class)->hayQueRecotizar(horaMexico('22:05'), true, now()))->toBeFalse();
});

it('da las tarifas del horario del envío para un cambio de ruta, aunque el cambio sea de día', function () {
    encenderNocturna();
    $this->travelTo(horaMexico('10:00'));

    $tarifas = app(TarifaService::class);

    // spec tenant/046, RN-17: un envío nocturno se recalcula con su tarifa nocturna a cualquier hora.
    expect($tarifas->delHorario(true))->toMatchArray(['banderazo' => 45.0, 'km_incluidos' => 3.0, 'km_adicional' => 10.0, 'nocturna' => true])
        ->and($tarifas->delHorario(false))->toMatchArray(['banderazo' => 35.0, 'km_incluidos' => 3.0, 'km_adicional' => 8.0, 'nocturna' => false]);
});

<?php

use App\Models\Tenant;
use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

uses(RefreshDatabase::class);

beforeEach(function () {
    gc_collect_cycles();
    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }

    $this->tenant = Tenant::create([
        'nombre_comercial' => 'Café Luna',
        'razon_social' => 'Café Luna SA de CV',
        'slug' => 'cafe-luna',
    ]);

    $this->tenant->run(function () {
        ConfiguracionTenant::establecer(ConfiguracionTenant::BANDERAZO, '10');
        ConfiguracionTenant::establecer(ConfiguracionTenant::KM_INCLUIDOS, '5');
        ConfiguracionTenant::establecer(ConfiguracionTenant::KM_ADICIONAL, '5');
    });
});

afterEach(function () {
    tenancy()->end();
    DB::purge('tenant');
    gc_collect_cycles();

    foreach (glob(database_path('delivery_tenant_*')) as $file) {
        File::delete($file);
    }
});

it('uses the given --telefono as the contact phone of every seeded envío', function () {
    $this->artisan('pedidos:sembrar', [
        'cantidad' => 3, '--tenant' => 'cafe-luna', '--sin-publicar' => true, '--telefono' => '4612901439',
    ])->assertSuccessful();

    $this->tenant->run(function () {
        expect(Pedido::pluck('telefono_solicitante')->all())->toBe(['4612901439', '4612901439', '4612901439']);
    });
});

it('rejects a --telefono that is not 10 digits and seeds nothing', function () {
    $this->artisan('pedidos:sembrar', [
        'cantidad' => 1, '--tenant' => 'cafe-luna', '--sin-publicar' => true, '--telefono' => '461-290-14',
    ])->assertFailed();

    $this->tenant->run(fn () => expect(Pedido::count())->toBe(0));
});

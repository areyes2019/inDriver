<?php

use App\Services\SelloCalculoPanel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
 // ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * El sello que "Calcular envío" le da al Panel para estos datos (spec tenant/006, versión
 * 2026-12-17, NE-06), para las pruebas que crean pedidos con `POST /pedidos` sin pasar por el cálculo.
 *
 * @param  array<string, mixed>  $datos  Los campos del pedido (ubicaciones y horario).
 */
function selloCalculoPanel(array $datos, string $slug = 'cafe-luna', float $km = 6.0, bool $nocturna = false): string
{
    $sellos = app(SelloCalculoPanel::class);

    return $sellos->sellar(
        $slug,
        $sellos->condiciones($datos),
        $km,
        15,
        (float) ($datos['importe_envio'] ?? 80),
        $nocturna,
    );
}

/**
 * Agrega a los datos de un pedido del Panel las ubicaciones (si faltan) y el sello del cálculo, salvo
 * que la prueba ya traiga uno propio.
 *
 * @param  array<string, mixed>  $datos
 * @return array<string, mixed>
 */
function conSelloPanel(array $datos, string $slug = 'cafe-luna'): array
{
    $datos += [
        'latitud_recogida' => 20.5235,
        'longitud_recogida' => -100.8157,
        'latitud_entrega' => 20.5400,
        'longitud_entrega' => -100.8000,
    ];

    if (! array_key_exists('sello', $datos)) {
        $datos['sello'] = selloCalculoPanel($datos, $slug);
    }

    return $datos;
}

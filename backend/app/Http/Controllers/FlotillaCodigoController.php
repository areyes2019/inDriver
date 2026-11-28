<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\CodigoRegistro;
use App\Support\MarcaFlotilla;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Con el código que escribe el repartidor, dice a qué flotilla pertenece (spec tenant/037, RN-04
 * y RN-08). Es la única forma de encontrar una flotilla sin conocer su slug: no hay listado
 * público.
 */
class FlotillaCodigoController extends Controller
{
    public function validar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'codigo' => ['required', 'string', 'max:64'],
        ]);

        $tenant = CodigoRegistro::buscarFlotilla($data['codigo']);

        if (! $tenant) {
            throw new NotFoundHttpException('No encontramos esa flotilla.');
        }

        // El logo vive en la configuración de la flotilla, en su propia base.
        tenancy()->initialize($tenant);
        $logoUrl = MarcaFlotilla::logoUrl();
        tenancy()->end();

        return response()->json([
            'slug' => $tenant->slug,
            'nombre_comercial' => $tenant->nombre_comercial,
            'logo_url' => $logoUrl,
        ]);
    }
}

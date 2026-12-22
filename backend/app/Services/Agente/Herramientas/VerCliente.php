<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Models\Tenant\DireccionCliente;
use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;

/**
 * Perfil y direcciones guardadas de quien escribe (spec tenant/050, §5.3: buscar cliente, perfil y
 * direcciones registradas). Nunca de otro cliente: el cliente lo decide el servidor.
 */
class VerCliente extends HerramientaDeConsulta
{
    public const MAX_DIRECCIONES = 10;

    public function nombre(): string
    {
        return 'ver_cliente';
    }

    public function descripcion(): string
    {
        return 'Datos de la persona que escribe: si está registrada, su nombre, su negocio y sus direcciones guardadas. '
            .'Las direcciones ubicadas traen un id_punto que sirve para cotizar.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $cliente = $contexto->cliente;

        if ($cliente === null) {
            return ResultadoHerramienta::sinDatos(
                'La persona que escribe no está registrada como cliente de la flotilla.',
                ['No pidas datos de registro: el registro sigue con el bot de siempre (T-11).'],
            );
        }

        $direcciones = $cliente->direcciones()
            ->latest('id_direccion')
            ->limit(self::MAX_DIRECCIONES)
            ->get()
            ->map(function (DireccionCliente $d) use ($contexto) {
                $texto = $this->texto($d);
                $ubicada = $d->latitud !== null && $d->longitud !== null;

                return [
                    'id_punto' => $ubicada ? $contexto->registrarPunto($texto, (float) $d->latitud, (float) $d->longitud, 'direccion_guardada') : null,
                    'alias' => $d->alias,
                    'direccion' => $texto,
                    'ubicada' => $ubicada,
                ];
            })
            ->all();

        return ResultadoHerramienta::ok([
            'registrado' => true,
            'nombre' => $cliente->nombre,
            'negocio' => $cliente->nombre_negocio,
            'activo' => $cliente->estado === 'Activo',
            'direcciones' => $direcciones,
        ], ['Son solo los datos de la persona de esta conversación.']);
    }

    private function texto(DireccionCliente $d): string
    {
        $calle = trim(implode(' ', array_filter([$d->calle, $d->numero])));

        return implode(', ', array_filter([$calle, $d->colonia, $d->ciudad], fn ($parte) => $parte !== null && $parte !== ''));
    }
}

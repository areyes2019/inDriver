<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * El dinero nunca sale del modelo (spec tenant/050, T-06): toda cifra con "$" en la respuesta tiene
 * que venir de un resultado de herramienta de la misma tarea.
 */
class FiltroDeCifras
{
    /**
     * @param  list<EjecucionHerramienta>  $ejecuciones
     * @return list<string> Las cifras de la respuesta que ninguna herramienta devolvió.
     */
    public function sinRespaldo(string $respuesta, array $ejecuciones): array
    {
        $permitidas = [];
        foreach ($ejecuciones as $ejecucion) {
            $datos = $ejecucion->resultado->datos;
            array_walk_recursive($datos, function (mixed $valor) use (&$permitidas) {
                if (is_int($valor) || is_float($valor)) {
                    $permitidas[] = (float) $valor;
                } elseif (is_string($valor)) {
                    array_push($permitidas, ...$this->cifras($valor));
                }
            });
        }

        $inventadas = [];
        foreach ($this->cifras($respuesta, conTexto: true) as $texto => $cifra) {
            $respaldada = array_filter($permitidas, fn (float $p) => abs($p - $cifra) < 0.005) !== [];

            if (! $respaldada) {
                $inventadas[] = (string) $texto;
            }
        }

        return $inventadas;
    }

    /**
     * @return array<int|string, float> Con `$conTexto`, la llave es la cifra como se escribió.
     */
    private function cifras(string $texto, bool $conTexto = false): array
    {
        preg_match_all('/\$\s?(\d{1,3}(?:,\d{3})+|\d+)(?:\.(\d{1,2}))?/u', $texto, $coincidencias, PREG_SET_ORDER);

        $cifras = [];
        foreach ($coincidencias as $c) {
            $valor = (float) (str_replace(',', '', $c[1]).(isset($c[2]) && $c[2] !== '' ? '.'.$c[2] : ''));

            if ($conTexto) {
                $cifras[$c[0]] = $valor;
            } else {
                $cifras[] = $valor;
            }
        }

        return $cifras;
    }
}

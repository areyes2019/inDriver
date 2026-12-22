<?php

declare(strict_types=1);

namespace App\Services\Agente\Herramientas;

use App\Services\Agente\ContextoAgente;
use App\Services\Agente\ResultadoHerramienta;
use App\Support\HoraOperacion;
use App\Support\Programacion;

/**
 * Restricciones operativas de la flotilla: horario de atención, si se atiende ahora y las horas que
 * se pueden programar hoy y mañana (spec tenant/050, §5.3; spec tenant/006 y 031 v1.3, D26).
 */
class VerRestricciones extends HerramientaDeConsulta
{
    public function nombre(): string
    {
        return 'ver_restricciones';
    }

    public function descripcion(): string
    {
        return 'Horario de atención de la flotilla, si atiende en este momento y las horas que se pueden programar hoy y mañana '
            .'(de 15 en 15 minutos, con anticipación mínima). Úsala antes de aceptar un envío programado.';
    }

    public function esquema(): array
    {
        return $this->sinEntrada();
    }

    public function ejecutar(array $entrada, ContextoAgente $contexto): ResultadoHerramienta
    {
        $disponibles = Programacion::disponibles();

        $dias = array_map(function (array $dia) {
            $horas = array_column($dia['horas'], 'hora');

            return [
                'dia' => $dia['clave'] === 'hoy' ? 'hoy' : 'mañana',
                'fecha' => $dia['fecha'],
                'se_puede_programar' => $horas !== [],
                'primera_hora' => $horas[0] ?? null,
                'ultima_hora' => $horas === [] ? null : $horas[array_key_last($horas)],
            ];
        }, $disponibles['dias']);

        return ResultadoHerramienta::ok([
            'ahora' => now()->setTimezone(HoraOperacion::zona())->format('Y-m-d H:i'),
            'horario' => $disponibles['horario'],
            'atiende_ahora' => $disponibles['abierto_ahora'],
            'anticipacion_minima_min' => $disponibles['anticipacion_min'],
            'ventana_de_programado_min' => $disponibles['ventana_min'],
            'programables' => $dias,
        ], [
            'Solo se programa hoy o mañana, en horas de 15 en 15 minutos dentro del horario.',
            'Un programado llega dentro de su ventana, no a una hora exacta.',
        ]);
    }
}

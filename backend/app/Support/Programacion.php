<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Las reglas de un envío programado, iguales en el Panel, la app de clientes y WhatsApp (spec
 * tenant/006 versión 2026-12-20, spec 035 v1.9 y spec 031 v1.13): solo hoy o mañana, de 15 en 15
 * minutos, al menos 15 minutos después de ahora y dentro del horario de atención. La hora final es la
 * hora elegida más la ventana de la flotilla.
 *
 * Todo se calcula con la hora del servidor en la zona de la flotilla (`HoraOperacion`), nunca con la
 * del navegador.
 */
final class Programacion
{
    /** Un programado empieza al menos este tiempo después de ahora. */
    public const ANTICIPACION_MINUTOS = 15;

    /** Las horas se eligen de este tanto en este tanto. */
    public const PASO_MINUTOS = 15;

    public const HORA_INVALIDA = 'HORA_INVALIDA';

    public const DIA_NO_PERMITIDO = 'DIA_NO_PERMITIDO';

    public const HORA_PASADA = 'HORA_PASADA';

    public const MUY_PRONTO = 'MUY_PRONTO';

    public const FUERA_DE_HORARIO = 'FUERA_DE_HORARIO';

    /**
     * Por qué no se puede programar a esa fecha y hora, o `null` si sí se puede.
     *
     * @param  string  $fecha  'YYYY-MM-DD' en la zona de la flotilla.
     * @param  string  $hora  'HH:MM'.
     */
    public static function problema(string $fecha, string $hora, ?HorarioAtencion $horario = null): ?string
    {
        if (preg_match('/^([01]\d|2[0-3]):(00|15|30|45)/', $hora) !== 1) {
            return self::HORA_INVALIDA;
        }

        if (! in_array($fecha, [HoraOperacion::hoy(), HoraOperacion::manana()], true)) {
            return self::DIA_NO_PERMITIDO;
        }

        $momento = HoraOperacion::momento($fecha, $hora);

        if ($momento->lte(now())) {
            return self::HORA_PASADA;
        }

        if ($momento->lt(now()->addMinutes(self::ANTICIPACION_MINUTOS))) {
            return self::MUY_PRONTO;
        }

        if (! ($horario ?? HorarioAtencion::deLaFlotilla())->abiertoEn($momento)) {
            return self::FUERA_DE_HORARIO;
        }

        return null;
    }

    /** El mensaje para la pantalla (Panel y app). WhatsApp usa sus propias frases. */
    public static function mensaje(string $problema, ?HorarioAtencion $horario = null): string
    {
        return match ($problema) {
            self::HORA_INVALIDA => 'Elige una hora de la lista (de 15 en 15 minutos).',
            self::DIA_NO_PERMITIDO => 'Solo se puede programar para hoy o mañana.',
            self::HORA_PASADA, self::MUY_PRONTO => 'Esa hora ya no está disponible, elige otra.',
            default => 'Elige una hora dentro del horario: '.($horario ?? HorarioAtencion::deLaFlotilla())->texto().'.',
        };
    }

    /**
     * Revisa la fecha y la hora y lanza un 422 con el campo que corresponda.
     *
     * @throws ValidationException
     */
    public static function validar(string $fecha, string $hora, string $campoFecha, string $campoHora): void
    {
        $horario = HorarioAtencion::deLaFlotilla();
        $problema = self::problema($fecha, $hora, $horario);

        if ($problema === null) {
            return;
        }

        throw ValidationException::withMessages([
            ($problema === self::DIA_NO_PERMITIDO ? $campoFecha : $campoHora) => self::mensaje($problema, $horario),
        ]);
    }

    /**
     * La hora final: la elegida más la ventana de la flotilla. Una ventana que pasaría de medianoche
     * se corta en 23:59, porque `hora_hasta` se guarda sin fecha.
     */
    public static function horaHasta(string $fecha, string $desde): string
    {
        $inicio = HoraOperacion::momento($fecha, $desde);
        $fin = $inicio->copy()->addMinutes(HorarioAtencion::ventanaMinutos());

        return $fin->isSameDay($inicio) ? $fin->format('H:i') : '23:59';
    }

    /**
     * El siguiente cuarto de hora, o el mismo si ya cae en uno (spec 031 v1.13, RN-160): "14:10" de
     * hoy queda "14:15"; "23:50" queda "00:00" de mañana.
     *
     * @return array{fecha: string, hora: string}
     */
    public static function redondearHaciaAdelante(string $fecha, string $hora): array
    {
        $momento = HoraOperacion::momento($fecha, $hora)->setSecond(0);
        $sobra = $momento->minute % self::PASO_MINUTOS;

        if ($sobra !== 0) {
            $momento->addMinutes(self::PASO_MINUTOS - $sobra);
        }

        return ['fecha' => $momento->toDateString(), 'hora' => $momento->format('H:i')];
    }

    /**
     * Lo que necesita la pantalla para armar la lista: la hora del servidor y las horas de hoy y de
     * mañana dentro del horario. Las de hoy ya vienen sin las que no cumplen la anticipación; la
     * pantalla quita las siguientes conforme pasa el tiempo, contando desde `ahora_ms`.
     *
     * @return array{
     *     ahora_ms: int,
     *     anticipacion_min: int,
     *     ventana_min: int,
     *     abierto_ahora: bool,
     *     horario: string,
     *     dias: list<array{clave: string, fecha: string, horas: list<array{hora: string, inicio_ms: int}>}>
     * }
     */
    public static function disponibles(): array
    {
        $horario = HorarioAtencion::deLaFlotilla();
        $minimo = now()->addMinutes(self::ANTICIPACION_MINUTOS);

        $dias = [];
        foreach (['hoy' => HoraOperacion::hoy(), 'manana' => HoraOperacion::manana()] as $clave => $fecha) {
            $horas = [];
            $momento = Carbon::parse($fecha, HoraOperacion::zona())->startOfDay();
            $fin = $momento->copy()->addDay();

            for (; $momento->lt($fin); $momento->addMinutes(self::PASO_MINUTOS)) {
                if ($momento->gte($minimo) && $horario->abiertoEn($momento)) {
                    $horas[] = ['hora' => $momento->format('H:i'), 'inicio_ms' => (int) $momento->getTimestampMs()];
                }
            }

            $dias[] = ['clave' => $clave, 'fecha' => $fecha, 'horas' => $horas];
        }

        return [
            'ahora_ms' => (int) now()->getTimestampMs(),
            'anticipacion_min' => self::ANTICIPACION_MINUTOS,
            'ventana_min' => HorarioAtencion::ventanaMinutos(),
            'abierto_ahora' => $horario->abiertoAhora(),
            'horario' => $horario->texto(),
            'dias' => $dias,
        ];
    }
}

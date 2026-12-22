<?php

declare(strict_types=1);

namespace App\Services\Agente;

/**
 * Lo que una herramienta le devuelve al agente (spec tenant/050, §5.3): estado, datos, errores
 * recuperables y restricciones. Todo sale del servidor; la IA no lo completa ni lo calcula.
 */
final readonly class ResultadoHerramienta
{
    public const OK = 'ok';

    /** La consulta funcionó pero no hay nada que devolver (cliente sin registrar, sin envíos). */
    public const SIN_DATOS = 'sin_datos';

    /** Algo falló o la entrada no sirve. `errores` dice si vale la pena intentar de otra forma. */
    public const ERROR = 'error';

    /** El permiso o el aislamiento lo impiden: no se intenta otra vez. */
    public const RECHAZADO = 'rechazado';

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<array{codigo: string, mensaje: string, recuperable: bool}>  $errores
     * @param  list<string>  $restricciones  Reglas del negocio que el agente debe respetar al usar estos datos.
     */
    private function __construct(
        public string $estado,
        public array $datos = [],
        public array $errores = [],
        public array $restricciones = [],
    ) {}

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<string>  $restricciones
     */
    public static function ok(array $datos, array $restricciones = []): self
    {
        return new self(self::OK, $datos, [], $restricciones);
    }

    /**
     * @param  list<string>  $restricciones
     */
    public static function sinDatos(string $mensaje, array $restricciones = []): self
    {
        return new self(self::SIN_DATOS, ['mensaje' => $mensaje], [], $restricciones);
    }

    /**
     * @param  list<string>  $restricciones
     */
    public static function error(string $codigo, string $mensaje, bool $recuperable, array $restricciones = []): self
    {
        return new self(self::ERROR, [], [['codigo' => $codigo, 'mensaje' => $mensaje, 'recuperable' => $recuperable]], $restricciones);
    }

    public static function rechazado(string $codigo, string $mensaje): self
    {
        return new self(self::RECHAZADO, [], [['codigo' => $codigo, 'mensaje' => $mensaje, 'recuperable' => false]]);
    }

    public function fallo(): bool
    {
        return $this->estado === self::ERROR || $this->estado === self::RECHAZADO;
    }

    /**
     * @return array{estado: string, datos: array<string, mixed>, errores: list<array{codigo: string, mensaje: string, recuperable: bool}>, restricciones: list<string>}
     */
    public function toArray(): array
    {
        return [
            'estado' => $this->estado,
            'datos' => $this->datos,
            'errores' => $this->errores,
            'restricciones' => $this->restricciones,
        ];
    }
}

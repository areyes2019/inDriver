<?php

declare(strict_types=1);

namespace App\Services\Agente;

use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Registro central de herramientas del agente (spec tenant/050, §8 y §5.3).
 *
 * Ofrece al modelo solo las herramientas que permite la política, revisa cada llamada antes de
 * ejecutarla (permiso, esquema e idempotencia), reintenta una vez las consultas que fallan por una
 * excepción, descarta los resultados que pasan su tiempo límite y anota cada ejecución en el log
 * sin datos personales.
 */
class RegistroHerramientas
{
    /** Las restricciones de largo y rango que el modo estricto no admite (se revisan aquí). */
    private const CLAVES_SOLO_SERVIDOR = ['maxLength', 'minLength', 'minimum', 'maximum', 'multipleOf', 'maxItems', 'minItems'];

    /**
     * Las herramientas del agente: las de consulta de la etapa 01 (§5.3), las de la hoja, el resumen
     * y la atención de la Fase 2 (§5.5) la de objetivos de la etapa 03 (§5.6) y las de memoria de la etapa 04 (§5.7). La política decide
     * cuáles se ofrecen en cada tarea.
     *
     * @var list<class-string<Herramienta>>
     */
    public const DEL_AGENTE = [
        Herramientas\VerCliente::class,
        Herramientas\VerEnvios::class,
        Herramientas\VerEnvio::class,
        Herramientas\UbicarDireccion::class,
        Herramientas\Cotizar::class,
        Herramientas\VerTarifas::class,
        Herramientas\VerRestricciones::class,
        Herramientas\HayRepartidores::class,
        Herramientas\BuscarRespuesta::class,
        Herramientas\CalcularCambioDestino::class,
        Herramientas\AnotarEnHoja::class,
        Herramientas\DescartarHoja::class,
        Herramientas\MostrarResumen::class,
        Herramientas\AnotarEnEnvio::class,
        Herramientas\PasarAPersona::class,
        Herramientas\ActualizarObjetivo::class,
        Herramientas\PasarAlBotComida::class,
        Herramientas\RetomarPendiente::class,
        Herramientas\QuitarDireccionGuardada::class,
        Herramientas\OfrecerBotones::class,
        // §5.8: solo con la política de eventos; nunca en la plática.
        Herramientas\Eventos\VerEnvioOperativo::class,
        Herramientas\Eventos\VerRepartidor::class,
        Herramientas\Eventos\RepartidoresCerca::class,
        Herramientas\Eventos\DejarAviso::class,
    ];

    /**
     * Las que viajan sin modo estricto: con todas estrictas, la gramática compilada pasa el límite
     * interno de la API ("The compiled grammar is too large", 2026-12-22). Son las de esquema más
     * simple; su entrada la sigue revisando `ValidadorEsquema` antes de ejecutarlas.
     */
    public const SIN_MODO_ESTRICTO = ['retomar_pendiente', 'quitar_direccion_guardada', 'ofrecer_botones'];

    /** Un resultado más grande que esto se rechaza en lugar de mandarse al modelo. */
    public const MAX_BYTES_RESULTADO = 20000;

    /** @var array<string, Herramienta> */
    private array $herramientas = [];

    public function __construct(private readonly ValidadorEsquema $validador) {}

    public function registrar(Herramienta $herramienta): void
    {
        $nombre = $herramienta->nombre();

        if (isset($this->herramientas[$nombre])) {
            throw new InvalidArgumentException("La herramienta {$nombre} ya está registrada.");
        }

        $esquema = $herramienta->esquema();
        if (($esquema['type'] ?? null) !== 'object' || ($esquema['additionalProperties'] ?? null) !== false) {
            throw new InvalidArgumentException("La herramienta {$nombre} debe recibir un objeto sin propiedades extra.");
        }

        $propiedades = array_keys($esquema['properties'] ?? []);
        $requeridas = $esquema['required'] ?? [];
        sort($propiedades);
        sort($requeridas);
        if ($propiedades !== $requeridas) {
            throw new InvalidArgumentException("La herramienta {$nombre} debe pedir todas sus propiedades.");
        }

        $this->herramientas[$nombre] = $herramienta;
    }

    public function obtener(string $nombre): ?Herramienta
    {
        return $this->herramientas[$nombre] ?? null;
    }

    /**
     * @return list<Herramienta>
     */
    public function permitidas(PoliticaAutonomia $politica): array
    {
        return array_values(array_filter($this->herramientas, fn (Herramienta $h) => $politica->permite($h)
            && (! $h instanceof HerramientaCondicional || $h->disponible())));
    }

    /**
     * Las definiciones para la API de Mensajes, en orden fijo para que no rompan la caché (T-04).
     *
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, strict: bool}>
     */
    public function definiciones(PoliticaAutonomia $politica): array
    {
        $permitidas = $this->permitidas($politica);
        usort($permitidas, fn (Herramienta $a, Herramienta $b) => strcmp($a->nombre(), $b->nombre()));

        return array_map(fn (Herramienta $h) => [
            'name' => $h->nombre(),
            'description' => $h->descripcion(),
            'inputSchema' => $this->paraApi($h->esquema()),
            'strict' => ! in_array($h->nombre(), self::SIN_MODO_ESTRICTO, true),
        ], $permitidas);
    }

    /**
     * @param  array<string, mixed>  $entrada
     */
    public function ejecutar(string $idLlamada, string $nombre, array $entrada, ContextoAgente $contexto, PoliticaAutonomia $politica): EjecucionHerramienta
    {
        $inicio = hrtime(true);
        $herramienta = $this->obtener($nombre);

        $rechazo = match (true) {
            $herramienta === null => ResultadoHerramienta::rechazado('HERRAMIENTA_DESCONOCIDA', "No existe la herramienta {$nombre}."),
            ! $politica->permite($herramienta) => ResultadoHerramienta::rechazado('NO_PERMITIDA', "La herramienta {$nombre} no está permitida en esta tarea."),
            ! $contexto->marcarLlamada($idLlamada) => ResultadoHerramienta::rechazado('LLAMADA_REPETIDA', 'Esta llamada ya se atendió.'),
            default => null,
        };

        if ($rechazo !== null) {
            return $this->anotar(new EjecucionHerramienta($idLlamada, $nombre, $entrada, $rechazo, $this->ms($inicio), 0));
        }

        $problemas = $this->validador->validar($entrada, $herramienta->esquema());
        if ($problemas !== []) {
            $resultado = ResultadoHerramienta::error('ENTRADA_INVALIDA', implode('; ', $problemas), true);

            return $this->anotar(new EjecucionHerramienta($idLlamada, $nombre, $entrada, $resultado, $this->ms($inicio), 0));
        }

        // Las consultas son idempotentes: la misma entrada en la misma tarea se contesta de memoria.
        $llave = $nombre.':'.json_encode($entrada);
        $esConsulta = ! $herramienta->nivel()->modifica();

        if ($esConsulta && ($previo = $contexto->consultaHecha($llave)) !== null) {
            return $this->anotar(new EjecucionHerramienta($idLlamada, $nombre, $entrada, $previo, $this->ms($inicio), 0, deMemoria: true));
        }

        [$resultado, $intentos] = $this->correr($herramienta, $entrada, $contexto, $esConsulta ? 2 : 1);
        $milisegundos = $this->ms($inicio);

        if ($milisegundos > $herramienta->segundosLimite() * 1000) {
            $resultado = ResultadoHerramienta::error('TIEMPO_AGOTADO', 'La consulta tardó demasiado.', true);
        } elseif (strlen((string) json_encode($resultado->toArray())) > self::MAX_BYTES_RESULTADO) {
            $resultado = ResultadoHerramienta::error('RESULTADO_GRANDE', 'El resultado es demasiado grande.', false);
        }

        if ($esConsulta && ! $resultado->fallo()) {
            $contexto->guardarConsulta($llave, $resultado);
        }

        return $this->anotar(new EjecucionHerramienta($idLlamada, $nombre, $entrada, $resultado, $milisegundos, $intentos));
    }

    /**
     * @param  array<string, mixed>  $entrada
     * @return array{0: ResultadoHerramienta, 1: int}
     */
    private function correr(Herramienta $herramienta, array $entrada, ContextoAgente $contexto, int $maxIntentos): array
    {
        for ($intento = 1; ; $intento++) {
            try {
                return [$herramienta->ejecutar($entrada, $contexto), $intento];
            } catch (Throwable $e) {
                if ($intento >= $maxIntentos) {
                    Log::warning('Agente: la herramienta falló.', ['herramienta' => $herramienta->nombre(), 'error' => $e->getMessage()]);

                    return [ResultadoHerramienta::error('FALLA_INTERNA', 'La consulta falló. Puedes intentar más tarde o pasar a una persona.', false), $intento];
                }
            }
        }
    }

    private function anotar(EjecucionHerramienta $ejecucion): EjecucionHerramienta
    {
        Log::info('Agente: herramienta.', [
            'herramienta' => $ejecucion->herramienta,
            'estado' => $ejecucion->resultado->estado,
            'codigo' => $ejecucion->resultado->errores[0]['codigo'] ?? null,
            'ms' => $ejecucion->milisegundos,
            'intentos' => $ejecucion->intentos,
            'de_memoria' => $ejecucion->deMemoria,
        ]);

        return $ejecucion;
    }

    /**
     * @param  array<string, mixed>  $esquema
     * @return array<string, mixed>
     */
    private function paraApi(array $esquema): array
    {
        $limpio = array_diff_key($esquema, array_flip(self::CLAVES_SOLO_SERVIDOR));

        if (isset($limpio['properties'])) {
            // Un objeto sin propiedades tiene que viajar como `{}`, no como `[]`.
            $limpio['properties'] = $limpio['properties'] === []
                ? new \stdClass
                : array_map(fn (array $p) => $this->paraApi($p), $limpio['properties']);
        }

        if (isset($limpio['items']) && is_array($limpio['items'])) {
            $limpio['items'] = $this->paraApi($limpio['items']);
        }

        return $limpio;
    }

    private function ms(int|float $inicio): int
    {
        return (int) round((hrtime(true) - $inicio) / 1_000_000);
    }
}

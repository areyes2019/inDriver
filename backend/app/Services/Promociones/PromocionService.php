<?php

declare(strict_types=1);

namespace App\Services\Promociones;

use App\Models\Tenant\ConfiguracionTenant;
use App\Models\Tenant\Pedido;
use App\Models\Tenant\Promocion;
use App\Models\Tenant\PromocionCliente;
use App\Models\Tenant\PromocionPago;
use App\Models\Tenant\PromocionUso;
use App\Support\HoraOperacion;
use Illuminate\Support\Str;

/**
 * Único lugar con la lógica de las promociones de envío gratis (spec tenant/044). WhatsApp lo usa
 * hoy; la app de clientes y el Panel lo usarán cuando las promociones lleguen a esos canales.
 *
 * Nunca toca `pedidos.importe_envio`: la tarifa sigue siendo la normal y lo gratis vive en
 * `promocion_usos` (§2).
 */
class PromocionService
{
    public const ESTADO_ACTIVA = 'ACTIVA';

    public const ESTADO_PAUSADA = 'PAUSADA';

    public const ESTADO_POR_INICIAR = 'POR_INICIAR';

    public const ESTADO_TERMINADA = 'TERMINADA';

    /** RN-12: palabras que dicen que el cliente intentó escribir un código. */
    private const PALABRAS_DE_CODIGO = '/\b(c[oó]digo|cup[oó]n|promo|promoci[oó]n)\b/iu';

    public function habilitada(): bool
    {
        return ConfiguracionTenant::promocionesHabilitadas();
    }

    /**
     * RN-01: mayúsculas, sin acentos, sin espacios, guiones ni signos. "Panda 04" → "PANDA04".
     */
    public function normalizar(string $texto): string
    {
        return (string) preg_replace('/[^A-Z0-9]+/', '', mb_strtoupper(Str::ascii($texto)));
    }

    /**
     * RN-11: la promoción cuyo código aparece en el texto, en cualquier estado. Si caben varias, la
     * de código más largo, para que "PANDA04" gane a un "PANDA".
     */
    public function buscarEnTexto(string $texto): ?Promocion
    {
        $normalizado = $this->normalizar($texto);

        if ($normalizado === '') {
            return null;
        }

        return Promocion::query()
            ->get()
            ->filter(fn (Promocion $promocion) => str_contains($normalizado, $promocion->codigo))
            ->sortByDesc(fn (Promocion $promocion) => strlen($promocion->codigo))
            ->first();
    }

    /**
     * RN-12: el cliente quiso escribir un código que no existe. Además de la palabra ("código",
     * "cupón", "promo"), el mensaje es corto o trae una palabra con letras y números, como
     * "pandda04". Así "¿tienen alguna promo para hoy?" no se confunde con un código mal escrito.
     */
    public function mencionaCodigo(string $texto): bool
    {
        if (preg_match(self::PALABRAS_DE_CODIGO, $texto) !== 1) {
            return false;
        }

        $palabras = preg_split('/\s+/u', trim($texto)) ?: [];

        return count($palabras) <= 4
            || preg_match('/\b(?=[\p{L}\-]*\d)(?=[\d\-]*\p{L})[\p{L}\d\-]{4,}\b/u', $texto) === 1;
    }

    /**
     * RN-13: el código sale del texto antes de llegar a la IA, como sea que lo hayan escrito
     * ("panda 04", "Panda-04").
     */
    public function quitarDelTexto(string $texto, Promocion $promocion): string
    {
        $patron = implode('[\s\-_.]*', array_map(fn (string $letra) => preg_quote($letra, '/'), str_split($promocion->codigo)));

        return trim((string) preg_replace('/'.$patron.'/iu', ' ', $texto));
    }

    /**
     * RN-11: activa el código para el teléfono. Activar no gasta envíos.
     */
    public function activar(Promocion $promocion, string $telefono, ?int $idCliente): ActivacionPromocion
    {
        if (! $this->usable($promocion)) {
            return new ActivacionPromocion(ActivacionPromocion::TERMINADA, $promocion, 0);
        }

        $restantes = $this->restantesDe($promocion, $telefono);

        if ($restantes <= 0) {
            return new ActivacionPromocion(ActivacionPromocion::AGOTADA_CLIENTE, $promocion, 0);
        }

        $activacion = PromocionCliente::firstOrCreate(
            ['id_promocion' => $promocion->id_promocion, 'telefono' => $telefono],
            ['id_cliente' => $idCliente, 'activada_en' => now()],
        );

        return new ActivacionPromocion(
            $activacion->wasRecentlyCreated ? ActivacionPromocion::ACTIVADA : ActivacionPromocion::YA_ACTIVA,
            $promocion,
            $restantes,
        );
    }

    /**
     * RN-15 y RN-16: la promoción que le toca al próximo envío del teléfono, o `null`. Si activó
     * varias, la que activó primero y todavía le sirve.
     */
    public function promocionPara(string $telefono): ?Promocion
    {
        if (! $this->habilitada()) {
            return null;
        }

        $activaciones = PromocionCliente::with('promocion')
            ->where('telefono', $telefono)
            ->orderBy('activada_en')
            ->orderBy('id')
            ->get();

        foreach ($activaciones as $activacion) {
            $promocion = $activacion->promocion;

            if ($promocion !== null && $this->usable($promocion) && $this->restantesDe($promocion, $telefono) > 0) {
                return $promocion;
            }
        }

        return null;
    }

    /**
     * RN-02: activa, dentro de fechas y con envíos en el tope.
     */
    public function usable(Promocion $promocion): bool
    {
        return $this->habilitada()
            && $this->estadoDe($promocion) === self::ESTADO_ACTIVA;
    }

    /**
     * RN-05: "Terminada" se deduce por fecha o tope; "Por iniciar" por fecha.
     */
    public function estadoDe(Promocion $promocion): string
    {
        $hoy = HoraOperacion::hoy();

        return match (true) {
            $promocion->fecha_fin->toDateString() < $hoy, $this->vigentes($promocion) >= $promocion->tope_envios => self::ESTADO_TERMINADA,
            $promocion->estado === Promocion::PAUSADA => self::ESTADO_PAUSADA,
            $promocion->fecha_inicio->toDateString() > $hoy => self::ESTADO_POR_INICIAR,
            default => self::ESTADO_ACTIVA,
        };
    }

    /** Envíos gratis que le quedan al teléfono en la promoción. */
    public function restantesDe(Promocion $promocion, string $telefono): int
    {
        $gastados = PromocionUso::where('id_promocion', $promocion->id_promocion)
            ->where('telefono', $telefono)
            ->whereIn('estado', PromocionUso::VIGENTES)
            ->count();

        return max(0, $promocion->envios_por_cliente - $gastados);
    }

    /** Envíos apartados o confirmados: los que cuentan para el tope total. */
    public function vigentes(Promocion $promocion): int
    {
        return PromocionUso::where('id_promocion', $promocion->id_promocion)
            ->whereIn('estado', PromocionUso::VIGENTES)
            ->count();
    }

    /**
     * RN-20 y D-03: aparta el envío gratis. Va dentro de la transacción que crea el pedido; la
     * llave sobre la promoción hace esperar a cualquier otro apartado simultáneo, que vuelve a
     * contar con el dato ya escrito.
     *
     * @throws PromocionNoDisponible si ya no queda envío gratis para el pedido.
     */
    public function apartar(int $idPromocion, Pedido $pedido, string $telefono): PromocionUso
    {
        /** @var Promocion|null $promocion */
        $promocion = Promocion::query()->lockForUpdate()->find($idPromocion);

        if ($promocion === null || ! $this->usable($promocion) || $this->restantesDe($promocion, $telefono) <= 0) {
            throw new PromocionNoDisponible;
        }

        return PromocionUso::create([
            'id_promocion' => $promocion->id_promocion,
            'id_pedido' => $pedido->id_pedido,
            'telefono' => $telefono,
            'importe_normal' => round((float) $pedido->importe_envio, 2),
            'estado' => PromocionUso::APARTADO,
        ]);
    }

    /**
     * RN-21: viaje trabajado. Solo un uso apartado cambia, así que repetirlo no hace nada.
     */
    public function confirmar(Pedido $pedido): void
    {
        PromocionUso::where('id_pedido', $pedido->id_pedido)
            ->where('estado', PromocionUso::APARTADO)
            ->update([
                'estado' => PromocionUso::CONFIRMADO,
                'id_conductor' => $pedido->id_conductor,
                'confirmado_en' => now(),
            ]);
    }

    /**
     * RN-22: el envío gratis vuelve al cliente y al tope.
     */
    public function liberar(Pedido $pedido): void
    {
        PromocionUso::where('id_pedido', $pedido->id_pedido)
            ->where('estado', PromocionUso::APARTADO)
            ->update([
                'estado' => PromocionUso::LIBERADO,
                'liberado_en' => now(),
            ]);
    }

    /**
     * Generado, pagado y pendiente de un repartidor en una promoción (RN-40), siempre desde las
     * tablas.
     *
     * @return array{envios: int, generado: float, pagado: float, pendiente: float}
     */
    public function cuentaDe(Promocion $promocion, int $idConductor): array
    {
        $usos = PromocionUso::where('id_promocion', $promocion->id_promocion)
            ->where('id_conductor', $idConductor)
            ->where('estado', PromocionUso::CONFIRMADO);

        $envios = (clone $usos)->count();
        $generado = round((float) $usos->sum('importe_normal'), 2);
        $pagado = round((float) PromocionPago::where('id_promocion', $promocion->id_promocion)
            ->where('id_conductor', $idConductor)
            ->sum('monto'), 2);

        return [
            'envios' => $envios,
            'generado' => $generado,
            'pagado' => $pagado,
            'pendiente' => round($generado - $pagado, 2),
        ];
    }

    /**
     * Los números de la campaña y una fila por repartidor (§6.2, RN-40 y RN-41).
     *
     * @return array{
     *     en_camino: int, usados: int, disponibles: int, generado: float, pagado: float, pendiente: float,
     *     conductores: list<array{id_conductor: int, envios: int, generado: float, pagado: float, pendiente: float}>
     * }
     */
    public function reporte(Promocion $promocion): array
    {
        $porConductor = PromocionUso::where('id_promocion', $promocion->id_promocion)
            ->where('estado', PromocionUso::CONFIRMADO)
            ->whereNotNull('id_conductor')
            ->groupBy('id_conductor')
            ->selectRaw('id_conductor, COUNT(*) as envios, SUM(importe_normal) as generado')
            ->get()
            ->keyBy('id_conductor');

        $pagos = PromocionPago::where('id_promocion', $promocion->id_promocion)
            ->groupBy('id_conductor')
            ->selectRaw('id_conductor, SUM(monto) as pagado')
            ->pluck('pagado', 'id_conductor');

        $ids = $porConductor->keys()->merge($pagos->keys())->unique()->values();

        $conductores = $ids->map(function ($id) use ($porConductor, $pagos) {
            $generado = round((float) ($porConductor[$id]->generado ?? 0), 2);
            $pagado = round((float) ($pagos[$id] ?? 0), 2);

            return [
                'id_conductor' => (int) $id,
                'envios' => (int) ($porConductor[$id]->envios ?? 0),
                'generado' => $generado,
                'pagado' => $pagado,
                'pendiente' => round($generado - $pagado, 2),
            ];
        })->sortByDesc('generado')->values()->all();

        $conteo = PromocionUso::where('id_promocion', $promocion->id_promocion)
            ->groupBy('estado')
            ->selectRaw('estado, COUNT(*) as total')
            ->pluck('total', 'estado');

        $enCamino = (int) ($conteo[PromocionUso::APARTADO] ?? 0);
        $usados = (int) ($conteo[PromocionUso::CONFIRMADO] ?? 0);
        $generado = round(array_sum(array_column($conductores, 'generado')), 2);
        $pagado = round(array_sum(array_column($conductores, 'pagado')), 2);

        return [
            'en_camino' => $enCamino,
            'usados' => $usados,
            'disponibles' => max(0, $promocion->tope_envios - $enCamino - $usados),
            'generado' => $generado,
            'pagado' => $pagado,
            'pendiente' => round($generado - $pagado, 2),
            'conductores' => $conductores,
        ];
    }
}

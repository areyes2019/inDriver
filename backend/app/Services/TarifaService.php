<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Tenant\ConfiguracionTenant;
use App\Support\HoraOperacion;
use Carbon\CarbonInterface;

/**
 * La fórmula del importe de envío (spec tenant/006 y 031, RN-01), con la tarifa de día o la
 * nocturna según el momento del envío (spec tenant/045).
 *
 * Desde la spec 045 el Panel también pide el precio aquí; desde la ventana "Nuevo envío" (spec 006,
 * versión 2026-12-17) lo hace con `POST /pedidos/calcular`, que además mide la ruta en el servidor. `redondearTarifa()` de `frontend/src/lib/tarifa.ts` sigue siendo la misma operación que
 * `redondear()`.
 */
class TarifaService
{
    /**
     * Minutos que se respeta un precio cotizado en WhatsApp o en la app aunque cambie el horario
     * (spec tenant/045, D-07 y RN-12). Pasado ese tiempo, si el horario cambió, se vuelve a cotizar.
     */
    public const MINUTOS_PRECIO_RESPETADO = 5;

    /**
     * RN-12: ¿hay que volver a cotizar? Solo si pasaron más de 5 minutos desde la cotización y el
     * horario que toca en `$momento` ya no es el que se cotizó. Sin fecha de cotización (una hoja de
     * antes de la spec 045) cuenta como vieja.
     */
    public function hayQueRecotizar(?CarbonInterface $cotizadoEn, bool $cotizadaNocturna, CarbonInterface $momento): bool
    {
        if ($cotizadoEn !== null && $cotizadoEn->gte(now()->subMinutes(self::MINUTOS_PRECIO_RESPETADO))) {
            return false;
        }

        return $this->esNocturno($momento) !== $cotizadaNocturna;
    }

    /**
     * Las tarifas que tocan en `$momento` (ahora, si no se pasa), o `null` si falta alguna de las
     * tres de día (spec 015). `nocturna` dice si se usó la tarifa nocturna (spec 045, RN-01 a RN-04).
     *
     * @return array{banderazo: float, km_incluidos: float, km_adicional: float, nocturna: bool}|null
     */
    public function vigentes(?CarbonInterface $momento = null): ?array
    {
        $banderazo = ConfiguracionTenant::obtener(ConfiguracionTenant::BANDERAZO);
        $incluidos = ConfiguracionTenant::obtener(ConfiguracionTenant::KM_INCLUIDOS);
        $adicional = ConfiguracionTenant::obtener(ConfiguracionTenant::KM_ADICIONAL);

        if ($banderazo === null || $incluidos === null || $adicional === null) {
            return null;
        }

        $nocturna = $this->nocturna();

        if ($nocturna !== null && $this->enHorario($nocturna, $momento ?? now())) {
            return [
                'banderazo' => $nocturna['banderazo'],
                'km_incluidos' => (float) $incluidos,
                'km_adicional' => $nocturna['km_adicional'],
                'nocturna' => true,
            ];
        }

        return [
            'banderazo' => (float) $banderazo,
            'km_incluidos' => (float) $incluidos,
            'km_adicional' => (float) $adicional,
            'nocturna' => false,
        ];
    }

    /** ¿`$momento` cae en la tarifa nocturna encendida y completa? (spec 045, RN-01 y RN-04). */
    public function esNocturno(CarbonInterface $momento): bool
    {
        $nocturna = $this->nocturna();

        return $nocturna !== null && $this->enHorario($nocturna, $momento);
    }

    /**
     * Las tarifas actuales de la flotilla con el horario que tuvo el envío (spec tenant/046, RN-16;
     * spec 045, RN-09): de noche solo si el envío se cobró de noche y la tarifa nocturna sigue
     * utilizable; si no, la de día. `null` si falta alguna de las tres de día.
     *
     * @return array{banderazo: float, km_incluidos: float, km_adicional: float, nocturna: bool}|null
     */
    public function delHorario(bool $nocturna): ?array
    {
        $banderazo = ConfiguracionTenant::obtener(ConfiguracionTenant::BANDERAZO);
        $incluidos = ConfiguracionTenant::obtener(ConfiguracionTenant::KM_INCLUIDOS);
        $adicional = ConfiguracionTenant::obtener(ConfiguracionTenant::KM_ADICIONAL);

        if ($banderazo === null || $incluidos === null || $adicional === null) {
            return null;
        }

        $tarifaNocturna = $nocturna ? $this->nocturna() : null;

        return [
            'banderazo' => $tarifaNocturna['banderazo'] ?? (float) $banderazo,
            'km_incluidos' => (float) $incluidos,
            'km_adicional' => $tarifaNocturna['km_adicional'] ?? (float) $adicional,
            'nocturna' => $tarifaNocturna !== null,
        ];
    }

    /**
     * @param  array{banderazo: float, km_incluidos: float, km_adicional: float}  $tarifas
     */
    public function importe(float $km, array $tarifas): float
    {
        $kmCobrables = max(0.0, $km - $tarifas['km_incluidos']);

        return $this->redondear($tarifas['banderazo'] + $kmCobrables * $tarifas['km_adicional']);
    }

    /**
     * Lleva el total a un múltiplo de $5, con mínimo de $5 (spec 006): si pasa menos de $1.50 del
     * múltiplo inferior baja a él; si pasa $1.50 o más, sube al siguiente.
     *
     * Opera en centavos enteros para que un `66.50` que llega como `66.4999999` no baje a 65. Es la
     * misma operación que `redondearTarifa()` en `frontend/src/lib/tarifa.ts`.
     */
    public function redondear(float $total): float
    {
        $centavos = max(0, (int) round($total * 100));

        return (float) max(5, intdiv($centavos + 350, 500) * 5);
    }

    /**
     * La tarifa nocturna, solo si está encendida y completa (RN-04): con algún dato faltante o con
     * inicio igual a fin se cobra la de día.
     *
     * @return array{desde: string, hasta: string, banderazo: float, km_adicional: float}|null
     */
    private function nocturna(): ?array
    {
        if (ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_ACTIVA) !== '1') {
            return null;
        }

        $desde = ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_DESDE);
        $hasta = ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_HASTA);
        $banderazo = ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_BANDERAZO);
        $adicional = ConfiguracionTenant::obtener(ConfiguracionTenant::NOCTURNA_KM_ADICIONAL);

        if ($desde === null || $hasta === null || $banderazo === null || $adicional === null || $desde === $hasta) {
            return null;
        }

        return [
            'desde' => $desde,
            'hasta' => $hasta,
            'banderazo' => (float) $banderazo,
            'km_adicional' => (float) $adicional,
        ];
    }

    /**
     * RN-01: el inicio cuenta como noche y el fin ya es día. Si `desde > hasta`, el horario cruza la
     * medianoche. Compara `HH:MM` como texto, que ordena igual que la hora.
     *
     * @param  array{desde: string, hasta: string}  $nocturna
     */
    private function enHorario(array $nocturna, CarbonInterface $momento): bool
    {
        $hora = $momento->copy()->setTimezone(HoraOperacion::zona())->format('H:i');

        if ($nocturna['desde'] < $nocturna['hasta']) {
            return $hora >= $nocturna['desde'] && $hora < $nocturna['hasta'];
        }

        return $hora >= $nocturna['desde'] || $hora < $nocturna['hasta'];
    }
}

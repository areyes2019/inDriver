import type { ViajeEnTurno } from '@/stores/panel'

/** Textos de un viaje que repiten la tarjeta de Viajes en turno y la ficha de Viajes tomados (spec tenant/047). */

const formatoImporte = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' })

/** D-24: el importe del envío, o "Gratis" con promoción. */
export function precioDe(viaje: ViajeEnTurno): string {
  if (viaje.promocion) return 'Gratis'
  const valor = Number(viaje.importe_envio)
  return viaje.importe_envio === null || Number.isNaN(valor) ? '—' : formatoImporte.format(valor)
}

/** D-23: quien envía. Sin cliente ni contratante, el primer tramo de la recogida. */
export function quienEnvia(viaje: ViajeEnTurno): string {
  return (
    viaje.cliente_nombre ||
    viaje.nombre_contratante ||
    viaje.direccion_recogida.split(',')[0]?.trim() ||
    ''
  )
}

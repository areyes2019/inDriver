import type { EstadoConHito, EstadoPedido, Hitos } from '@/stores/panel'

/**
 * Reglas de "Viajes tomados" del Panel de Despacho (spec tenant/047, parte 4), sin Vue para poder
 * probarlas solas: los filtros, el color del estado, los hitos y a qué punto va el ETA.
 */

export type FiltroTomados = 'todos' | 'recogida' | 'entrega' | 'completados'

const EN_RECOGIDA = new Set<string>(['TOMADO', 'ARRIBADO'])
const EN_ENTREGA = new Set<string>(['EN_CAMINO', 'ARRIBADO_A_ENTREGA', 'EN_REGRESO'])
const CORTADOS = new Set<string>(['CANCELADO', 'DEVUELTO', 'INCIDENCIA'])

/** D-32. "Todos" incluye también los cancelados, devueltos y con incidencia de hoy. */
export function pasaFiltro(estado: EstadoPedido, filtro: FiltroTomados): boolean {
  if (filtro === 'recogida') return EN_RECOGIDA.has(estado)
  if (filtro === 'entrega') return EN_ENTREGA.has(estado)
  if (filtro === 'completados') return estado === 'ENTREGADO'
  return true
}

/** D-31: azul en recogida, verde en entrega, gris completado, rojo si se cortó. */
export function colorDeEstado(estado: EstadoPedido): string {
  if (EN_RECOGIDA.has(estado)) return 'bg-blue-500'
  if (EN_ENTREGA.has(estado)) return 'bg-green-500'
  if (CORTADOS.has(estado)) return 'bg-red-500'
  return 'bg-slate-400'
}

export function estaTerminado(estado: EstadoPedido): boolean {
  return estado === 'ENTREGADO' || CORTADOS.has(estado)
}

/** RN-09: a qué punto va el repartidor; `null` cuando ya no hay ETA. */
export function destinoDelEta(estado: EstadoPedido): 'recogida' | 'entrega' | 'origen' | null {
  if (EN_RECOGIDA.has(estado)) return 'recogida'
  if (estado === 'EN_CAMINO' || estado === 'ARRIBADO_A_ENTREGA') return 'entrega'
  if (estado === 'EN_REGRESO') return 'origen'
  return null
}

export interface PasoHito {
  clave: EstadoConHito
  etiqueta: string
  icono: string
  hora: string | null
  /** `hecho` en verde con palomita, `actual` en morado, `falta` en gris con "—" (D-35). */
  situacion: 'hecho' | 'actual' | 'falta'
}

export interface LineaDeHitos {
  pasos: PasoHito[]
  /** Un viaje cancelado, devuelto o con incidencia: después de qué paso se cortó y por qué. */
  corte: { despuesDe: number; motivo: string } | null
}

const PASOS: { clave: EstadoConHito; etiqueta: string; icono: string }[] = [
  { clave: 'TOMADO', etiqueta: 'Tomado', icono: 'tabler:motorbike' },
  { clave: 'ARRIBADO', etiqueta: 'Arribado', icono: 'tabler:map-pin' },
  { clave: 'EN_CAMINO', etiqueta: 'Recogido', icono: 'tabler:package' },
  { clave: 'ARRIBADO_A_ENTREGA', etiqueta: 'Llegado', icono: 'tabler:flag' },
  { clave: 'EN_REGRESO', etiqueta: 'En regreso', icono: 'tabler:arrow-back-up' },
  { clave: 'ENTREGADO', etiqueta: 'Completado', icono: 'tabler:circle-check' },
]

const MOTIVOS: Record<string, string> = {
  CANCELADO: 'Cancelado',
  DEVUELTO: 'Devuelto',
  INCIDENCIA: 'Incidencia',
}

/**
 * D-35: cinco pasos, más "En regreso" solo si el viaje lo tuvo. El avance se toma del estado y no de
 * las horas, porque un cambio hecho desde el Panel no deja hora en la bitácora; las horas solo se
 * pintan. En un viaje cortado, lo último alcanzado es el último paso con hora.
 */
export function lineaDeHitos(estado: EstadoPedido, hitos: Hitos | null | undefined): LineaDeHitos {
  const conRegreso = estado === 'EN_REGRESO' || Boolean(hitos?.EN_REGRESO)
  const pasos = PASOS.filter((paso) => paso.clave !== 'EN_REGRESO' || conRegreso)

  let alcanzado: number
  let actual: number | null
  let corte: LineaDeHitos['corte'] = null

  if (CORTADOS.has(estado)) {
    alcanzado = -1
    pasos.forEach((paso, i) => {
      if (hitos?.[paso.clave]) alcanzado = i
    })
    actual = null
    corte = { despuesDe: alcanzado, motivo: MOTIVOS[estado] ?? estado }
  } else if (estado === 'ENTREGADO') {
    alcanzado = pasos.length - 1
    actual = null
  } else {
    alcanzado = pasos.findIndex((paso) => paso.clave === estado)
    actual = alcanzado
  }

  return {
    corte,
    pasos: pasos.map((paso, i) => ({
      ...paso,
      hora: hitos?.[paso.clave] ?? null,
      situacion: i === actual ? 'actual' : i <= alcanzado ? 'hecho' : 'falta',
    })),
  }
}

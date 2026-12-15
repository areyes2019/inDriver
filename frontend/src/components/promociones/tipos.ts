/**
 * Formas que devuelve el backend para las promociones (spec tenant/044, §9). Los números vienen
 * calculados del servidor; Vue solo los pinta.
 */

export type EstadoVisible = 'ACTIVA' | 'PAUSADA' | 'POR_INICIAR' | 'TERMINADA'

export interface Promocion {
  id_promocion: number
  nombre: string
  codigo: string
  envios_por_cliente: number
  tope_envios: number
  fecha_inicio: string
  fecha_fin: string
  estado: 'ACTIVA' | 'PAUSADA'
  estado_visible: EstadoVisible
  tiene_usos: boolean
  en_camino: number
  usados: number
  disponibles: number
  generado: number
  pagado: number
  pendiente: number
}

export interface FilaRepartidor {
  id_conductor: number
  nombre: string
  envios: number
  generado: number
  pagado: number
  pendiente: number
}

export interface ClienteDePromocion {
  telefono: string | null
  nombre: string | null
  activada_en: string
  usados: number
}

export interface DetallePromocion extends Promocion {
  reporte: { conductores: FilaRepartidor[] }
  clientes: ClienteDePromocion[]
}

export const ETIQUETA_ESTADO: Record<
  EstadoVisible,
  { texto: string; color: 'green' | 'orange' | 'gray' | 'blue' }
> = {
  ACTIVA: { texto: 'Activa', color: 'green' },
  PAUSADA: { texto: 'Pausada', color: 'orange' },
  POR_INICIAR: { texto: 'Por iniciar', color: 'blue' },
  TERMINADA: { texto: 'Terminada', color: 'gray' },
}

const formatoImporte = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' })

export const dinero = (valor: number | string) => formatoImporte.format(Number(valor))

export const fecha = (iso: string | null) => (iso ? new Date(iso).toLocaleString() : '—')

/** `2026-12-16` → `16/12/2026`, sin pasar por la zona horaria del navegador. */
export const dia = (ymd: string) => ymd.split('-').reverse().join('/')

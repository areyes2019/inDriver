/**
 * Las horas para programar un envío (spec tenant/006 versión 2026-12-20 y spec 035 v1.9): hoy o
 * mañana, de 15 en 15, al menos 15 minutos después de ahora y dentro del horario de atención.
 *
 * El servidor manda su hora (`ahora_ms`) y las horas válidas al momento de pedirlas. Aquí solo se
 * quitan las que van dejando de cumplir la anticipación conforme pasa el tiempo, contando con la
 * hora del servidor y no con el reloj de la computadora o del celular.
 */

export type ClaveDia = 'hoy' | 'manana'

export interface HoraProgramable {
  /** `HH:MM` en la hora de la flotilla. */
  hora: string
  /** El instante real de esa hora, en milisegundos. */
  inicioMs: number
}

export interface DiaProgramable {
  clave: ClaveDia
  /** `AAAA-MM-DD` en la hora de la flotilla. */
  fecha: string
  horas: HoraProgramable[]
}

export interface HorasProgramablesApi {
  ahora_ms: number
  anticipacion_min: number
  ventana_min: number
  abierto_ahora: boolean
  horario: string
  dias: { clave: ClaveDia; fecha: string; horas: { hora: string; inicio_ms: number }[] }[]
}

export interface HorasProgramables {
  anticipacionMin: number
  ventanaMin: number
  abiertoAhora: boolean
  horario: string
  dias: DiaProgramable[]
  /** Cuánto va adelantado el servidor respecto a este reloj (negativo si va atrasado). */
  desfaseMs: number
}

/** Convierte la respuesta del servidor; `recibidoEnMs` es `Date.now()` al recibirla. */
export function leerHorasProgramables(
  api: HorasProgramablesApi,
  recibidoEnMs: number,
): HorasProgramables {
  return {
    anticipacionMin: api.anticipacion_min,
    ventanaMin: api.ventana_min,
    abiertoAhora: api.abierto_ahora,
    horario: api.horario,
    desfaseMs: api.ahora_ms - recibidoEnMs,
    dias: api.dias.map((d) => ({
      clave: d.clave,
      fecha: d.fecha,
      horas: d.horas.map((h) => ({ hora: h.hora, inicioMs: h.inicio_ms })),
    })),
  }
}

/** Las horas que todavía cumplen la anticipación a la hora del servidor `ahoraMs`. */
export function horasVigentes(
  horas: HoraProgramable[],
  ahoraMs: number,
  anticipacionMin: number,
): HoraProgramable[] {
  const minimo = ahoraMs + anticipacionMin * 60_000
  return horas.filter((h) => h.inicioMs >= minimo)
}

/** `HH:MM` de 24 horas a "6:15 pm"; medianoche es "12:00 am" y mediodía "12:00 pm". */
export function horaAmPm(hora: string): string {
  const [h = 0, m = 0] = hora.split(':').map(Number)
  const sufijo = h < 12 ? 'am' : 'pm'
  return `${h % 12 === 0 ? 12 : h % 12}:${String(m).padStart(2, '0')} ${sufijo}`
}

/** "en 23 min", "en 1 h" o "en 2 h 15 min". */
export function cuantoFalta(inicioMs: number, ahoraMs: number): string {
  const minutos = Math.max(0, Math.round((inicioMs - ahoraMs) / 60_000))
  if (minutos < 60) return `en ${minutos} min`
  const horas = Math.floor(minutos / 60)
  const resto = minutos % 60
  return resto === 0 ? `en ${horas} h` : `en ${horas} h ${resto} min`
}

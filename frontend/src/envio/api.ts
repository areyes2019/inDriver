import type { Coordenada, EstadoPedido, Repartidor } from '../pide/api/tipos'

/** Lo que devuelve `GET /t/{slug}/envio/{clave}` (spec tenant/043, §9). */
export interface Envio {
  numero: string
  estado: EstadoPedido
  terminado: boolean
  sinRepartidor: boolean
  flotilla: Flotilla
  recogida: Punto | null
  entrega: Punto | null
  repartidor: Repartidor | null
  posicion: Coordenada | null
  tramo: Tramo | null
  ruta: { puntos: Coordenada[]; segundos: number | null } | null
  /** spec tenant/044, §6.4: el código con que el envío va gratis. Nunca hay precios. */
  promocionCodigo: string | null
}

export type Tramo = 'RECOGIDA' | 'ENTREGA' | 'REGRESO'

export interface Flotilla {
  nombre: string
  logoUrl: string | null
}

export interface Punto extends Coordenada {
  direccion: string
}

/** El enlace venció o nunca existió: la página solo puede decir de qué flotilla es. */
export class NoDisponible extends Error {
  constructor(public readonly flotilla: Flotilla | null) {
    super('Este seguimiento ya no está disponible.')
  }
}

const API_URL: string = import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api/v1'

export function urlApi(slug: string, clave: string, ruta = ''): string {
  return `${API_URL}/t/${encodeURIComponent(slug)}/envio/${encodeURIComponent(clave)}${ruta}`
}

export async function pedirEnvio(slug: string, clave: string): Promise<Envio> {
  const respuesta = await fetch(urlApi(slug, clave), { headers: { Accept: 'application/json' } })
  const datos = await respuesta.json().catch(() => ({}))

  if (respuesta.status === 404)
    throw new NoDisponible(datos.flotilla ? flotilla(datos.flotilla) : null)
  if (!respuesta.ok) throw new Error(`El servidor respondió ${respuesta.status}`)

  return {
    numero: datos.numero,
    estado: datos.estado,
    terminado: datos.terminado,
    sinRepartidor: datos.sin_repartidor,
    flotilla: flotilla(datos.flotilla),
    recogida: datos.recogida,
    entrega: datos.entrega,
    repartidor: datos.repartidor,
    posicion: datos.posicion,
    tramo: datos.tramo,
    ruta: datos.ruta,
    promocionCodigo: datos.promocion_codigo ?? null,
  }
}

/** RN-13: avisa que la moto se salió de la ruta. El servidor decide si pide otra. */
export async function avisarDesvio(slug: string, clave: string): Promise<void> {
  await fetch(urlApi(slug, clave, '/recalcular'), {
    method: 'POST',
    headers: { Accept: 'application/json' },
  }).catch(() => undefined)
}

function flotilla(datos: { nombre?: string; logo_url?: string | null }): Flotilla {
  return { nombre: datos.nombre ?? '', logoUrl: datos.logo_url ?? null }
}

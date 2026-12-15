import Pusher from 'pusher-js'
import type { Coordenada } from '../pide/api/tipos'

/**
 * El canal público del enlace (spec tenant/043, RN-10): `envio.{slug}.{clave}`. No pide
 * autorización porque la página no tiene sesión; la clave larga es lo que lo protege.
 */
export interface Escuchas {
  posicion: (posicion: Coordenada) => void
  actualizado: () => void
  /** `true` mientras el socket está caído o sin configurar: la página consulta cada 15 s (RN-11). */
  caido: (caido: boolean) => void
}

export function escucharEnvio(slug: string, clave: string, escuchas: Escuchas): () => void {
  const key = import.meta.env.VITE_REVERB_APP_KEY
  const host = import.meta.env.VITE_REVERB_HOST

  if (!key || !host) {
    escuchas.caido(true)
    return () => {}
  }

  const forceTLS = import.meta.env.VITE_REVERB_SCHEME === 'https'
  const port = Number(import.meta.env.VITE_REVERB_PORT) || (forceTLS ? 443 : 80)
  const pusher = new Pusher(key, {
    cluster: '',
    wsHost: host,
    wsPort: port,
    wssPort: port,
    forceTLS,
    // Mismo motivo que en `services/realtime.ts`: el transporte se llama 'ws' aunque vaya con TLS.
    enabledTransports: ['ws'],
  })

  pusher.connection.bind('state_change', ({ current }: { current: string }) => {
    escuchas.caido(current !== 'connected')
  })

  const canal = pusher.subscribe(`envio.${slug}.${clave}`)
  canal.bind('posicion', (datos: Coordenada) => escuchas.posicion(datos))
  canal.bind('actualizado', () => escuchas.actualizado())

  return () => pusher.disconnect()
}

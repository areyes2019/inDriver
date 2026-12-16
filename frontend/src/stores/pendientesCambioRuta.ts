import { ref } from 'vue'
import { defineStore } from 'pinia'
import http from '@/lib/http'
import realtimeService from '@/services/realtime'

/**
 * Cuántos pendientes por cambios de ruta siguen sin resolver (spec tenant/046, RN-32): el contador del
 * menú lateral. Se mueve con `cambio-ruta.pendiente` del canal del Panel, igual que el de solicitudes
 * de registro, y con la misma cuenta de quién lo usa.
 */
export const usePendientesCambioRutaStore = defineStore('pendientesCambioRuta', () => {
  const porResolver = ref(0)
  /** Sube con cada aviso, para que la sección abierta vuelva a pedir su lista. */
  const version = ref(0)

  let usuarios = 0
  let slugSuscrito: string | null = null

  function onCambio(datos: { por_resolver?: number }) {
    if (typeof datos.por_resolver === 'number') porResolver.value = datos.por_resolver
    version.value++
  }

  async function cargar(slug: string): Promise<void> {
    try {
      const { data } = await http.get(`/t/${slug}/cambio-ruta/pendientes`, {
        params: { estado: 'PENDIENTE' },
      })
      porResolver.value = data.por_resolver ?? 0
    } catch {
      // El contador es una ayuda; si falla, el menú sigue funcionando.
    }
  }

  function suscribir(slug: string) {
    realtimeService.subscribePanel(slug)?.bind('cambio-ruta.pendiente', onCambio)
    slugSuscrito = slug
  }

  function desuscribir() {
    if (slugSuscrito === null) return
    realtimeService.subscribePanel(slugSuscrito)?.unbind('cambio-ruta.pendiente', onCambio)
    slugSuscrito = null
  }

  function iniciar(slug: string) {
    usuarios++
    void cargar(slug)
    desuscribir()
    suscribir(slug)
  }

  function detener() {
    usuarios = Math.max(0, usuarios - 1)
    if (usuarios === 0) desuscribir()
  }

  return { porResolver, version, cargar, iniciar, detener }
})

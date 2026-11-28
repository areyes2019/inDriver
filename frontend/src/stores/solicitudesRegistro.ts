import { ref } from 'vue'
import { defineStore } from 'pinia'
import http from '@/lib/http'
import realtimeService from '@/services/realtime'

/**
 * Cuántas solicitudes de registro de repartidores esperan respuesta (spec tenant/037, RN-13). Se
 * mueve con el aviso `solicitudes-registro.cambiadas` del canal del Panel, igual que el contador de
 * la bandeja de WhatsApp (`bandejaWhatsapp.ts`), y con la misma cuenta de quién lo usa.
 */
export const useSolicitudesRegistroStore = defineStore('solicitudesRegistro', () => {
  const pendientes = ref(0)

  let usuarios = 0
  let slugSuscrito: string | null = null

  function onCambiadas(datos: { pendientes?: number }) {
    if (typeof datos.pendientes === 'number') pendientes.value = datos.pendientes
  }

  async function cargar(slug: string): Promise<void> {
    try {
      const { data } = await http.get(`/t/${slug}/solicitudes-registro/pendientes`)
      pendientes.value = data.total ?? 0
    } catch {
      // El contador es una ayuda; si falla, el menú sigue funcionando.
    }
  }

  function suscribir(slug: string) {
    realtimeService.subscribePanel(slug)?.bind('solicitudes-registro.cambiadas', onCambiadas)
    slugSuscrito = slug
  }

  function desuscribir() {
    if (slugSuscrito === null) return
    realtimeService
      .subscribePanel(slugSuscrito)
      ?.unbind('solicitudes-registro.cambiadas', onCambiadas)
    slugSuscrito = null
  }

  function iniciar(slug: string) {
    usuarios++
    cargar(slug)
    desuscribir()
    suscribir(slug)
  }

  function detener() {
    usuarios = Math.max(0, usuarios - 1)
    if (usuarios === 0) desuscribir()
  }

  return { pendientes, cargar, iniciar, detener }
})

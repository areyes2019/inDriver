import { ref } from 'vue'
import { defineStore } from 'pinia'
import http from '@/lib/http'
import realtimeService from '@/services/realtime'

/**
 * Cuántos avisos del agente siguen abiertos (spec tenant/050, §5.8, E5-05): el contador del menú
 * lateral. Se mueve con `agente.aviso` del canal del Panel, igual que el de cambios de ruta. `version`
 * sube con cada aviso para que la lista o el detalle abiertos vuelvan a pedir sus datos.
 */
export const useAvisosAgenteStore = defineStore('avisosAgente', () => {
  const abiertos = ref(0)
  const version = ref(0)
  /** El envío del último aviso que cambió, para que el detalle sepa si es el suyo. */
  const ultimoPedido = ref<number | null>(null)

  let usuarios = 0
  let slugSuscrito: string | null = null

  function onAviso(datos: { abiertos?: number; id_pedido?: number | null }) {
    if (typeof datos.abiertos === 'number') abiertos.value = datos.abiertos
    ultimoPedido.value = datos.id_pedido ?? null
    version.value++
  }

  async function cargar(slug: string): Promise<void> {
    try {
      const { data } = await http.get(`/t/${slug}/agente-avisos`)
      abiertos.value = data.abiertos ?? 0
    } catch {
      // El contador es una ayuda; si falla, el menú sigue funcionando.
    }
  }

  function suscribir(slug: string) {
    realtimeService.subscribePanel(slug)?.bind('agente.aviso', onAviso)
    slugSuscrito = slug
  }

  function desuscribir() {
    if (slugSuscrito === null) return
    realtimeService.subscribePanel(slugSuscrito)?.unbind('agente.aviso', onAviso)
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

  return { abiertos, version, ultimoPedido, cargar, iniciar, detener }
})

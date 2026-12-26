import { computed, ref, watch } from 'vue'
import { defineStore } from 'pinia'
import http from '@/lib/http'
import realtimeService from '@/services/realtime'
import {
  aplicarMensaje,
  debeSonar,
  marcarLeidas,
  tituloConContador,
  totalSinLeer,
  type ConversacionRepartidor,
  type MensajeEntrante,
} from '@/lib/mensajesRepartidores'
import { tocarTono } from '@/lib/tonoMensaje'
import type { MensajeGeneral } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * El botón 💬 de la barra (spec tenant/047 v1.11, RN-MD-40 a RN-MD-47): los repartidores que tienen
 * mensajes de hoy en su conversación general y cuántas respuestas suyas nadie ha abierto. El número
 * se ve en la barra y en el título de la pestaña, en todas las pantallas del tenant.
 *
 * Además guarda la conversación que se abre dentro del menú cuando el repartidor ya no tiene globo
 * en el mapa (RN-MD-43); desde la v1.12 también se le escribe (RN-MD-54). Cuando un repartidor
 * escribe primero, hace el tono corto (D-70, RN-MD-53).
 *
 * `iniciar`/`detener` llevan la cuenta de quién lo usa, como la bandeja de WhatsApp: al cambiar de
 * pantalla, el `TenantLayout` nuevo se monta antes de que se desmonte el anterior.
 */
export const useMensajesRepartidoresStore = defineStore('mensajesRepartidores', () => {
  const conversaciones = ref<ConversacionRepartidor[]>([])
  const cargada = ref(false)
  /** RN-MD-43: el repartidor cuya conversación está abierta dentro del menú; `null` sin ninguna. */
  const abierta = ref<number | null>(null)
  /** Los mensajes de hoy de la conversación abierta; `null` mientras llegan. */
  const mensajesAbierta = ref<MensajeGeneral[] | null>(null)

  const sinLeer = computed(() => totalSinLeer(conversaciones.value))

  let usuarios = 0
  let slug: string | null = null
  let tituloAtado = false

  async function cargar(): Promise<void> {
    if (slug === null) return
    const pedidoPara = slug
    try {
      const { data } = await http.get<{ data: ConversacionRepartidor[] }>(
        `/t/${pedidoPara}/conductores/conversaciones`,
      )
      if (slug !== pedidoPara) return
      conversaciones.value = data.data
      cargada.value = true
    } catch {
      // El contador es una ayuda; si falla, el 📝 del globo sigue avisando.
    }
  }

  /** v1.12, RN-MD-53: los mensajes que ya sonaron en esta pestaña (el aviso puede repetirse). */
  const yaSonaron = new Set<number>()

  /** RN-MD-41: llegó un mensaje (de despacho o del repartidor) al chat de un repartidor. */
  function onMensaje(mensaje: MensajeEntrante & Partial<MensajeGeneral>) {
    if (debeSonar(mensaje, useTenantAuthStore().esEspectador, yaSonaron)) {
      yaSonaron.add(mensaje.id_mensaje)
      void tocarTono()
    }

    const nueva = aplicarMensaje(conversaciones.value, mensaje)
    if (nueva === null) {
      void cargar()
    } else {
      conversaciones.value = nueva
    }

    if (abierta.value === mensaje.id_conductor && mensajesAbierta.value !== null) {
      agregarAAbierta({
        id_mensaje: mensaje.id_mensaje,
        id_conductor: mensaje.id_conductor,
        texto: mensaje.texto,
        origen: mensaje.origen,
        nombre_usuario: mensaje.nombre_usuario ?? null,
        visto_en: mensaje.visto_en ?? null,
        created_at: mensaje.created_at,
        numero_pedido: mensaje.numero_pedido ?? null,
      })
      if (mensaje.origen === 'REPARTIDOR') void avisarLeidas(mensaje.id_conductor)
    }
  }

  function agregarAAbierta(mensaje: MensajeGeneral) {
    if (mensajesAbierta.value === null) return
    if (mensajesAbierta.value.some((m) => m.id_mensaje === mensaje.id_mensaje)) return
    mensajesAbierta.value = [...mensajesAbierta.value, mensaje]
  }

  /**
   * v1.12, RN-MD-54 y D-71: desde aquí se le escribe también a quien está desconectado; le llega
   * por push. El mensaje se agrega con la respuesta del servidor.
   */
  async function escribir(idConductor: number, texto: string): Promise<void> {
    if (slug === null) return
    const { data } = await http.post<MensajeGeneral>(`/t/${slug}/conductores/${idConductor}/mensajes`, {
      texto,
    })
    if (abierta.value === idConductor) agregarAAbierta(data)
    const nueva = aplicarMensaje(conversaciones.value, data)
    if (nueva !== null) conversaciones.value = nueva
  }

  /** v1.12, RN-MD-53: los VISTOS (✓✓) también llegan a la conversación abierta en el menú. */
  function marcarVistosEnAbierta(idConductor: number, hastaId: number | null, en: string | null) {
    if (abierta.value !== idConductor || mensajesAbierta.value === null || hastaId === null) return
    mensajesAbierta.value = mensajesAbierta.value.map((m) =>
      m.origen === 'DESPACHADOR' && m.visto_en === null && m.id_mensaje <= hastaId
        ? { ...m, visto_en: en }
        : m,
    )
  }

  /** RN-MD-25: alguien, en esta pantalla o en otra, abrió la conversación. */
  function onActualizados(datos: {
    id_conductor: number
    tipo: 'VISTOS' | 'LEIDOS'
    hasta_id?: number | null
    en?: string | null
  }) {
    if (datos.tipo === 'LEIDOS') {
      marcarLeidasLocal(datos.id_conductor)
      return
    }
    marcarVistosEnAbierta(datos.id_conductor, datos.hasta_id ?? null, datos.en ?? null)
  }

  function marcarLeidasLocal(idConductor: number) {
    conversaciones.value = marcarLeidas(conversaciones.value, idConductor)
  }

  /** El espectador mira sin cambiar nada (RN-MD-23). */
  async function avisarLeidas(idConductor: number) {
    if (useTenantAuthStore().esEspectador || slug === null) return
    marcarLeidasLocal(idConductor)
    try {
      await http.post(`/t/${slug}/conductores/${idConductor}/mensajes/leidos`)
    } catch {
      // Si falla, la siguiente carga vuelve a traer el número.
    }
  }

  /** RN-MD-43: abre dentro del menú la conversación de un repartidor sin globo. */
  async function abrir(idConductor: number) {
    if (slug === null) return
    abierta.value = idConductor
    mensajesAbierta.value = null
    const sinLeerAntes =
      conversaciones.value.find((c) => c.id_conductor === idConductor)?.sin_leer ?? 0
    if (sinLeerAntes > 0) void avisarLeidas(idConductor)

    try {
      const { data } = await http.get<{ data: MensajeGeneral[] }>(
        `/t/${slug}/conductores/${idConductor}/mensajes`,
      )
      if (abierta.value === idConductor) mensajesAbierta.value = data.data
    } catch {
      if (abierta.value === idConductor) mensajesAbierta.value = []
    }
  }

  function cerrar() {
    abierta.value = null
    mensajesAbierta.value = null
  }

  function suscribir(nuevoSlug: string) {
    const canal = realtimeService.subscribePanel(nuevoSlug)
    canal?.bind('conductor.mensaje', onMensaje)
    canal?.bind('conductor.mensajes-actualizados', onActualizados)
  }

  function desuscribir() {
    if (slug === null) return
    const canal = realtimeService.subscribePanel(slug)
    canal?.unbind('conductor.mensaje', onMensaje)
    canal?.unbind('conductor.mensajes-actualizados', onActualizados)
  }

  /** RN-MD-45: el número también en la pestaña, para verlo desde otra pestaña del navegador. */
  function atarTitulo() {
    if (tituloAtado) return
    tituloAtado = true
    watch(
      sinLeer,
      (n) => {
        document.title = tituloConContador(document.title, usuarios > 0 ? n : 0)
      },
      { immediate: true },
    )
  }

  // Se vuelve a atar siempre, quitando antes el anterior para no duplicarlo: cerrar sesión
  // (`realtimeService.disconnect()`) borra los listeners del canal sin avisar a este store.
  function iniciar(nuevoSlug: string) {
    usuarios++
    if (slug !== nuevoSlug) {
      conversaciones.value = []
      cargada.value = false
      cerrar()
    }
    desuscribir()
    slug = nuevoSlug
    suscribir(nuevoSlug)
    atarTitulo()
    void cargar()
  }

  function detener() {
    usuarios = Math.max(0, usuarios - 1)
    if (usuarios > 0) return
    desuscribir()
    document.title = tituloConContador(document.title, 0)
  }

  return {
    conversaciones,
    cargada,
    sinLeer,
    abierta,
    mensajesAbierta,
    cargar,
    abrir,
    cerrar,
    escribir,
    marcarLeidasLocal,
    iniciar,
    detener,
  }
})

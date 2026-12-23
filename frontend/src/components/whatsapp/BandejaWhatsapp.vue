<script setup lang="ts">
/**
 * Bandeja de conversaciones de WhatsApp (spec tenant/031, RN-54 a RN-60 y RN-90 a RN-94; spec
 * tenant/047, D-41 a D-44 y D-48).
 *
 * La lista y la conversación abierta se vuelven a pedir cada vez que el canal del Panel avisa que
 * algo cambió (D22): el socket no trae el texto, solo dice qué conversación mirar.
 *
 * Vive dentro del chat "WhatsApp IA" (`ChatWhatsappIA`). `compacta` es una sola columna —lista, y al
 * tocar una conversación el chat con "←"—; sin ella, lista y conversación van lado a lado, como en la
 * ventana agrandada. `visible` dice si alguien la está mirando: solo entonces la conversación abierta
 * se marca como leída (RN-11).
 */
import { computed, nextTick, onMounted, onUnmounted, ref, useId, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Icon } from '@iconify/vue'
import http, { API_URL } from '@/lib/http'
import realtimeService from '@/services/realtime'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { iniciales } from '@/lib/iniciales'
import { faseDe } from '@/lib/estadosPedido'
import UiAlert from '@/components/ui/UiAlert.vue'
import UiBadge from '@/components/ui/UiBadge.vue'

interface UltimoMensaje {
  texto: string | null
  tipo: string
  entrante: boolean
  enviado_en: string
}

interface Conversacion {
  id_conversacion: number
  nombre: string
  telefono: string | null
  id_cliente: number | null
  es_cliente?: boolean
  no_leidos?: number
  ventana_vence_en?: string | null
  pide_persona: boolean
  pide_persona_en: string | null
  /** spec 051, RN-21: pasó a una persona sin que el cliente lo pidiera (hoy solo `sin_saldo`). */
  motivo_persona?: string | null
  /** spec 031 v1.9, RN-111: el cliente pidió que le llamen. */
  pide_llamada?: boolean
  /** spec tenant/049, RN-55: la etapa comercial de quien todavía no es cliente. */
  estado_comercial?: string | null
  /** spec tenant/049, RN-56: la hoja de prueba o de cotización abierta. */
  hoja_comercial?: 'SIMULACION' | 'COTIZACION' | null
  bot_pausado_hasta: string | null
  ultimo_mensaje: UltimoMensaje | null
}

interface Mensaje {
  id_mensaje: number
  autor: 'cliente' | 'bot' | 'agente' | 'persona' | 'aviso'
  nombre_usuario: string | null
  tipo: string
  texto: string | null
  borrado: boolean
  mapa_url: string | null
  boton: string | null
  folio: string | null
  estado_envio: string | null
  enviado_en: string
  /** spec tenant/047, D-47: la imagen, el documento o el audio del mensaje. */
  archivo: ArchivoMensaje | null
  /** spec tenant/031 v1.10, RN-147: qué pasó al pasar el audio a texto. */
  audio_estado: 'TRANSCRITO' | 'LARGO' | 'VACIO' | 'FALLO' | null
  /** spec tenant/047 v1.4: lo que hizo el agente de logística con el mensaje que esto contesta. */
  agente: DelAgente | null
}

interface DelAgente {
  resultado: 'respondio' | 'respaldo'
  motivo: string | null
  herramientas: Array<{ nombre: string; ok: boolean }>
  objetivos: Array<{ descripcion: string; estado: string }>
  segundos: number
  costo_usd: number
  /** Solo la primera respuesta del turno lleva Ver detalle. */
  primero: boolean
}

interface ArchivoMensaje {
  /** Relativa a la base del API; solo cuando el archivo ya está guardado. */
  ruta: string | null
  nombre: string | null
  mime: string | null
  bytes: number | null
  estado: 'listo' | 'descargando' | 'fallido' | 'borrado'
}

interface Detalle extends Conversacion {
  ventana_abierta: boolean
  ventana_cierra_en: string | null
  id_ultimo_mensaje_leido: number | null
  pedidos: Array<{ id_pedido: number; numero_pedido: string; estado: string }>
  mensajes: Mensaje[]
}

type Pestana = 'activos' | 'espera' | 'cerradas'

const props = withDefaults(defineProps<{ compacta?: boolean; visible?: boolean }>(), {
  compacta: false,
  visible: true,
})

const route = useRoute()
const slug = computed(() => route.params.slug as string)
// RN-16 / RN-99: el espectador lee, pero no escribe, no devuelve al bot y no marca como leído.
const soloLectura = computed(() => useTenantAuthStore().esEspectador)
// El campo de respuesta necesita un id propio para su <label>.
const idRespuesta = useId()

const PESTANAS: { valor: Pestana; texto: string }[] = [
  { valor: 'activos', texto: 'Activos' },
  { valor: 'espera', texto: 'En espera' },
  { valor: 'cerradas', texto: 'Cerradas' },
]
const pestana = ref<Pestana>('activos')
const cuentas = ref<Record<Pestana, number>>({ activos: 0, espera: 0, cerradas: 0 })

const conversaciones = ref<Conversacion[]>([])
const cargandoLista = ref(false)
const errorLista = ref('')

const seleccionada = ref<number | null>(null)
const detalle = ref<Detalle | null>(null)
const cargandoDetalle = ref(false)
const errorDetalle = ref('')

const respuesta = ref('')
const pendientes = ref(0)
const errorEnvio = ref('')
const devolviendo = ref(false)
const infoAbierta = ref(false)
const copiado = ref(false)

// ---------------------------------------------------------------------------------------------
// Archivos (D-45, D-46; spec 031, RN-95): clip, Ctrl+V y arrastrar. Topes del 2026-12-18.
// ---------------------------------------------------------------------------------------------

const EXTENSIONES_IMAGEN = ['jpg', 'jpeg', 'png']
const EXTENSIONES_DOCUMENTO = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt']
const MAX_IMAGEN = 5 * 1024 * 1024
const MAX_DOCUMENTO = 20 * 1024 * 1024
const ACEPTA = [...EXTENSIONES_IMAGEN, ...EXTENSIONES_DOCUMENTO].map((e) => `.${e}`).join(',')

const adjunto = ref<File | null>(null)
const vistaAdjunto = ref<string | null>(null)
const arrastrando = ref(false)
const selectorRef = ref<HTMLInputElement>()
const imagenGrande = ref<string | null>(null)

function extensionDe(nombre: string): string {
  return nombre.split('.').pop()?.toLowerCase() ?? ''
}

/** Lo que el servidor rechazaría, dicho antes de subirlo. */
function problemaDe(archivo: File): string | null {
  const extension = extensionDe(archivo.name)
  if (EXTENSIONES_IMAGEN.includes(extension)) {
    return archivo.size > MAX_IMAGEN ? 'La imagen pasa de 5 MB.' : null
  }
  if (EXTENSIONES_DOCUMENTO.includes(extension)) {
    return archivo.size > MAX_DOCUMENTO ? 'El documento pasa de 20 MB.' : null
  }
  return 'Solo se mandan imágenes (JPG, PNG) y documentos (PDF, Word, Excel, PowerPoint, TXT).'
}

function ponerAdjunto(archivo: File) {
  if (soloLectura.value || !detalle.value?.ventana_abierta) return
  const problema = problemaDe(archivo)
  if (problema) {
    errorEnvio.value = problema
    return
  }
  quitarAdjunto()
  errorEnvio.value = ''
  adjunto.value = archivo
  if (EXTENSIONES_IMAGEN.includes(extensionDe(archivo.name))) {
    vistaAdjunto.value = URL.createObjectURL(archivo)
  }
  campoRef.value?.focus()
}

function quitarAdjunto() {
  if (vistaAdjunto.value) URL.revokeObjectURL(vistaAdjunto.value)
  vistaAdjunto.value = null
  adjunto.value = null
}

function onElegirArchivo(evento: Event) {
  const entrada = evento.target as HTMLInputElement
  const archivo = entrada.files?.[0]
  if (archivo) ponerAdjunto(archivo)
  entrada.value = ''
}

/** D-45: una imagen copiada se pega como vista previa; el texto se pega como siempre. */
function onPegar(evento: ClipboardEvent) {
  const imagen = [...(evento.clipboardData?.items ?? [])].find(
    (item) => item.kind === 'file' && item.type.startsWith('image/'),
  )
  const archivo = imagen?.getAsFile()
  if (!archivo) return
  evento.preventDefault()
  const extension = archivo.type === 'image/png' ? 'png' : 'jpg'
  const nombre = /\.(png|jpe?g)$/i.test(archivo.name) ? archivo.name : `imagen-pegada.${extension}`
  ponerAdjunto(new File([archivo], nombre, { type: archivo.type }))
}

function onSoltar(evento: DragEvent) {
  arrastrando.value = false
  const archivo = evento.dataTransfer?.files?.[0]
  if (archivo) ponerAdjunto(archivo)
}

const puedeAdjuntar = computed(() => !soloLectura.value && detalle.value?.ventana_abierta === true)

function urlDe(archivo: ArchivoMensaje, descargar = false): string {
  return `${API_URL}/${archivo.ruta}${descargar ? '?descargar=1' : ''}`
}

function tamano(bytes: number | null): string {
  if (!bytes) return ''
  return bytes >= 1024 * 1024
    ? `${(bytes / 1024 / 1024).toFixed(1)} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

const historialRef = ref<HTMLDivElement>()
const campoRef = ref<HTMLTextAreaElement>()

const hora = new Intl.DateTimeFormat('es-MX', {
  timeZone: 'America/Mexico_City',
  hour: 'numeric',
  minute: '2-digit',
})
const fechaCorta = new Intl.DateTimeFormat('es-MX', {
  timeZone: 'America/Mexico_City',
  day: 'numeric',
  month: 'short',
})
const diaMexico = new Intl.DateTimeFormat('en-CA', { timeZone: 'America/Mexico_City' })

function cuando(iso: string): string {
  const fecha = new Date(iso)
  return diaMexico.format(fecha) === diaMexico.format(new Date())
    ? hora.format(fecha)
    : `${fechaCorta.format(fecha)} ${hora.format(fecha)}`
}

function vistaPrevia(ultimo: UltimoMensaje | null): string {
  if (!ultimo) return ''
  const texto =
    ultimo.tipo === 'audio'
      ? `🎤 ${ultimo.texto ?? 'Audio'}`
      : (ultimo.texto ?? (ultimo.tipo === 'location' ? '📍 Ubicación' : '(sin texto)'))
  return ultimo.entrante ? texto : `Tú: ${texto}`
}

const autorEtiqueta: Record<Mensaje['autor'], string> = {
  cliente: 'Cliente',
  bot: 'Bot',
  agente: '🤖 Agente',
  persona: 'Persona',
  aviso: 'Aviso',
}

/** spec tenant/047 v1.4: los "Ver detalle" del agente abiertos, por mensaje. */
const detallesAbiertos = ref(new Set<number>())

function alternarDetalle(idMensaje: number) {
  const abiertos = new Set(detallesAbiertos.value)
  if (abiertos.has(idMensaje)) abiertos.delete(idMensaje)
  else abiertos.add(idMensaje)
  detallesAbiertos.value = abiertos
}

const estadoObjetivo: Record<string, string> = {
  nuevo: 'en curso',
  investigando: 'en curso',
  planificando: 'en curso',
  ejecutando: 'en curso',
  supervisando: 'en curso',
  esperando_informacion: 'esperando datos del cliente',
  esperando_autorizacion: 'esperando que confirme',
  resuelto: 'resuelto',
  escalado: 'pasado a una persona',
  no_resoluble: 'no se pudo resolver',
  descartado: 'descartado',
  vencido: 'vencido',
  en_pausa: 'en pausa, se puede retomar',
}

async function cargarLista() {
  cargandoLista.value = conversaciones.value.length === 0
  errorLista.value = ''
  const pedida = pestana.value

  try {
    const { data } = await http.get(`/t/${slug.value}/whatsapp/conversaciones`, {
      params: { pestana: pedida },
    })
    // Mientras tanto pudieron cambiar de pestaña.
    if (pedida !== pestana.value) return
    conversaciones.value = data.data
    if (data.meta?.pestanas) cuentas.value = data.meta.pestanas
  } catch {
    errorLista.value = 'No se pudo cargar la lista de conversaciones.'
  } finally {
    cargandoLista.value = false
  }
}

async function cargarDetalle(idConversacion: number, desplazar = true) {
  cargandoDetalle.value = detalle.value?.id_conversacion !== idConversacion
  errorDetalle.value = ''

  try {
    const { data } = await http.get(`/t/${slug.value}/whatsapp/conversaciones/${idConversacion}`)
    // Si mientras tanto se abrió otra, esta respuesta ya no sirve.
    if (seleccionada.value !== idConversacion) return
    detalle.value = data
    if (desplazar) bajarAlFinal()
    void marcarLeida()
  } catch {
    errorDetalle.value = 'No se pudo abrir la conversación.'
  } finally {
    cargandoDetalle.value = false
  }
}

/**
 * RN-11: lo que está a la vista en la conversación abierta ya lo leyó la flotilla. Se manda el
 * mensaje más nuevo y el servidor no deja que la marca retroceda.
 */
async function marcarLeida() {
  const actual = detalle.value
  if (!actual || !props.visible || soloLectura.value) return

  const ultimo = actual.mensajes.at(-1)?.id_mensaje
  if (ultimo === undefined || ultimo <= (actual.id_ultimo_mensaje_leido ?? 0)) return

  actual.id_ultimo_mensaje_leido = ultimo
  const fila = conversaciones.value.find((c) => c.id_conversacion === actual.id_conversacion)
  if (fila) fila.no_leidos = 0

  try {
    await http.post(`/t/${slug.value}/whatsapp/conversaciones/${actual.id_conversacion}/leida`, {
      id_mensaje: ultimo,
    })
  } catch {
    // Si no se pudo, el globo vuelve con la siguiente lectura de la lista; nada que avisar.
  }
}

// Al volver a mostrar el chat (desminimizar), lo que llegó mientras tanto ya está a la vista.
watch(
  () => props.visible,
  (visible) => {
    if (visible) void marcarLeida()
  },
)

function bajarAlFinal() {
  nextTick(() => {
    const el = historialRef.value
    if (el) el.scrollTop = el.scrollHeight
  })
}

function abrir(idConversacion: number) {
  if (seleccionada.value === idConversacion) return
  seleccionada.value = idConversacion
  respuesta.value = ''
  errorEnvio.value = ''
  infoAbierta.value = false
  quitarAdjunto()
  cargarDetalle(idConversacion)
}

function cerrar() {
  quitarAdjunto()
  seleccionada.value = null
  detalle.value = null
  infoAbierta.value = false
}

function cambiarPestana(valor: Pestana) {
  if (pestana.value === valor) return
  pestana.value = valor
  conversaciones.value = []
  cargarLista()
}

/**
 * D-44 y RN-94: Enter manda y el cursor se queda en el campo, que no se bloquea mientras sale el
 * mensaje anterior. Si WhatsApp lo rechaza, el texto regresa al campo para no perderlo.
 */
async function enviar() {
  const texto = respuesta.value.trim()
  const archivo = adjunto.value
  const actual = detalle.value
  if ((!texto && !archivo) || !actual || soloLectura.value) return

  respuesta.value = ''
  errorEnvio.value = ''
  pendientes.value++
  campoRef.value?.focus()

  // D-45: el texto escrito va como pie del archivo.
  let cuerpo: FormData | { texto: string } = { texto }
  if (archivo) {
    cuerpo = new FormData()
    cuerpo.append('archivo', archivo)
    if (texto) cuerpo.append('texto', texto)
    quitarAdjunto()
  }

  try {
    const { data } = await http.post(
      `/t/${slug.value}/whatsapp/conversaciones/${actual.id_conversacion}/mensajes`,
      cuerpo,
    )
    if (detalle.value?.id_conversacion === actual.id_conversacion) {
      if (!detalle.value.mensajes.some((m) => m.id_mensaje === data.id_mensaje)) {
        detalle.value.mensajes.push(data)
      }
      bajarAlFinal()
    }
  } catch (error: unknown) {
    const mensaje = (error as { response?: { data?: { message?: string } } }).response?.data
      ?.message
    const errores = (error as { response?: { data?: { errors?: Record<string, string[]> } } })
      .response?.data?.errors
    errorEnvio.value = errores?.archivo?.[0] ?? mensaje ?? 'No se pudo enviar el mensaje.'
    // RN-13: lo escrito y el archivo regresan para no perderlos.
    if (!respuesta.value) respuesta.value = texto
    if (archivo && !adjunto.value) ponerAdjunto(archivo)
  } finally {
    pendientes.value--
  }
}

function onTeclaRespuesta(event: KeyboardEvent) {
  if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
    event.preventDefault()
    void enviar()
  }
}

async function devolverAlBot() {
  if (!detalle.value || devolviendo.value || soloLectura.value) return
  devolviendo.value = true

  try {
    await http.post(
      `/t/${slug.value}/whatsapp/conversaciones/${detalle.value.id_conversacion}/devolver-al-bot`,
    )
    await cargarDetalle(detalle.value.id_conversacion, false)
  } catch {
    errorEnvio.value = 'No se pudo devolver la conversación al bot.'
  } finally {
    devolviendo.value = false
  }
}

// D-43: en computadora 📞 copia el número; en un celular abre la llamada.
const esTactil = typeof window !== 'undefined' && window.matchMedia?.('(pointer: coarse)').matches

async function copiarNumero() {
  if (!detalle.value?.telefono) return
  try {
    await navigator.clipboard.writeText(`+${detalle.value.telefono}`)
    copiado.value = true
    setTimeout(() => (copiado.value = false), 2000)
  } catch {
    // Sin permiso para el portapapeles: el número está a la vista en ⓘ.
  }
}

function onConversacionActualizada(datos: { id_conversacion?: number }) {
  cargarLista()
  if (datos.id_conversacion && datos.id_conversacion === seleccionada.value) {
    cargarDetalle(datos.id_conversacion)
  }
}

// Al volver de una caída del socket, lo que llegó mientras tanto no avisó a nadie.
let dejarDeObservar: (() => void) | null = null
let estadoAnterior = realtimeService.estadoConexion

onMounted(() => {
  cargarLista()
  realtimeService
    .subscribePanel(slug.value)
    ?.bind('whatsapp.conversacion', onConversacionActualizada)
  dejarDeObservar = realtimeService.alCambiarEstado((estado) => {
    if (estado === 'vivo' && estadoAnterior === 'caido') {
      cargarLista()
      if (seleccionada.value) cargarDetalle(seleccionada.value, false)
    }
    estadoAnterior = estado
  })
})

onUnmounted(() => {
  realtimeService
    .subscribePanel(slug.value)
    ?.unbind('whatsapp.conversacion', onConversacionActualizada)
  dejarDeObservar?.()
})

watch(slug, () => {
  cerrar()
  cargarLista()
})

const botPausadoHasta = computed(() =>
  detalle.value?.bot_pausado_hasta ? hora.format(new Date(detalle.value.bot_pausado_hasta)) : null,
)

/** spec tenant/049, RN-55 y RN-56: la etiqueta comercial de la conversación. */
const ETAPAS_COMERCIALES: Record<
  string,
  { texto: string; color: 'gray' | 'blue' | 'purple' | 'green' }
> = {
  nuevo_contacto: { texto: 'Nuevo', color: 'gray' },
  informado: { texto: 'Informado', color: 'blue' },
  demo_en_curso: { texto: '🧪 En prueba', color: 'purple' },
  demo_completada: { texto: '🧪 Prueba completada', color: 'purple' },
  interesado: { texto: 'Interesado', color: 'green' },
}

function etapaComercial(c: Conversacion) {
  if (c.hoja_comercial === 'SIMULACION') return { texto: '🧪 Simulación', color: 'purple' as const }
  if (c.hoja_comercial === 'COTIZACION') return { texto: 'Cotización', color: 'blue' as const }
  return c.estado_comercial ? (ETAPAS_COMERCIALES[c.estado_comercial] ?? null) : null
}

/** D-43: en lugar de "En línea", que Meta no informa. */
const estadoVentana = computed(() => {
  if (!detalle.value) return ''
  return detalle.value.ventana_abierta && detalle.value.ventana_cierra_en
    ? `Ventana abierta · vence ${hora.format(new Date(detalle.value.ventana_cierra_en))}`
    : 'Ventana cerrada'
})
</script>

<template>
  <div
    class="h-full overflow-hidden bg-white"
    :class="compacta ? 'flex flex-col' : 'grid grid-cols-[20rem_1fr]'"
  >
    <!-- Lista con pestañas (D-41, D-42) -->
    <aside
      class="min-h-0 flex-col border-default"
      :class="compacta ? (seleccionada ? 'hidden' : 'flex flex-1') : 'flex border-r'"
      aria-label="Lista de conversaciones"
    >
      <div class="flex gap-1 border-b border-default px-3 py-2" role="tablist">
        <button
          v-for="opcion in PESTANAS"
          :key="opcion.valor"
          type="button"
          role="tab"
          class="flex flex-1 items-center justify-center gap-1 rounded-full px-2 py-1 text-xs font-semibold transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
          :class="
            pestana === opcion.valor
              ? 'bg-sidebar-activo text-white'
              : 'bg-slate-100 text-heading hover:bg-slate-200'
          "
          :aria-selected="pestana === opcion.valor"
          @click="cambiarPestana(opcion.valor)"
        >
          {{ opcion.texto }}
          <span class="opacity-75">{{ cuentas[opcion.valor] }}</span>
        </button>
      </div>

      <div class="min-h-0 flex-1 overflow-y-auto">
        <p v-if="cargandoLista" class="p-4 text-sm text-body">Cargando…</p>
        <div v-else-if="errorLista" class="p-4">
          <UiAlert variant="error">{{ errorLista }}</UiAlert>
        </div>
        <p v-else-if="conversaciones.length === 0" class="p-4 text-sm text-body">
          No hay conversaciones en esta pestaña.
        </p>
        <ul v-else>
          <li v-for="c in conversaciones" :key="c.id_conversacion">
            <button
              type="button"
              class="flex w-full items-center gap-3 border-b border-default px-3 py-2.5 text-left hover:bg-black/[0.03]"
              :class="seleccionada === c.id_conversacion ? 'bg-violet-50' : ''"
              :aria-current="seleccionada === c.id_conversacion ? 'true' : undefined"
              @click="abrir(c.id_conversacion)"
            >
              <span
                v-if="c.es_cliente"
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-violet-100 text-sidebar-activo"
                title="Cliente registrado"
              >
                <Icon icon="tabler:building-store" width="20" height="20" aria-hidden="true" />
              </span>
              <span
                v-else
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-slate-200 text-sm font-bold text-heading"
                aria-hidden="true"
              >
                {{ iniciales(c.nombre) }}
              </span>
              <span class="min-w-0 flex-1">
                <span class="flex items-center gap-2">
                  <span class="truncate text-sm font-semibold text-heading">{{ c.nombre }}</span>
                  <span v-if="c.ultimo_mensaje" class="ml-auto shrink-0 text-xs text-body">
                    {{ cuando(c.ultimo_mensaje.enviado_en) }}
                  </span>
                </span>
                <span class="flex items-center gap-2">
                  <span class="truncate text-xs text-body">{{
                    vistaPrevia(c.ultimo_mensaje)
                  }}</span>
                  <UiBadge
                    v-if="etapaComercial(c)"
                    class="shrink-0"
                    :text="etapaComercial(c)!.texto"
                    :color="etapaComercial(c)!.color"
                  />
                  <span
                    v-if="c.no_leidos"
                    class="ml-auto flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-red-500 px-1.5 text-[11px] font-bold text-white"
                    :aria-label="`${c.no_leidos} sin leer`"
                  >
                    {{ c.no_leidos }}
                  </span>
                </span>
              </span>
            </button>
          </li>
        </ul>
      </div>
    </aside>

    <!-- Conversación abierta (RN-56 a RN-58, D-43, D-44) -->
    <section
      class="relative min-h-0 flex-col"
      :class="compacta ? (seleccionada ? 'flex flex-1' : 'hidden') : 'flex'"
      aria-label="Conversación"
      @dragover.prevent="arrastrando = puedeAdjuntar"
      @dragleave.self="arrastrando = false"
      @drop.prevent="onSoltar"
    >
      <!-- D-46: arrastrar y soltar un archivo sobre el chat -->
      <div
        v-if="arrastrando"
        class="pointer-events-none absolute inset-2 z-20 flex items-center justify-center rounded-xl border-2 border-dashed border-sidebar-activo bg-violet-50/90 text-sm font-semibold text-sidebar-activo"
      >
        Suelta el archivo para mandarlo
      </div>
      <p v-if="!seleccionada" class="m-auto text-sm text-body">Elige una conversación.</p>
      <p v-else-if="cargandoDetalle" class="m-auto text-sm text-body">Cargando…</p>
      <div v-else-if="errorDetalle" class="p-4">
        <UiAlert variant="error">{{ errorDetalle }}</UiAlert>
      </div>

      <template v-else-if="detalle">
        <header class="flex items-center gap-2 border-b border-default px-3 py-2">
          <button
            v-if="compacta"
            type="button"
            class="rounded-lg p-1 text-body hover:bg-black/5"
            aria-label="Volver a la lista"
            @click="cerrar"
          >
            <Icon icon="tabler:arrow-left" width="18" height="18" aria-hidden="true" />
          </button>
          <span
            v-if="detalle.es_cliente"
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-violet-100 text-sidebar-activo"
            aria-hidden="true"
          >
            <Icon icon="tabler:building-store" width="18" height="18" />
          </span>
          <span
            v-else
            class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-slate-200 text-xs font-bold text-heading"
            aria-hidden="true"
          >
            {{ iniciales(detalle.nombre) }}
          </span>
          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold text-heading">{{ detalle.nombre }}</p>
            <p
              class="truncate text-xs"
              :class="detalle.ventana_abierta ? 'text-green-700' : 'text-body'"
            >
              {{ estadoVentana }}
            </p>
          </div>
          <UiBadge
            v-if="detalle.pide_persona && detalle.motivo_persona === 'sin_saldo'"
            text="Sin saldo de envíos"
            color="red"
          />
          <UiBadge v-else-if="detalle.pide_persona" text="Pide persona" color="red" />
          <UiBadge v-if="detalle.pide_llamada" text="📞 Pide llamada" color="orange" />
          <UiBadge
            v-if="etapaComercial(detalle)"
            :text="etapaComercial(detalle)!.texto"
            :color="etapaComercial(detalle)!.color"
          />
          <template v-if="detalle.telefono">
            <a
              v-if="esTactil"
              :href="`tel:+${detalle.telefono}`"
              class="rounded-lg p-1.5 text-body hover:bg-black/5"
              aria-label="Llamar"
            >
              <Icon icon="tabler:phone" width="18" height="18" aria-hidden="true" />
            </a>
            <button
              v-else
              type="button"
              class="rounded-lg p-1.5 text-body hover:bg-black/5"
              :aria-label="copiado ? 'Número copiado' : 'Copiar el número'"
              :title="copiado ? 'Copiado' : `Copiar +${detalle.telefono}`"
              @click="copiarNumero"
            >
              <Icon
                :icon="copiado ? 'tabler:check' : 'tabler:phone'"
                width="18"
                height="18"
                aria-hidden="true"
              />
            </button>
          </template>
          <button
            type="button"
            class="rounded-lg p-1.5 hover:bg-black/5"
            :class="infoAbierta ? 'text-sidebar-activo' : 'text-body'"
            aria-label="Datos del cliente"
            :aria-expanded="infoAbierta"
            @click="infoAbierta = !infoAbierta"
          >
            <Icon icon="tabler:info-circle" width="18" height="18" aria-hidden="true" />
          </button>
        </header>

        <!-- D-43 (nota del 2026-12-18): "Volver al bot" a la vista mientras el bot está en pausa. -->
        <div
          v-if="!soloLectura && (botPausadoHasta || detalle.pide_persona)"
          class="flex items-center gap-2 border-b border-default bg-amber-50 px-3 py-1.5"
        >
          <Icon
            icon="tabler:robot-off"
            width="16"
            height="16"
            class="shrink-0 text-amber-700"
            aria-hidden="true"
          />
          <span class="min-w-0 flex-1 truncate text-xs text-amber-900">
            {{ botPausadoHasta ? `Bot en pausa hasta las ${botPausadoHasta}` : 'Bot en pausa' }}
          </span>
          <button
            type="button"
            class="shrink-0 rounded-full bg-sidebar-activo px-3 py-1 text-xs font-semibold text-white hover:opacity-90 disabled:opacity-50"
            :disabled="devolviendo"
            @click="devolverAlBot"
          >
            {{ devolviendo ? 'Volviendo…' : 'Volver al bot' }}
          </button>
        </div>

        <!-- ⓘ: datos del cliente, sus pedidos y "Devolver al bot" (D-43) -->
        <div
          v-if="infoAbierta"
          class="absolute inset-x-0 top-[3.25rem] z-10 border-b border-default bg-white px-4 py-3 shadow-md"
        >
          <p class="text-sm font-semibold text-heading">{{ detalle.nombre }}</p>
          <p v-if="detalle.telefono" class="text-xs text-body">+{{ detalle.telefono }}</p>
          <p class="text-xs text-body">
            {{ detalle.es_cliente ? 'Cliente registrado' : 'No es cliente registrado' }}
          </p>
          <div v-if="detalle.pedidos.length" class="mt-2 flex flex-wrap gap-1">
            <span
              v-for="p in detalle.pedidos"
              :key="p.id_pedido"
              class="rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-700"
            >
              {{ p.numero_pedido }} · {{ faseDe(p.estado) }}
            </span>
          </div>
          <p v-else class="mt-2 text-xs text-body">Sin pedidos por WhatsApp.</p>
          <div v-if="botPausadoHasta || detalle.pide_persona" class="mt-3 flex items-center gap-2">
            <span v-if="botPausadoHasta" class="text-xs text-body">
              Bot en pausa hasta las {{ botPausadoHasta }}
            </span>
            <button
              v-if="!soloLectura"
              type="button"
              class="ml-auto rounded-full border border-sidebar-activo px-3 py-1 text-xs font-semibold text-sidebar-activo hover:bg-violet-50 disabled:opacity-50"
              :disabled="devolviendo"
              @click="devolverAlBot"
            >
              Devolver al bot
            </button>
          </div>
        </div>

        <div ref="historialRef" class="flex-1 space-y-2 overflow-y-auto bg-[#efeae2] px-3 py-3">
          <div
            v-for="m in detalle.mensajes"
            :key="m.id_mensaje"
            class="flex"
            :class="m.autor === 'cliente' ? 'justify-start' : 'justify-end'"
          >
            <div
              class="max-w-[80%] rounded-2xl px-3 py-2 text-sm shadow-sm"
              :class="{
                'bg-white text-heading': m.autor === 'cliente',
                'bg-emerald-50 text-heading': m.autor === 'bot' || m.autor === 'agente',
                'bg-[#d9fdd3] text-heading': m.autor === 'persona',
                'bg-amber-50 text-heading': m.autor === 'aviso',
              }"
            >
              <p class="mb-0.5 text-[11px] font-semibold uppercase tracking-wide text-body">
                {{
                  m.autor === 'persona' && m.nombre_usuario
                    ? m.nombre_usuario
                    : autorEtiqueta[m.autor]
                }}
                <span v-if="m.folio"> · {{ m.folio }}</span>
              </p>
              <!-- spec 031 v1.10, RN-147: el audio se escucha aquí y debajo va lo que dijo -->
              <template v-if="m.archivo && m.tipo === 'audio'">
                <audio
                  v-if="m.archivo.estado === 'listo'"
                  :src="urlDe(m.archivo)"
                  controls
                  preload="none"
                  class="h-10 w-64 max-w-full"
                >
                  Tu navegador no puede reproducir este audio.
                </audio>
                <p v-else-if="m.archivo.estado === 'descargando'" class="italic opacity-70">
                  🎤 Descargando audio…
                </p>
                <p v-else-if="m.archivo.estado === 'borrado'" class="italic opacity-70">
                  (audio borrado)
                </p>
                <p v-else class="italic opacity-70">🎤 No se pudo descargar el audio.</p>
                <p v-if="m.texto" class="mt-1 whitespace-pre-line break-words">
                  <span class="text-[11px] font-semibold uppercase tracking-wide text-body"
                    >Dijo:</span
                  >
                  {{ m.texto }}
                </p>
                <p v-else-if="m.audio_estado === 'LARGO'" class="mt-1 text-xs italic opacity-70">
                  Dura más de 2 minutos: no se pasó a texto.
                </p>
                <p v-else-if="m.audio_estado === 'VACIO'" class="mt-1 text-xs italic opacity-70">
                  No se escuchó a nadie hablar.
                </p>
                <p v-else-if="m.audio_estado === 'FALLO'" class="mt-1 text-xs italic opacity-70">
                  No se pudo pasar a texto.
                </p>
              </template>
              <!-- D-47: imágenes en miniatura que se agrandan; documentos con nombre y descarga -->
              <template v-else-if="m.archivo">
                <button
                  v-if="m.archivo.estado === 'listo' && m.tipo === 'image'"
                  type="button"
                  class="block overflow-hidden rounded-lg"
                  aria-label="Ver la imagen en grande"
                  @click="imagenGrande = urlDe(m.archivo)"
                >
                  <img
                    :src="urlDe(m.archivo)"
                    :alt="m.texto ?? 'Imagen'"
                    class="max-h-48 w-auto max-w-full object-cover"
                    loading="lazy"
                  />
                </button>
                <a
                  v-else-if="m.archivo.estado === 'listo'"
                  :href="urlDe(m.archivo, true)"
                  class="flex items-center gap-2 rounded-lg bg-black/5 px-2 py-2 hover:bg-black/10"
                >
                  <Icon icon="tabler:receipt" width="20" height="20" aria-hidden="true" />
                  <span class="min-w-0 flex-1">
                    <span class="block truncate font-semibold">{{
                      m.archivo.nombre ?? 'Documento'
                    }}</span>
                    <span class="block text-[11px] text-body">{{ tamano(m.archivo.bytes) }}</span>
                  </span>
                  <Icon icon="tabler:download" width="18" height="18" aria-hidden="true" />
                </a>
                <p v-else-if="m.archivo.estado === 'descargando'" class="italic opacity-70">
                  {{ m.tipo === 'image' ? 'Descargando imagen…' : 'Descargando documento…' }}
                </p>
                <p v-else-if="m.archivo.estado === 'borrado'" class="italic opacity-70">
                  (archivo borrado)
                </p>
                <p v-else class="italic opacity-70">No se pudo descargar el archivo.</p>
                <p v-if="m.texto" class="mt-1 whitespace-pre-line break-words">{{ m.texto }}</p>
              </template>
              <p v-else-if="m.borrado" class="italic opacity-70">(texto borrado)</p>
              <a
                v-else-if="m.mapa_url"
                :href="m.mapa_url"
                target="_blank"
                rel="noopener"
                class="underline"
              >
                📍 Ver ubicación en el mapa
              </a>
              <p v-else-if="m.boton" class="whitespace-pre-line">🔘 {{ m.texto ?? m.boton }}</p>
              <p v-else-if="m.texto" class="whitespace-pre-line break-words">{{ m.texto }}</p>
              <p v-else class="italic opacity-70">({{ m.tipo }})</p>
              <!-- spec tenant/047 v1.4: respaldo del agente y su Ver detalle -->
              <div v-if="m.agente" class="mt-1 text-[11px] text-body">
                <span v-if="m.agente.resultado === 'respaldo'">respaldo del agente</span>
                <template v-if="m.agente.primero">
                  <span v-if="m.agente.resultado === 'respaldo'"> · </span>
                  <button
                    type="button"
                    class="font-semibold underline hover:text-heading"
                    :aria-expanded="detallesAbiertos.has(m.id_mensaje)"
                    @click="alternarDetalle(m.id_mensaje)"
                  >
                    {{ detallesAbiertos.has(m.id_mensaje) ? 'Ocultar detalle' : 'Ver detalle' }}
                  </button>
                  <div
                    v-if="detallesAbiertos.has(m.id_mensaje)"
                    class="mt-1 space-y-1 rounded-lg bg-white/80 p-2 text-xs text-heading"
                  >
                    <p v-if="m.agente.motivo" class="font-semibold">{{ m.agente.motivo }}</p>
                    <ul v-if="m.agente.herramientas.length" class="space-y-0.5">
                      <li v-for="(h, i) in m.agente.herramientas" :key="i">
                        <span :class="h.ok ? 'text-green-700' : 'text-red-600'">{{
                          h.ok ? '✓' : '✗'
                        }}</span>
                        {{ h.nombre }}
                      </li>
                    </ul>
                    <p v-else-if="!m.agente.motivo" class="text-body">
                      Contestó sin consultar nada.
                    </p>
                    <ul
                      v-if="m.agente.objetivos.length"
                      class="space-y-0.5 border-t border-gray-100 pt-1"
                    >
                      <li v-for="(o, i) in m.agente.objetivos" :key="i">
                        🎯 {{ o.descripcion }} · {{ estadoObjetivo[o.estado] ?? o.estado }}
                      </li>
                    </ul>
                    <p class="text-body">
                      {{ m.agente.segundos }} s · USD {{ m.agente.costo_usd.toFixed(4) }}
                    </p>
                  </div>
                </template>
              </div>
              <p class="mt-1 text-right text-[11px] text-body">
                {{ cuando(m.enviado_en) }}
                <template v-if="m.autor !== 'cliente'">
                  <span v-if="m.estado_envio === 'failed'" class="font-semibold text-red-600">
                    · no entregado
                  </span>
                  <span
                    v-else-if="m.estado_envio === 'read'"
                    class="text-sky-500"
                    aria-label="Leído"
                  >
                    ✓✓
                  </span>
                  <span v-else-if="m.estado_envio === 'delivered'" aria-label="Entregado">✓✓</span>
                  <span v-else-if="m.estado_envio === 'sent'" aria-label="Enviado">✓</span>
                </template>
              </p>
            </div>
          </div>
        </div>

        <!-- RN-57: solo dentro de las 24 horas. RN-16: el espectador no escribe. -->
        <div class="border-t border-default p-3">
          <p v-if="soloLectura" class="text-xs text-body">Modo espectador: solo lectura.</p>
          <UiAlert v-else-if="!detalle.ventana_abierta" variant="warning">
            Pasaron más de 24 horas desde el último mensaje del cliente. WhatsApp no deja escribirle
            hasta que vuelva a escribir.
          </UiAlert>
          <form v-else @submit.prevent="enviar">
            <UiAlert v-if="errorEnvio" variant="error" class="mb-2">{{ errorEnvio }}</UiAlert>
            <!-- D-45: vista previa del archivo con ✕; el texto va como pie -->
            <div
              v-if="adjunto"
              class="mb-2 flex items-center gap-3 rounded-lg border border-default bg-slate-50 p-2"
            >
              <img
                v-if="vistaAdjunto"
                :src="vistaAdjunto"
                alt="Vista previa"
                class="h-14 w-14 rounded object-cover"
              />
              <Icon
                v-else
                icon="tabler:receipt"
                width="28"
                height="28"
                class="text-body"
                aria-hidden="true"
              />
              <span class="min-w-0 flex-1">
                <span class="block truncate text-sm font-semibold text-heading">{{
                  adjunto.name
                }}</span>
                <span class="block text-xs text-body">
                  {{ tamano(adjunto.size) }} · lo que escribas va como pie
                </span>
              </span>
              <button
                type="button"
                class="rounded-full p-1 text-body hover:bg-black/5"
                aria-label="Quitar el archivo"
                @click="quitarAdjunto"
              >
                <Icon icon="tabler:x" width="16" height="16" aria-hidden="true" />
              </button>
            </div>
            <div class="flex items-end gap-2">
              <input
                ref="selectorRef"
                type="file"
                class="hidden"
                :accept="ACEPTA"
                @change="onElegirArchivo"
              />
              <button
                type="button"
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-body hover:bg-black/5"
                aria-label="Adjuntar un archivo"
                title="Adjuntar imagen o documento"
                @click="selectorRef?.click()"
              >
                <Icon icon="tabler:paperclip" width="20" height="20" aria-hidden="true" />
              </button>
              <label :for="idRespuesta" class="sr-only">Respuesta</label>
              <textarea
                :id="idRespuesta"
                ref="campoRef"
                v-model="respuesta"
                rows="2"
                maxlength="4096"
                placeholder="Escribe un mensaje… (Enter envía, Shift+Enter cambia de línea)"
                class="min-h-[2.75rem] flex-1 resize-none rounded-lg border border-default px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-sidebar-activo"
                @keydown="onTeclaRespuesta"
                @paste="onPegar"
              />
              <button
                type="submit"
                class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-whatsapp text-white transition-opacity disabled:opacity-40"
                :disabled="!respuesta.trim() && !adjunto"
                aria-label="Enviar"
              >
                <Icon icon="tabler:send" width="18" height="18" aria-hidden="true" />
              </button>
            </div>
            <p class="mt-1 text-xs text-body">
              {{
                pendientes > 0
                  ? 'Enviando…'
                  : 'Al contestar, el bot se pausa 2 horas. Puedes pegar o arrastrar una imagen.'
              }}
            </p>
          </form>
        </div>
      </template>
    </section>

    <!-- D-47: la imagen en grande. En el body: la ventana agrandada del chat tiene transform -->
    <Teleport to="body">
      <div
        v-if="imagenGrande"
        class="fixed inset-0 z-[60] flex items-center justify-center bg-black/80 p-6"
        role="dialog"
        aria-modal="true"
        aria-label="Imagen"
        @click="imagenGrande = null"
      >
        <img :src="imagenGrande" alt="Imagen" class="max-h-full max-w-full rounded-lg shadow-2xl" />
        <button
          type="button"
          class="absolute right-4 top-4 rounded-full bg-white/15 p-2 text-white hover:bg-white/25"
          aria-label="Cerrar la imagen"
          @click.stop="imagenGrande = null"
        >
          <Icon icon="tabler:x" width="20" height="20" aria-hidden="true" />
        </button>
      </div>
    </Teleport>
  </div>
</template>

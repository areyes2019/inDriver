<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import axios from 'axios'
import { usePanelStore, type ConductorActivo, type MensajeGeneral } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * La tarjeta del repartidor que abre el clic en su globo (spec tenant/047 v1.10, RN-MD-20 a
 * RN-MD-27; spec tenant/033 v1.1, D-10): nombre, estado, la conversación general de hoy y la caja
 * para escribirle. Conserva "Modificar ruta" del menú de la gotita (spec tenant/046, §12).
 *
 * Vive dentro del globito de Google (`MapaConductores` la teletransporta ahí). Se cierra con su ✕,
 * un clic en el mapa (los dos los atiende Google), un clic fuera o Esc.
 */
const props = defineProps<{
  conductor: ConductorActivo
  /** Envíos del repartidor que se pueden modificar; vacío si no aplica o no tiene permiso. */
  envios: { id_pedido: number; numero_pedido: string }[]
}>()

const emit = defineEmits<{ cerrar: []; modificarRuta: [idPedido: number] }>()

const panel = usePanelStore()
const auth = useTenantAuthStore()

const raiz = ref<HTMLElement | null>(null)
const lista = ref<HTMLElement | null>(null)

const mensajes = computed<MensajeGeneral[]>(
  () => panel.mensajesGenerales.get(props.conductor.id_conductor) ?? [],
)
const cargando = computed(() => !panel.mensajesGenerales.has(props.conductor.id_conductor))

/** RN-MD-20: "Libre" o "En viaje · PED-000123". */
const estado = computed(() =>
  props.conductor.pedido_asignado
    ? `En viaje · ${props.conductor.pedido_asignado.numero_pedido}`
    : 'Libre',
)

/** RN-MD-23: el espectador mira sin escribir. */
const puedeEscribir = computed(() => !auth.esEspectador)

function autor(mensaje: MensajeGeneral): string {
  if (mensaje.origen === 'REPARTIDOR') return 'Repartidor'
  return mensaje.nombre_usuario ? `Despacho · ${mensaje.nombre_usuario}` : 'Despacho'
}

function hora(fecha: string | null): string {
  if (!fecha) return ''
  return new Date(fecha).toLocaleTimeString('es-MX', { hour: 'numeric', minute: '2-digit' })
}

const texto = ref('')
const enviando = ref(false)
const error = ref('')

watch(
  () => props.conductor.id_conductor,
  () => {
    texto.value = ''
    error.value = ''
  },
)

async function enviar() {
  const limpio = texto.value.trim()
  if (limpio === '' || enviando.value) return

  enviando.value = true
  error.value = ''
  try {
    await panel.escribirMensajeGeneral(props.conductor.id_conductor, limpio)
    texto.value = ''
  } catch (err) {
    const datos = axios.isAxiosError(err)
      ? (err.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined)
      : undefined
    error.value = datos?.errors?.texto?.[0] ?? datos?.message ?? 'No se pudo enviar el mensaje.'
  } finally {
    enviando.value = false
  }
}

/** Lo último a la vista cuando llega algo nuevo. */
watch(
  () => mensajes.value.length,
  async () => {
    await nextTick()
    if (lista.value) lista.value.scrollTop = lista.value.scrollHeight
  },
  { immediate: true },
)

/** RN-MD-21: Esc y clic fuera cierran. El clic en otro globo abre su tarjeta enseguida. */
function alTeclear(evento: KeyboardEvent) {
  if (evento.key === 'Escape') emit('cerrar')
}
function alPresionar(evento: PointerEvent) {
  const objetivo = evento.target as Node | null
  // El globito de Google envuelve la tarjeta con su ✕: lo que pase dentro no cuenta como "fuera".
  const globito = raiz.value?.closest('.gm-style-iw-c') ?? raiz.value
  if (objetivo && globito && !globito.contains(objetivo)) emit('cerrar')
}

onMounted(() => {
  document.addEventListener('keydown', alTeclear)
  document.addEventListener('pointerdown', alPresionar, true)
})
onBeforeUnmount(() => {
  document.removeEventListener('keydown', alTeclear)
  document.removeEventListener('pointerdown', alPresionar, true)
})
</script>

<template>
  <section
    ref="raiz"
    class="flex w-72 flex-col gap-2 text-sm"
    :aria-label="`Repartidor ${conductor.nombre}`"
    data-testid="tarjeta-conductor"
  >
    <header class="flex items-center gap-2 pr-6">
      <span
        class="h-3 w-3 shrink-0 rounded-full"
        :style="{ backgroundColor: conductor.color }"
        aria-hidden="true"
      />
      <div class="min-w-0">
        <p class="truncate font-semibold text-heading">{{ conductor.nombre }}</p>
        <p class="text-xs text-body">{{ estado }}</p>
      </div>
    </header>

    <div v-if="envios.length" class="flex flex-col gap-1">
      <button
        v-for="envio in envios"
        :key="envio.id_pedido"
        type="button"
        class="rounded-lg border border-default bg-slate-50 px-2 py-1.5 text-left text-xs font-medium text-heading hover:bg-slate-100"
        @click="emit('modificarRuta', envio.id_pedido)"
      >
        {{ envios.length === 1 ? 'Modificar ruta' : `Modificar ruta #${envio.numero_pedido}` }}
      </button>
    </div>

    <div class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2">
      <p class="text-xs font-semibold text-amber-800">Mensajes de hoy</p>
      <p v-if="cargando" class="mt-1 text-xs text-body">Cargando…</p>
      <p v-else-if="mensajes.length === 0" class="mt-1 text-xs text-body">Sin mensajes hoy.</p>
      <ul
        v-else
        ref="lista"
        class="mt-1 flex max-h-48 flex-col gap-1 overflow-y-auto"
        aria-live="polite"
      >
        <li
          v-for="mensaje in mensajes"
          :key="mensaje.id_mensaje"
          class="text-heading"
          :class="mensaje.origen === 'DESPACHADOR' ? 'pl-4' : ''"
        >
          <span class="text-xs text-body">
            {{ hora(mensaje.created_at) }} · {{ autor(mensaje) }}
            <span
              v-if="mensaje.origen === 'DESPACHADOR' && mensaje.visto_en"
              class="font-semibold text-sky-600"
              :title="`Visto a las ${hora(mensaje.visto_en)}`"
              aria-label="Visto"
              >✓✓</span
            >
          </span>
          <span class="block whitespace-pre-line">{{ mensaje.texto }}</span>
        </li>
      </ul>

      <form v-if="puedeEscribir" class="mt-2 flex items-end gap-2" @submit.prevent="enviar">
        <textarea
          v-model="texto"
          rows="1"
          maxlength="500"
          placeholder="Escribir al repartidor…"
          aria-label="Escribir al repartidor"
          class="min-h-9 flex-1 resize-none rounded-lg border border-default bg-white px-2 py-1.5 text-sm text-heading focus:ring-2 focus:ring-accent focus:outline-none"
          @keydown.enter.exact.prevent="enviar"
        />
        <button
          type="submit"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-sidebar-activo text-white disabled:opacity-50"
          :disabled="enviando || texto.trim() === ''"
          aria-label="Enviar al repartidor"
        >
          <Icon icon="tabler:send" width="16" height="16" aria-hidden="true" />
        </button>
      </form>
      <p v-if="error" class="mt-1 text-xs text-red-600" role="alert">{{ error }}</p>
    </div>
  </section>
</template>

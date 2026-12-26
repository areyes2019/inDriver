<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { Icon } from '@iconify/vue'
import CajaMensajeRepartidor from '@/components/panel/CajaMensajeRepartidor.vue'
import MensajesGeneralesLista from '@/components/panel/MensajesGeneralesLista.vue'
import { useMensajesRepartidoresStore } from '@/stores/mensajesRepartidores'
import { usePanelStore } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { activarSonido, sonidoBloqueado } from '@/lib/tonoMensaje'
import type { ConversacionRepartidor } from '@/lib/mensajesRepartidores'

/**
 * El botón 💬 de la barra superior (spec tenant/047 v1.11, RN-MD-40 a RN-MD-45): cuántas respuestas
 * de repartidores nadie ha abierto y, al tocarlo, la lista de quién escribió hoy.
 *
 * Un repartidor conectado se abre en su tarjeta del mapa (en el Panel; desde otra pantalla, lleva al
 * Panel). Uno sin globo se lee aquí mismo y, desde la v1.12, también se le escribe (RN-MD-54). Las
 * respuestas siguen sin sonido (D-65); solo suena cuando el repartidor escribe primero (D-70), y si
 * el navegador lo bloquea se enseña "Toca para activar el sonido" (RN-MD-53).
 */
const store = useMensajesRepartidoresStore()
const panel = usePanelStore()
const auth = useTenantAuthStore()
const route = useRoute()
const router = useRouter()

/** RN-MD-23: el espectador mira sin escribir. */
const puedeEscribir = computed(() => !auth.esEspectador)

function enviarAAbierta(texto: string): Promise<void> {
  return store.abierta === null ? Promise.resolve() : store.escribir(store.abierta, texto)
}

const abierto = ref(false)
const raiz = ref<HTMLElement>()

const enPanel = computed(() => route.name === 'tenant-panel')

const abiertaInfo = computed<ConversacionRepartidor | null>(
  () => store.conversaciones.find((c) => c.id_conductor === store.abierta) ?? null,
)

const etiqueta = computed(() =>
  store.sinLeer
    ? `Mensajes de repartidores (${store.sinLeer} sin leer)`
    : 'Mensajes de repartidores',
)

function alternar() {
  abierto.value = !abierto.value
  if (abierto.value) {
    store.cerrar()
    void store.cargar()
  }
}

function cerrarMenu() {
  abierto.value = false
  store.cerrar()
}

/** En el Panel manda el mapa en vivo; fuera de él, lo que dijo el servidor al cargar la lista. */
function tieneGlobo(conversacion: ConversacionRepartidor): boolean {
  return enPanel.value ? panel.conductores.has(conversacion.id_conductor) : conversacion.conectado
}

/** RN-MD-42 y RN-MD-43. */
function elegir(conversacion: ConversacionRepartidor) {
  if (!tieneGlobo(conversacion)) {
    void store.abrir(conversacion.id_conductor)
    return
  }

  cerrarMenu()
  if (enPanel.value) {
    panel.enfocarConductor(conversacion.id_conductor)
    void panel.abrirTarjeta(conversacion.id_conductor)
    return
  }
  void router.push({
    name: 'tenant-panel',
    params: { slug: route.params.slug },
    query: { repartidor: String(conversacion.id_conductor) },
  })
}

function hora(fecha: string | null): string {
  if (!fecha) return ''
  return new Date(fecha).toLocaleTimeString('es-MX', { hour: 'numeric', minute: '2-digit' })
}

function onTecla(evento: KeyboardEvent) {
  if (evento.key === 'Escape' && abierto.value) cerrarMenu()
}

function onPuntero(evento: PointerEvent) {
  if (abierto.value && !raiz.value?.contains(evento.target as Node)) cerrarMenu()
}

onMounted(() => {
  document.addEventListener('keydown', onTecla)
  document.addEventListener('pointerdown', onPuntero)
})

onBeforeUnmount(() => {
  document.removeEventListener('keydown', onTecla)
  document.removeEventListener('pointerdown', onPuntero)
})
</script>

<template>
  <div ref="raiz" class="relative">
    <button
      type="button"
      class="relative flex h-10 w-10 items-center justify-center rounded-full transition-colors hover:bg-white/10 focus:outline-none focus-visible:ring-2 focus-visible:ring-white/70"
      :aria-label="etiqueta"
      :aria-expanded="abierto"
      aria-haspopup="dialog"
      title="Mensajes de repartidores"
      data-testid="boton-mensajes-repartidores"
      @click="alternar"
    >
      <Icon icon="tabler:message-circle" width="26" height="26" aria-hidden="true" />
      <span
        v-if="store.sinLeer"
        aria-hidden="true"
        class="absolute right-0.5 top-0.5 inline-flex h-4 min-w-4 items-center justify-center rounded-full bg-red-600 px-1 text-[10px] font-semibold leading-none text-white"
        >{{ store.sinLeer }}</span
      >
    </button>

    <!-- v1.12, RN-MD-53: el navegador no dejó sonar el tono -->
    <button
      v-if="sonidoBloqueado"
      type="button"
      class="absolute right-0 top-full z-[54] mt-1 whitespace-nowrap rounded-full bg-white px-2.5 py-1 text-xs font-medium text-heading shadow-md hover:bg-slate-50"
      data-testid="activar-sonido"
      @click="activarSonido(true)"
    >
      <Icon icon="tabler:volume" width="14" height="14" class="inline align-[-2px]" aria-hidden="true" />
      Toca para activar el sonido
    </button>

    <div
      v-if="abierto"
      role="dialog"
      aria-label="Mensajes de repartidores"
      class="fixed inset-x-2 top-(--alto-barra) z-[55] mt-2 rounded-lg border border-default bg-white p-2 text-sm text-heading shadow-xl sm:absolute sm:inset-x-auto sm:right-0 sm:top-full sm:w-80"
    >
      <!-- RN-MD-43: la conversación de quien ya no tiene globo, solo para leer -->
      <template v-if="store.abierta !== null">
        <div class="flex items-center gap-2 border-b border-default px-1 pb-2">
          <button
            type="button"
            class="flex h-7 w-7 items-center justify-center rounded-full hover:bg-black/5"
            aria-label="Volver a la lista"
            @click="store.cerrar()"
          >
            <Icon icon="tabler:arrow-left" width="18" height="18" aria-hidden="true" />
          </button>
          <span
            v-if="abiertaInfo"
            class="h-3 w-3 shrink-0 rounded-full"
            :style="{ backgroundColor: abiertaInfo.color }"
            aria-hidden="true"
          />
          <span class="truncate font-semibold">{{ abiertaInfo?.nombre ?? 'Repartidor' }}</span>
        </div>
        <div class="px-1 pt-1">
          <MensajesGeneralesLista :mensajes="store.mensajesAbierta" />
          <!-- v1.12, RN-MD-54 y D-71: también a quien está desconectado; le llega por push -->
          <template v-if="puedeEscribir">
            <CajaMensajeRepartidor :id-conductor="store.abierta" :enviar="enviarAAbierta" />
            <p class="mt-1 text-xs text-body">
              Está desconectado: le llega como notificación y verás ✓✓ cuando abra la app.
            </p>
          </template>
        </div>
      </template>

      <template v-else>
        <p class="border-b border-default px-1 pb-2 font-semibold">Mensajes de repartidores · hoy</p>
        <p v-if="!store.cargada" class="px-1 py-3 text-xs text-body">Cargando…</p>
        <p v-else-if="store.conversaciones.length === 0" class="px-1 py-3 text-xs text-body">
          Hoy no hay mensajes con repartidores.
        </p>
        <ul v-else class="max-h-80 overflow-y-auto">
          <li v-for="conversacion in store.conversaciones" :key="conversacion.id_conductor">
            <button
              type="button"
              class="flex w-full items-start gap-2 rounded-md px-1 py-2 text-left hover:bg-black/5"
              @click="elegir(conversacion)"
            >
              <span
                class="mt-1 h-3 w-3 shrink-0 rounded-full"
                :style="{ backgroundColor: conversacion.color }"
                aria-hidden="true"
              />
              <span class="min-w-0 flex-1">
                <span class="flex items-baseline gap-2">
                  <span
                    class="truncate"
                    :class="conversacion.sin_leer ? 'font-semibold' : 'font-medium'"
                    >{{ conversacion.nombre }}</span
                  >
                  <span v-if="!tieneGlobo(conversacion)" class="shrink-0 text-xs text-body"
                    >desconectado</span
                  >
                  <span class="ml-auto shrink-0 text-xs text-body"
                    >{{ hora(conversacion.ultimo.created_at)
                    }}<template v-if="conversacion.ultimo.numero_pedido">
                      · {{ conversacion.ultimo.numero_pedido }}</template
                    ></span
                  >
                </span>
                <span class="block truncate text-xs text-body">
                  {{ conversacion.ultimo.origen === 'DESPACHADOR' ? 'Despacho: ' : ''
                  }}{{ conversacion.ultimo.texto }}
                </span>
              </span>
              <span
                v-if="conversacion.sin_leer"
                class="mt-0.5 inline-flex h-5 min-w-5 shrink-0 items-center justify-center rounded-full bg-red-600 px-1.5 text-xs font-semibold text-white"
                :aria-label="`${conversacion.sin_leer} sin leer`"
                >{{ conversacion.sin_leer }}</span
              >
            </button>
          </li>
        </ul>
      </template>
    </div>
  </div>
</template>

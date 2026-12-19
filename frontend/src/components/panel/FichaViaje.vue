<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { Icon } from '@iconify/vue'
import http from '@/lib/http'
import type { ViajeEnTurno } from '@/stores/panel'
import { coloniaOTramo } from '@/lib/colonia'
import { faseDe } from '@/lib/estadosPedido'
import { precioDe, quienEnvia } from '@/lib/textoViaje'
import { colorDeEstado, destinoDelEta } from '@/lib/viajesTomados'
import HitosViaje from '@/components/panel/HitosViaje.vue'

/**
 * Ficha del viaje seleccionado en Viajes tomados (spec tenant/047, D-34 a D-36): folio, estado,
 * repartidor con su celular, de dónde a dónde, precio, ETA y los hitos. Lee el viaje del store, así
 * que avanza sola con cada evento.
 *
 * spec 047 v1.3 (D-51 a D-53): las indicaciones y la conversación van solo en "Ver detalle"; el
 * botón muestra 📝 N mientras haya notas sin ver.
 */
const props = defineProps<{ viaje: ViajeEnTurno }>()

const emit = defineEmits<{ verDetalle: [viaje: ViajeEnTurno] }>()

const slug = useRoute().params.slug as string

// ---------------------------------------------------------------------------------------------
// ETA (D-36, RN-09): solo de este viaje y una vez por minuto; el servidor lo guarda 60 segundos.
// ---------------------------------------------------------------------------------------------

/** `undefined` mientras se pide por primera vez; `null` si no hay ETA. */
const minutos = ref<number | null | undefined>(undefined)
let reloj: ReturnType<typeof setInterval> | undefined

const destino = computed(() => destinoDelEta(props.viaje.estado))

async function pedirEta(idPedido: number) {
  try {
    const { data } = await http.get(`/t/${slug}/pedidos/${idPedido}/eta`)
    // Mientras volvía la respuesta pudieron seleccionar otro viaje.
    if (idPedido !== props.viaje.id_pedido) return
    minutos.value = typeof data?.minutos === 'number' ? data.minutos : null
  } catch {
    if (idPedido === props.viaje.id_pedido) minutos.value = null
  }
}

watch(
  () => [props.viaje.id_pedido, destino.value] as const,
  ([idPedido, nuevoDestino], anterior) => {
    clearInterval(reloj)
    if (anterior?.[0] !== idPedido) minutos.value = undefined

    if (nuevoDestino === null) {
      minutos.value = null
      return
    }

    void pedirEta(idPedido)
    reloj = setInterval(() => void pedirEta(idPedido), 60_000)
  },
  { immediate: true },
)

onBeforeUnmount(() => clearInterval(reloj))

const textoEta = computed(() => {
  if (minutos.value === undefined) return '…'
  if (minutos.value === null) return '—'
  return minutos.value <= 1 ? 'Llegando' : `~${minutos.value} min`
})

const etiquetaEta = computed(() => {
  if (destino.value === 'recogida') return 'ETA a la recogida'
  if (destino.value === 'entrega') return 'ETA a la entrega'
  if (destino.value === 'origen') return 'ETA al origen'
  return 'ETA'
})

/** El celular escrito en grupos, como se dicta: 461 123 4567. */
const celular = computed(() => {
  const digitos = (props.viaje.conductor_celular ?? '').replace(/\D/g, '')
  return digitos.length === 10
    ? `${digitos.slice(0, 3)} ${digitos.slice(3, 6)} ${digitos.slice(6)}`
    : props.viaje.conductor_celular || null
})
</script>

<template>
  <article class="flex h-full min-h-0 flex-col gap-3 overflow-y-auto" aria-label="Ficha del viaje">
    <header class="flex items-start gap-3">
      <span
        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-amber-100 text-amber-700"
        aria-hidden="true"
      >
        <Icon icon="tabler:package" width="20" height="20" />
      </span>
      <div class="min-w-0 flex-1">
        <div class="flex flex-wrap items-center gap-2">
          <span class="text-base font-bold text-heading">#{{ viaje.numero_pedido }}</span>
          <span
            class="flex items-center gap-1.5 rounded-full bg-slate-100 px-2 py-0.5 text-xs font-semibold text-heading"
          >
            <span
              class="h-2 w-2 rounded-full"
              :class="colorDeEstado(viaje.estado)"
              aria-hidden="true"
            />
            {{ faseDe(viaje.estado) }}
          </span>
        </div>
        <p class="truncate text-sm text-body">
          {{ viaje.conductor_nombre ?? 'Sin repartidor' }}
          <template v-if="celular">
            ·
            <a
              :href="`tel:${viaje.conductor_celular}`"
              class="font-semibold text-heading hover:underline"
            >
              <Icon
                icon="tabler:phone"
                width="14"
                height="14"
                class="inline align-[-2px]"
                aria-hidden="true"
              />
              {{ celular }}
            </a>
          </template>
        </p>
      </div>
      <button
        type="button"
        class="flex shrink-0 items-center gap-1 rounded-full border border-sidebar-activo px-3 py-1 text-xs font-semibold text-sidebar-activo transition-colors hover:bg-violet-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-sidebar-activo"
        @click="emit('verDetalle', viaje)"
      >
        Ver detalle
        <span
          v-if="viaje.notas_sin_ver"
          class="rounded-full bg-amber-100 px-1.5 text-[11px] font-bold text-amber-800"
          :aria-label="`${viaje.notas_sin_ver} notas sin ver`"
          >📝 {{ viaje.notas_sin_ver }}</span
        >
        <Icon icon="tabler:chevron-right" width="14" height="14" aria-hidden="true" />
      </button>
    </header>

    <div
      class="grid grid-cols-2 items-center gap-x-3 gap-y-2 rounded-xl bg-slate-50 px-3 py-2 md:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)_auto_auto] md:gap-y-0"
    >
      <div class="min-w-0">
        <p class="text-xs text-body">Origen</p>
        <p class="truncate text-sm font-semibold text-heading">{{ quienEnvia(viaje) }}</p>
        <p class="truncate text-xs text-body" :title="viaje.direccion_recogida">
          {{ coloniaOTramo(viaje.direccion_recogida) }}
        </p>
      </div>
      <Icon
        icon="tabler:arrow-right"
        width="18"
        height="18"
        class="hidden text-body md:block"
        aria-hidden="true"
      />
      <div class="min-w-0">
        <p class="text-xs text-body">Destino</p>
        <p class="truncate text-sm font-semibold text-heading" :title="viaje.direccion_entrega">
          {{ coloniaOTramo(viaje.direccion_entrega) }}
        </p>
      </div>
      <div class="text-right">
        <p class="text-xs text-body">Precio</p>
        <p class="whitespace-nowrap text-sm font-bold text-amber-700">
          <span v-if="viaje.tarifa_nocturna" title="Tarifa nocturna" aria-label="Tarifa nocturna">
            🌙
          </span>
          {{ precioDe(viaje) }}
        </p>
      </div>
      <div class="text-right">
        <p class="whitespace-nowrap text-xs text-body">{{ etiquetaEta }}</p>
        <p class="whitespace-nowrap text-sm font-bold text-sidebar-activo" aria-live="polite">
          {{ textoEta }}
        </p>
      </div>
    </div>

    <HitosViaje :estado="viaje.estado" :hitos="viaje.hitos" />
  </article>
</template>

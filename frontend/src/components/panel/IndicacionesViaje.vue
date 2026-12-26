<script setup lang="ts">
import { computed, watch } from 'vue'
import { Icon } from '@iconify/vue'
import { usePanelStore, type ViajeEnTurno } from '@/stores/panel'

/**
 * spec tenant/047 por la 031 v1.9: lo que el despachador necesita saber de cada punto (quién
 * entrega y las indicaciones) y las notas del cliente que llegaron después de confirmar, en tiempo
 * real. Mientras se ve, las notas del cliente cuentan como vistas.
 *
 * spec 047 v1.12 (D-68, RN-MD-51): ya no hay caja "Escribir al repartidor" ni mensajes de despacho
 * o del repartidor; eso va por el chat único de su globo y del botón de mensajes.
 */
const props = defineProps<{ viaje: ViajeEnTurno }>()

const panel = usePanelStore()

watch(
  () => [props.viaje.id_pedido, props.viaje.notas_sin_ver] as const,
  ([idPedido, sinVer]) => {
    if (sinVer) void panel.verNotas(idPedido)
  },
  { immediate: true },
)

/** El teléfono escrito en grupos, como se dicta: 461 123 4567. */
const telefonoEntrega = computed(() => {
  const digitos = (props.viaje.contacto_recogida_telefono ?? '').replace(/\D/g, '')
  return digitos.length === 10
    ? `${digitos.slice(0, 3)} ${digitos.slice(3, 6)} ${digitos.slice(6)}`
    : props.viaje.contacto_recogida_telefono || null
})

/** D-72: solo las del cliente, aunque llegara otra cosa de un servidor viejo. */
const notas = computed(() => (props.viaje.notas ?? []).filter((nota) => nota.origen === 'CLIENTE'))

const hayAlgo = computed(
  () =>
    !!props.viaje.contacto_recogida_nombre ||
    !!props.viaje.referencias_recogida ||
    !!props.viaje.referencias_entrega ||
    notas.value.length > 0,
)

function hora(fecha: string | null): string {
  if (!fecha) return ''
  return new Date(fecha).toLocaleTimeString('es-MX', { hour: 'numeric', minute: '2-digit' })
}
</script>

<template>
  <section v-if="hayAlgo" class="flex flex-col gap-2 text-sm" aria-label="Indicaciones y notas">
    <div
      v-if="viaje.contacto_recogida_nombre || viaje.referencias_recogida"
      class="rounded-xl bg-slate-50 px-3 py-2"
    >
      <p class="text-xs text-body">Al recoger</p>
      <p v-if="viaje.contacto_recogida_nombre" class="font-semibold text-heading">
        Entrega: {{ viaje.contacto_recogida_nombre }}
        <template v-if="telefonoEntrega">
          ·
          <a :href="`tel:${viaje.contacto_recogida_telefono}`" class="hover:underline">
            <Icon
              icon="tabler:phone"
              width="14"
              height="14"
              class="inline align-[-2px]"
              aria-hidden="true"
            />
            {{ telefonoEntrega }}
          </a>
        </template>
      </p>
      <p v-if="viaje.referencias_recogida" class="whitespace-pre-line text-heading">
        📝 {{ viaje.referencias_recogida }}
      </p>
    </div>

    <div v-if="viaje.referencias_entrega" class="rounded-xl bg-slate-50 px-3 py-2">
      <p class="text-xs text-body">Al entregar</p>
      <p class="whitespace-pre-line text-heading">📝 {{ viaje.referencias_entrega }}</p>
    </div>

    <div v-if="notas.length" class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2">
      <p class="text-xs font-semibold text-amber-800">Notas del cliente</p>
      <ul class="mt-1 flex flex-col gap-1" aria-live="polite">
        <li v-for="(nota, i) in notas" :key="nota.id_nota ?? `n-${i}`" class="text-heading">
          <span class="text-xs text-body">{{ hora(nota.created_at) }} · Cliente</span>
          <span class="block whitespace-pre-line">{{ nota.texto }}</span>
        </li>
      </ul>
    </div>
  </section>
</template>

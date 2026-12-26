<script setup lang="ts">
import { nextTick, ref, watch } from 'vue'
import type { MensajeGeneral } from '@/stores/panel'

/**
 * Los mensajes de hoy del chat con un repartidor (spec tenant/047 v1.10, RN-MD-20 y RN-MD-26): hora,
 * el folio del viaje si lo llevaba (v1.12, RN-MD-50), quién escribió y ✓✓ en los de despacho que ya
 * vio. La usan la tarjeta del globo y, desde la v1.11, el botón 💬 de la barra para quien ya no tiene
 * globo (RN-MD-43).
 */
const props = defineProps<{
  /** `null` mientras llegan. */
  mensajes: MensajeGeneral[] | null
}>()

const lista = ref<HTMLElement | null>(null)

function autor(mensaje: MensajeGeneral): string {
  if (mensaje.origen === 'REPARTIDOR') return 'Repartidor'
  return mensaje.nombre_usuario ? `Despacho · ${mensaje.nombre_usuario}` : 'Despacho'
}

function hora(fecha: string | null): string {
  if (!fecha) return ''
  return new Date(fecha).toLocaleTimeString('es-MX', { hour: 'numeric', minute: '2-digit' })
}

/** Lo último a la vista cuando llega algo nuevo. */
watch(
  () => props.mensajes?.length ?? 0,
  async () => {
    await nextTick()
    if (lista.value) lista.value.scrollTop = lista.value.scrollHeight
  },
  { immediate: true },
)
</script>

<template>
  <p v-if="mensajes === null" class="mt-1 text-xs text-body">Cargando…</p>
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
        {{ hora(mensaje.created_at) }}
        <span v-if="mensaje.numero_pedido" class="font-medium text-heading">
          · {{ mensaje.numero_pedido }}</span
        >
        · {{ autor(mensaje) }}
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
</template>

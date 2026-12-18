<script setup lang="ts">
import { computed } from 'vue'
import { Icon } from '@iconify/vue'
import UiAyudaTutorial from '@/components/ui/UiAyudaTutorial.vue'
import { usePanelStore } from '@/stores/panel'

/**
 * Píldora con los viajes que le quedan al tenant frente a ADMIN_CENTRAL, en la barra superior junto
 * al control de la flotilla (spec tenant/047, D-05; antes flotaba sobre el mapa, spec tenant/007 y
 * tenant/027 §12). Solo se monta en el Panel, que es donde el store trae el saldo.
 *
 * De solo lectura sobre el store del Panel (RN-A5): no hace ninguna petición. El número llega con
 * la carga inicial, lo reemplaza `saldo-tenant.cambiado` y lo corrige la reconciliación. En cero o
 * negativo solo cambia de color y de texto (RN-A4): no bloquea nada, el bloqueo por saldo sigue
 * siendo una historia futura.
 */
const panel = usePanelStore()

const saldo = computed(() => panel.saldoViajesTenant)
const sinViajes = computed(() => saldo.value !== null && saldo.value <= 0)
const resaltado = computed(() => panel.estaResaltado('saldo-tenant'))

const texto = computed(() => {
  if (saldo.value === null) return ''
  if (saldo.value === 0) return 'Sin viajes disponibles'
  const unidad = Math.abs(saldo.value) === 1 ? 'viaje' : 'viajes'

  return `${saldo.value} ${unidad}`
})
</script>

<template>
  <!-- En la barra superior morada, junto a "Flotilla: {nombre}" (spec tenant/047, D-05). -->
  <div class="flex items-center gap-1.5" data-testid="saldo-viajes-tenant">
    <div role="status" aria-live="polite">
      <div
        v-if="saldo === null"
        class="h-7 w-24 animate-pulse rounded-full bg-white/15"
        aria-hidden="true"
      />
      <div
        v-else
        class="flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-semibold transition-colors duration-300"
        :class="[
          sinViajes ? 'bg-red-500 text-white' : 'bg-white/10 text-white',
          resaltado && !sinViajes ? 'bg-white/25' : '',
          resaltado && sinViajes ? 'bg-red-600' : '',
        ]"
        :title="sinViajes ? undefined : 'Viajes disponibles de la flotilla'"
      >
        <Icon
          :icon="sinViajes ? 'mdi:ticket-confirmation-outline' : 'mdi:ticket-confirmation'"
          width="16"
          height="16"
          aria-hidden="true"
        />
        <span>{{ texto }}</span>
      </div>
    </div>
    <!-- spec tenant/038, §9: el tutorial de compra y administración de viajes. -->
    <span class="rounded-full bg-white p-0.5">
      <UiAyudaTutorial numero="09" />
    </span>
  </div>
</template>

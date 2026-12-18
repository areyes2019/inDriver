<script setup lang="ts">
import { computed } from 'vue'
import { Icon } from '@iconify/vue'
import type { EstadoPedido, Hitos } from '@/stores/panel'
import { lineaDeHitos } from '@/lib/viajesTomados'

/**
 * "Hitos del viaje" de la ficha de Viajes tomados (spec tenant/047, D-35 y RN-08): Tomado → Arribado
 * → Recogido → Llegado → Completado, con "En regreso" si lo hubo. Lo hecho en verde con palomita, lo
 * actual en morado con su ícono, lo que falta en gris con "—". Un viaje cortado se ve cortado.
 */
const props = defineProps<{
  estado: EstadoPedido
  hitos?: Hitos | null
}>()

const linea = computed(() => lineaDeHitos(props.estado, props.hitos))

const formatoHora = new Intl.DateTimeFormat('es-MX', { hour: '2-digit', minute: '2-digit' })

function hora(valor: string | null): string {
  if (!valor) return '—'
  const fecha = new Date(valor)
  return Number.isNaN(fecha.getTime()) ? '—' : formatoHora.format(fecha)
}

/** El tramo que llega al paso `i`: verde si ya se alcanzó, rojo punteado donde se cortó, gris si falta. */
function claseTramo(i: number): string {
  const corte = linea.value.corte
  if (corte && i > corte.despuesDe) {
    return i === corte.despuesDe + 1
      ? 'border-dashed border-red-400'
      : 'border-dashed border-slate-200'
  }
  return linea.value.pasos[i]?.situacion === 'falta'
    ? 'border-dashed border-slate-200'
    : 'border-solid border-green-500'
}
</script>

<template>
  <div>
    <div class="mb-2 flex items-center gap-2">
      <h3 class="text-xs font-bold uppercase tracking-wide text-body">Hitos del viaje</h3>
      <span
        v-if="linea.corte"
        class="rounded-full bg-red-50 px-2 py-0.5 text-xs font-semibold text-red-600"
      >
        {{ linea.corte.motivo }}
      </span>
    </div>

    <!-- En el teléfono los hitos van en vertical (spec 047, sección 9) -->
    <ol class="flex w-full flex-col md:flex-row">
      <li
        v-for="(paso, i) in linea.pasos"
        :key="paso.clave"
        class="relative flex min-w-0 items-center gap-3 py-1.5 md:flex-1 md:flex-col md:gap-0 md:py-0 md:text-center"
        :aria-current="paso.situacion === 'actual' ? 'step' : undefined"
      >
        <span
          v-if="i > 0"
          class="absolute bottom-1/2 left-4 h-full -translate-x-1/2 border-l-2 md:bottom-auto md:left-auto md:right-1/2 md:top-4 md:h-0 md:w-full md:translate-x-0 md:-translate-y-1/2 md:border-l-0 md:border-t-2"
          :class="claseTramo(i)"
          aria-hidden="true"
        />
        <span
          class="relative z-10 flex h-8 w-8 shrink-0 items-center justify-center rounded-full"
          :class="{
            'bg-green-500 text-white': paso.situacion === 'hecho',
            'bg-sidebar-activo text-white ring-4 ring-violet-100': paso.situacion === 'actual',
            'bg-slate-100 text-slate-400': paso.situacion === 'falta',
          }"
          aria-hidden="true"
        >
          <Icon
            :icon="paso.situacion === 'hecho' ? 'tabler:check' : paso.icono"
            width="16"
            height="16"
          />
        </span>
        <span
          class="flex min-w-0 flex-1 items-baseline justify-between gap-2 md:block md:w-full md:flex-none"
        >
          <span
            class="block truncate text-xs font-semibold md:mt-1 md:w-full"
            :class="paso.situacion === 'actual' ? 'text-sidebar-activo' : 'text-heading'"
          >
            {{ paso.etiqueta }}
          </span>
          <span class="block text-xs tabular-nums text-body">{{ hora(paso.hora) }}</span>
        </span>
      </li>
    </ol>
  </div>
</template>

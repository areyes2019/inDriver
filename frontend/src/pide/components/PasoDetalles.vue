<script setup lang="ts">
import { Icon } from '@iconify/vue'
import { computed, ref, watch } from 'vue'
import { api } from '../api'
import { useAsistenteStore } from '../stores/asistente'
import { useMarcaStore } from '../stores/marca'
import { useHorasProgramables } from '@/composables/useHorasProgramables'
import { cuantoFalta, horaAmPm, type ClaveDia } from '@/lib/horasProgramables'
import CampoTexto from './CampoTexto.vue'
import TarjetasQuienPaga from './TarjetasQuienPaga.vue'

/** Paso 3 (6.3): quién paga, importe del producto y cuándo. Solo los campos que aplican. */
const asistente = useAsistenteStore()
const marca = useMarcaStore()
const b = computed(() => asistente.b)

/**
 * RN-28 (v1.9): solo hoy o mañana, de 15 en 15, al menos 15 minutos después y dentro del horario.
 * Las horas y la hora oficial vienen del servidor; la lista se actualiza sola.
 */
const horas = useHorasProgramables(() => api.horasProgramables(marca.slug))
horas.iniciar()

const abierto = computed(() => horas.datos.value?.abiertoAhora ?? marca.marca?.abiertoAhora ?? true)
watch(
  abierto,
  (siAbierto) => {
    if (!siAbierto) asistente.b.loAntesPosible = false
  },
  { immediate: true },
)

const hoy = computed(() => horas.dia('hoy'))
const manana = computed(() => horas.dia('manana'))
const diaElegido = computed<ClaveDia>(() =>
  manana.value && b.value.fecha === manana.value.fecha ? 'manana' : 'hoy',
)
const horasDelDia = computed(() => horas.dia(diaElegido.value)?.horas ?? [])
const opcionesDia = computed(() => [
  { clave: 'hoy' as const, texto: 'Hoy', hay: (hoy.value?.horas.length ?? 0) > 0 },
  { clave: 'manana' as const, texto: 'Mañana', hay: (manana.value?.horas.length ?? 0) > 0 },
])

const avisoHora = ref<string | null>(null)

function elegirDia(clave: ClaveDia): void {
  const dia = horas.dia(clave)
  if (!dia) return
  asistente.b.fecha = dia.fecha
  asistente.b.hora = ''
  avisoHora.value = null
}

function etiquetaHora(hora: string, inicioMs: number): string {
  return diaElegido.value === 'hoy'
    ? `${horaAmPm(hora)} (${cuantoFalta(inicioMs, horas.ahoraMs.value)})`
    : horaAmPm(hora)
}

// Al programar, la fecha siempre es la de hoy o la de mañana; un borrador viejo se corrige. Sin
// horas para hoy, queda mañana.
watch(
  [() => horas.datos.value, () => b.value.loAntesPosible],
  () => {
    if (!horas.datos.value || b.value.loAntesPosible) return
    const valida = [hoy.value?.fecha, manana.value?.fecha].includes(b.value.fecha)
    const sinHorasHoy = !opcionesDia.value[0]!.hay
    if (!valida || (sinHorasHoy && diaElegido.value === 'hoy')) {
      elegirDia(sinHorasHoy ? 'manana' : 'hoy')
    }
  },
  { immediate: true },
)

// Mejora 3: si la hora elegida ya no está en la lista (pasó el tiempo), se vacía y se avisa.
watch(horasDelDia, (lista) => {
  if (b.value.hora !== '' && !lista.some((h) => h.hora === b.value.hora)) {
    asistente.b.hora = ''
    avisoHora.value = 'Esa hora ya no está disponible, elige otra'
  }
})

watch(
  () => b.value.hora,
  (hora) => {
    if (hora !== '') avisoHora.value = null
  },
)
</script>

<template>
  <div class="space-y-7">
    <section>
      <h2 class="mb-3 font-titulo text-xl font-bold">¿Quién paga?</h2>
      <TarjetasQuienPaga v-model="asistente.b.modalidad" />
      <p class="mt-3 flex items-center gap-2 text-sm text-suave">
        <Icon icon="tabler:cash" class="size-5 text-exito" /> Pago en efectivo al repartidor
      </p>
    </section>

    <section v-if="b.modalidad === 'RECEPTOR_PAGA_ENVIO_PRODUCTOS'">
      <CampoTexto
        v-model="asistente.b.importeProducto"
        etiqueta="¿Cuánto cuesta el producto?"
        modo-teclado="decimal"
        prefijo="$"
        placeholder="0"
        ayuda="El repartidor lo cobra al entregar, junto con el envío"
      />
    </section>

    <section>
      <h2 class="mb-3 font-titulo text-xl font-bold">¿Cuándo?</h2>
      <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="¿Cuándo?">
        <button
          type="button"
          role="radio"
          :aria-checked="b.loAntesPosible"
          :disabled="!abierto"
          class="flex min-h-16 flex-col items-center justify-center rounded-2xl bg-white font-semibold ring-1 disabled:opacity-45"
          :class="
            b.loAntesPosible ? 'text-morado-700 ring-2 ring-morado-600' : 'text-tinta ring-linea'
          "
          @click="asistente.b.loAntesPosible = true"
        >
          <Icon icon="tabler:motorbike" class="size-6" />
          Lo antes posible
        </button>
        <button
          type="button"
          role="radio"
          :aria-checked="!b.loAntesPosible"
          class="flex min-h-16 flex-col items-center justify-center rounded-2xl bg-white font-semibold ring-1"
          :class="
            !b.loAntesPosible ? 'text-morado-700 ring-2 ring-morado-600' : 'text-tinta ring-linea'
          "
          @click="asistente.b.loAntesPosible = false"
        >
          <Icon icon="tabler:calendar" class="size-6" />
          Programar
        </button>
      </div>
      <p v-if="!abierto" class="mt-2 text-sm text-suave">
        Ahora estamos cerrados ({{ marca.marca?.horario }}). Puedes programarlo.
      </p>

      <div v-if="!b.loAntesPosible" class="mt-4 space-y-3">
        <div class="grid grid-cols-2 gap-2.5" role="radiogroup" aria-label="Día">
          <button
            v-for="opcion in opcionesDia"
            :key="opcion.clave"
            type="button"
            role="radio"
            :aria-checked="diaElegido === opcion.clave"
            :disabled="!opcion.hay"
            class="min-h-12 rounded-2xl bg-white font-semibold ring-1 disabled:opacity-45"
            :class="
              diaElegido === opcion.clave
                ? 'text-morado-700 ring-2 ring-morado-600'
                : 'text-tinta ring-linea'
            "
            @click="elegirDia(opcion.clave)"
          >
            {{ opcion.texto }}
          </button>
        </div>
        <label class="block">
          <span class="mb-1.5 block text-sm font-semibold">Hora</span>
          <select
            v-model="asistente.b.hora"
            class="min-h-14 w-full rounded-2xl bg-white px-3 text-base ring-1 ring-linea outline-none focus:ring-2 focus:ring-morado-500"
          >
            <option value="" disabled>
              {{ horasDelDia.length > 0 ? 'Elige una hora' : 'Sin horas disponibles' }}
            </option>
            <option v-for="h in horasDelDia" :key="h.hora" :value="h.hora">
              {{ etiquetaHora(h.hora, h.inicioMs) }}
            </option>
          </select>
        </label>
        <p v-if="avisoHora" class="text-sm text-peligro" role="alert">{{ avisoHora }}</p>
        <p
          v-else-if="horas.fallo.value && !horas.datos.value"
          class="text-sm text-peligro"
          role="alert"
        >
          No pudimos cargar las horas. Revisa tu conexión.
        </p>
      </div>
    </section>
  </div>
</template>

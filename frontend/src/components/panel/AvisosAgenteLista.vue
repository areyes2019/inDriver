<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import axios from 'axios'
import http from '@/lib/http'
import UiBadge from '@/components/ui/UiBadge.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { useAvisosAgenteStore } from '@/stores/avisosAgente'

/**
 * Los avisos del agente (spec tenant/050, §5.8, E5-05): qué pasa, qué revisó y las opciones para el
 * despachador. La usa la sección "Avisos del agente" y, con `idPedido`, el detalle del envío. El
 * agente no hace nada por su cuenta: las opciones las decide y las hace el despachador.
 */
const props = defineProps<{ slug: string; idPedido?: number | null; compacto?: boolean }>()
const emit = defineEmits<{ cantidad: [valor: number] }>()

interface Aviso {
  id_aviso: number
  tipo: string
  titulo: string
  prioridad: 'alta' | 'media' | 'baja'
  estado: string
  abierto: boolean
  id_pedido: number | null
  folio: string | null
  estado_envio: string | null
  detalle: string | null
  resumen: string | null
  opciones: string[]
  con_ia: boolean
  revisiones: number
  detectado_en: string | null
  cerrado_en: string | null
  cierre: string | null
}

const ESTADOS: Record<
  string,
  { texto: string; color: 'orange' | 'blue' | 'green' | 'red' | 'gray' }
> = {
  nuevo: { texto: 'Investigando', color: 'blue' },
  abierto: { texto: 'En seguimiento', color: 'orange' },
  necesita_persona: { texto: 'Necesita una persona', color: 'red' },
  resuelto: { texto: 'Resuelto', color: 'green' },
  descartado: { texto: 'Ya no pasaba', color: 'gray' },
  atendido: { texto: 'Atendido', color: 'green' },
  vencido: { texto: 'Vencido', color: 'gray' },
}

const PRIORIDADES: Record<string, { texto: string; color: 'red' | 'orange' | 'gray' }> = {
  alta: { texto: 'Alta', color: 'red' },
  media: { texto: 'Media', color: 'orange' },
  baja: { texto: 'Baja', color: 'gray' },
}

const auth = useTenantAuthStore()
const contador = useAvisosAgenteStore()
const puedeAtender = computed(() => !auth.esEspectador)

const avisos = ref<Aviso[]>([])
const cargando = ref(true)
const error = ref('')
const atendiendo = ref<number | null>(null)

const hora = new Intl.DateTimeFormat('es-MX', { timeStyle: 'short' })

function formatoHora(valor: string | null): string {
  return valor ? hora.format(new Date(valor)) : ''
}

async function cargar() {
  error.value = ''
  try {
    const { data } = await http.get(`/t/${props.slug}/agente-avisos`, {
      params: { id_pedido: props.idPedido ?? undefined },
    })
    avisos.value = data.avisos
    if (!props.idPedido) contador.abiertos = data.abiertos ?? contador.abiertos
    emit('cantidad', avisos.value.length)
  } catch {
    error.value = 'No se pudieron cargar los avisos.'
  } finally {
    cargando.value = false
  }
}

async function atender(aviso: Aviso) {
  atendiendo.value = aviso.id_aviso
  error.value = ''
  try {
    await http.patch(`/t/${props.slug}/agente-avisos/${aviso.id_aviso}/atender`)
    await cargar()
  } catch (err) {
    error.value =
      axios.isAxiosError(err) && err.response?.data?.message
        ? err.response.data.message
        : 'No se pudo marcar como atendido.'
  } finally {
    atendiendo.value = null
  }
}

// Llega un aviso nuevo o cambia uno por el canal del Panel: el detalle solo recarga si es de su envío.
watch(
  () => contador.version,
  () => {
    if (!props.idPedido || contador.ultimoPedido === props.idPedido) void cargar()
  },
)
watch(
  () => props.idPedido,
  () => void cargar(),
)
onMounted(cargar)
</script>

<template>
  <div>
    <p v-if="error" role="alert" class="mb-2 text-sm text-red-600">{{ error }}</p>
    <p v-if="cargando" class="text-sm text-black/50">Cargando...</p>
    <p v-else-if="avisos.length === 0 && !compacto" class="py-6 text-center text-sm text-black/50">
      No hay avisos del agente en las últimas 24 horas.
    </p>

    <ul v-else class="space-y-3">
      <li
        v-for="aviso in avisos"
        :key="aviso.id_aviso"
        class="rounded-lg border p-3"
        :class="
          aviso.abierto ? 'border-gray-200 bg-white' : 'border-gray-100 bg-slate-50 opacity-80'
        "
      >
        <div class="flex flex-wrap items-center gap-2">
          <UiBadge
            :text="PRIORIDADES[aviso.prioridad]?.texto ?? aviso.prioridad"
            :color="PRIORIDADES[aviso.prioridad]?.color ?? 'gray'"
          />
          <p class="font-semibold text-heading">{{ aviso.titulo }}</p>
          <p v-if="aviso.folio && !compacto" class="text-sm text-body">#{{ aviso.folio }}</p>
          <UiBadge
            :text="ESTADOS[aviso.estado]?.texto ?? aviso.estado"
            :color="ESTADOS[aviso.estado]?.color ?? 'gray'"
          />
          <p class="ml-auto text-xs text-black/50">{{ formatoHora(aviso.detectado_en) }}</p>
        </div>

        <p class="mt-2 text-sm text-heading">{{ aviso.resumen ?? aviso.detalle }}</p>

        <div v-if="aviso.abierto && aviso.opciones.length" class="mt-2">
          <p class="text-xs font-semibold text-black/50 uppercase">Opciones</p>
          <ul class="mt-1 list-disc space-y-0.5 pl-5 text-sm text-body">
            <li v-for="opcion in aviso.opciones" :key="opcion">{{ opcion }}</li>
          </ul>
        </div>

        <p v-if="!aviso.abierto && aviso.cierre" class="mt-2 text-xs text-black/60">
          {{ aviso.cierre }} {{ formatoHora(aviso.cerrado_en) }}
        </p>

        <div class="mt-2 flex flex-wrap items-center gap-3">
          <p class="text-xs text-black/40">
            {{ aviso.con_ia ? 'Investigado por el agente' : 'Aviso automático' }}
            <template v-if="aviso.revisiones"> · {{ aviso.revisiones }} revisiones</template>
          </p>
          <button
            v-if="aviso.abierto && puedeAtender"
            type="button"
            :disabled="atendiendo === aviso.id_aviso"
            class="ml-auto rounded-lg border border-gray-300 px-3 py-1 text-sm font-medium text-heading hover:bg-black/5 disabled:opacity-60"
            @click="atender(aviso)"
          >
            Marcar como atendido
          </button>
        </div>
      </li>
    </ul>
  </div>
</template>

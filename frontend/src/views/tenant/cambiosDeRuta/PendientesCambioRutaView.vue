<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import axios from 'axios'
import http from '@/lib/http'
import TenantLayout from '@/layouts/TenantLayout.vue'
import UiCard from '@/components/ui/UiCard.vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { usePendientesCambioRutaStore } from '@/stores/pendientesCambioRuta'

/**
 * Pendientes por cambios de ruta (spec tenant/046, §6.6): lo que el cliente le debe a la flotilla por
 * un pago por acuerdo y lo que la flotilla le debe al repartidor. Solo se registra y se marca; Moto
 * Panda no mueve dinero (RN-33).
 */

type Tipo = 'COBRO_CLIENTE' | 'AJUSTE_REPARTIDOR'
type Estado = 'PENDIENTE' | 'RESUELTO'

interface Pendiente {
  id_pendiente: number
  tipo: Tipo
  id_pedido: number
  numero_pedido: string | null
  conductor_nombre: string | null
  telefono_cliente: string | null
  nombre_cliente: string | null
  importe: string
  tarifa_anterior: string
  tarifa_nueva: string
  motivo: string
  estado: Estado
  resuelto_en: string | null
  observaciones: string | null
  created_at: string | null
}

const PESTANAS: { tipo: Tipo; texto: string; resuelto: string; accion: string }[] = [
  {
    tipo: 'COBRO_CLIENTE',
    texto: 'Cobros de acuerdos con clientes',
    resuelto: 'Cobrado',
    accion: 'Marcar como cobrado',
  },
  {
    tipo: 'AJUSTE_REPARTIDOR',
    texto: 'Ajustes a favor de repartidores',
    resuelto: 'Saldado',
    accion: 'Marcar como saldado',
  },
]

const route = useRoute()
const slug = computed(() => route.params.slug as string)
const auth = useTenantAuthStore()
const contador = usePendientesCambioRutaStore()
const puedeResolver = computed(() => !auth.esEspectador)

const tipo = ref<Tipo>('COBRO_CLIENTE')
const filtro = ref<Estado | ''>('PENDIENTE')
const pendientes = ref<Pendiente[]>([])
const cargando = ref(true)
const error = ref('')

const pestana = computed(() => PESTANAS.find((p) => p.tipo === tipo.value) ?? PESTANAS[0]!)

const dinero = new Intl.NumberFormat('es-MX', { style: 'currency', currency: 'MXN' })
const fecha = new Intl.DateTimeFormat('es-MX', { dateStyle: 'medium', timeStyle: 'short' })

function formatoFecha(valor: string | null): string {
  return valor ? fecha.format(new Date(valor)) : '—'
}

async function cargar() {
  error.value = ''
  try {
    const { data } = await http.get(`/t/${slug.value}/cambio-ruta/pendientes`, {
      params: { tipo: tipo.value, estado: filtro.value || undefined },
    })
    pendientes.value = data.pendientes
    contador.porResolver = data.por_resolver ?? contador.porResolver
  } catch {
    error.value = 'No se pudieron cargar los pendientes.'
  } finally {
    cargando.value = false
  }
}

watch([tipo, filtro], () => {
  cargando.value = true
  void cargar()
})
// Un acuerdo confirmado o un ajuste saldado desde otra pantalla llega por el canal del Panel.
watch(
  () => contador.version,
  () => void cargar(),
)

// --- Resolver ---

const resolviendo = ref<Pendiente | null>(null)
const observaciones = ref('')
const guardando = ref(false)
const errorResolver = ref('')

function abrirResolver(pendiente: Pendiente) {
  resolviendo.value = pendiente
  observaciones.value = ''
  errorResolver.value = ''
}

async function resolver() {
  const pendiente = resolviendo.value
  if (!pendiente) return

  guardando.value = true
  errorResolver.value = ''
  try {
    await http.patch(`/t/${slug.value}/cambio-ruta/pendientes/${pendiente.id_pendiente}/resolver`, {
      observaciones: observaciones.value.trim() || null,
    })
    resolviendo.value = null
    await cargar()
  } catch (err) {
    errorResolver.value =
      axios.isAxiosError(err) && err.response?.data?.message
        ? err.response.data.message
        : 'No se pudo guardar.'
  } finally {
    guardando.value = false
  }
}

onMounted(cargar)
</script>

<template>
  <TenantLayout>
    <UiCard>
      <template #header>
        <div>
          <h2 class="text-base font-semibold text-heading">Pendientes por cambios de ruta</h2>
          <p class="text-sm text-black/50">
            Pagos por acuerdo de cambios de ruta. Aquí solo se registra quién debe y si ya se pagó.
          </p>
        </div>
      </template>

      <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="flex gap-2" role="tablist">
          <button
            v-for="p in PESTANAS"
            :key="p.tipo"
            type="button"
            role="tab"
            :aria-selected="tipo === p.tipo"
            class="rounded-lg px-3 py-1.5 text-sm font-semibold transition-colors"
            :class="
              tipo === p.tipo
                ? 'bg-accent text-white'
                : 'bg-slate-100 text-heading hover:bg-slate-200'
            "
            @click="tipo = p.tipo"
          >
            {{ p.texto }}
          </button>
        </div>
        <label class="flex items-center gap-2 text-sm text-body">
          Mostrar
          <select
            v-model="filtro"
            class="rounded-lg border border-default px-2 py-1 text-sm text-heading"
          >
            <option value="PENDIENTE">Pendientes</option>
            <option value="RESUELTO">{{ pestana.resuelto }}s</option>
            <option value="">Todos</option>
          </select>
        </label>
      </div>

      <p v-if="error" role="alert" class="text-sm text-red-600">{{ error }}</p>
      <p v-else-if="cargando" class="text-sm text-black/50">Cargando...</p>

      <div v-else class="overflow-x-auto">
        <table class="w-full min-w-[820px] text-left text-sm">
          <thead>
            <tr
              class="border-b border-gray-200 text-xs font-semibold tracking-wide text-black/50 uppercase"
            >
              <th class="py-2 pr-4">Envío</th>
              <th class="py-2 pr-4">{{ tipo === 'COBRO_CLIENTE' ? 'Cliente' : 'Repartidor' }}</th>
              <th class="py-2 pr-4">Importe</th>
              <th class="py-2 pr-4">Tarifa</th>
              <th class="py-2 pr-4">Creado</th>
              <th class="py-2 pr-4">Estado</th>
              <th class="py-2 pr-4"></th>
            </tr>
          </thead>
          <tbody>
            <tr v-if="pendientes.length === 0">
              <td colspan="7" class="py-6 text-center text-black/50">No hay registros.</td>
            </tr>
            <tr
              v-for="pendiente in pendientes"
              :key="pendiente.id_pendiente"
              class="border-b border-gray-100 align-top text-heading"
            >
              <td class="py-2 pr-4 font-medium">
                #{{ pendiente.numero_pedido ?? pendiente.id_pedido }}
              </td>
              <td class="py-2 pr-4">
                <template v-if="tipo === 'COBRO_CLIENTE'">
                  <p>{{ pendiente.nombre_cliente ?? 'Sin nombre' }}</p>
                  <p class="text-xs text-black/50">{{ pendiente.telefono_cliente ?? '—' }}</p>
                </template>
                <template v-else>{{ pendiente.conductor_nombre ?? '—' }}</template>
              </td>
              <td class="py-2 pr-4 font-semibold">
                {{ dinero.format(Number(pendiente.importe)) }}
              </td>
              <td class="py-2 pr-4 text-xs text-black/60">
                {{ dinero.format(Number(pendiente.tarifa_anterior)) }} →
                {{ dinero.format(Number(pendiente.tarifa_nueva)) }}
              </td>
              <td class="py-2 pr-4 text-xs text-black/60">
                {{ formatoFecha(pendiente.created_at) }}
              </td>
              <td class="py-2 pr-4">
                <UiBadge
                  :text="pendiente.estado === 'PENDIENTE' ? 'Pendiente' : pestana.resuelto"
                  :color="pendiente.estado === 'PENDIENTE' ? 'orange' : 'green'"
                />
                <p v-if="pendiente.resuelto_en" class="mt-1 text-xs text-black/50">
                  {{ formatoFecha(pendiente.resuelto_en) }}
                </p>
                <p v-if="pendiente.observaciones" class="mt-1 max-w-56 text-xs text-black/60">
                  {{ pendiente.observaciones }}
                </p>
              </td>
              <td class="py-2 pr-4 text-right">
                <button
                  v-if="pendiente.estado === 'PENDIENTE' && puedeResolver"
                  type="button"
                  class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-heading hover:bg-black/5"
                  @click="abrirResolver(pendiente)"
                >
                  {{ pestana.accion }}
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </UiCard>

    <div
      v-if="resolviendo"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
      role="dialog"
      aria-modal="true"
      aria-labelledby="titulo-resolver"
      @keydown.esc="resolviendo = null"
    >
      <div class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
        <h3 id="titulo-resolver" class="text-base font-semibold text-heading">
          {{ pestana.accion }}
        </h3>
        <p class="mt-1 text-sm text-body">
          Envío #{{ resolviendo.numero_pedido }} ·
          {{ dinero.format(Number(resolviendo.importe)) }}
        </p>
        <label for="observaciones-resolver" class="mt-4 block text-sm font-semibold text-heading">
          Observaciones (opcional)
        </label>
        <textarea
          id="observaciones-resolver"
          v-model="observaciones"
          rows="3"
          maxlength="255"
          class="mt-1 w-full rounded-lg border border-default px-3 py-2 text-sm text-heading focus:outline-none focus:ring-2 focus:ring-accent"
        />
        <p v-if="errorResolver" role="alert" class="mt-2 text-sm text-red-600">
          {{ errorResolver }}
        </p>
        <div class="mt-4 flex justify-end gap-2">
          <button
            type="button"
            class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-heading hover:bg-black/5"
            @click="resolviendo = null"
          >
            Cancelar
          </button>
          <button
            type="button"
            :disabled="guardando"
            class="rounded-lg bg-accent px-3 py-1.5 text-sm font-semibold text-white hover:opacity-90 disabled:opacity-60"
            @click="resolver"
          >
            {{ guardando ? 'Guardando...' : 'Confirmar' }}
          </button>
        </div>
      </div>
    </div>
  </TenantLayout>
</template>

<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import axios from 'axios'
import http from '@/lib/http'
import { dinero, fecha } from './tipos'

/**
 * Lo de un repartidor en una promoción: sus envíos gratis, sus pagos y el formulario para
 * registrar uno nuevo (spec tenant/044, §6.2 y RN-42). El tope contra el pendiente lo aplica el
 * backend dentro de su bloqueo; aquí solo se prefija el monto.
 */

interface Cuenta {
  envios: number
  generado: number
  pagado: number
  pendiente: number
}

interface Detalle {
  conductor: { id_conductor: number; nombre: string }
  cuenta: Cuenta
  envios: {
    id_pedido: number
    numero_pedido: string | null
    cliente: string | null
    importe_normal: string
    confirmado_en: string
  }[]
  pagos: {
    id_pago: number
    monto: string
    nota: string | null
    registrado_por: string | null
    created_at: string
  }[]
}

const props = defineProps<{
  slug: string
  idPromocion: number
  idConductor: number
  puedeEditar: boolean
}>()

const emit = defineEmits<{
  cerrar: []
  pagado: []
}>()

const detalle = ref<Detalle | null>(null)
const cargando = ref(true)
const guardando = ref(false)
const error = ref('')
const exito = ref('')
const form = reactive({ monto: '', nota: '' })

const ruta = computed(
  () => `/t/${props.slug}/promociones/${props.idPromocion}/conductores/${props.idConductor}`,
)
const sinPendiente = computed(() => (detalle.value?.cuenta.pendiente ?? 0) <= 0)

async function cargar() {
  cargando.value = true
  try {
    const { data } = await http.get(ruta.value)
    detalle.value = data.data
    form.monto = data.data.cuenta.pendiente > 0 ? String(data.data.cuenta.pendiente) : ''
  } catch {
    error.value = 'No se pudo cargar la cuenta del repartidor.'
  } finally {
    cargando.value = false
  }
}

async function pagar() {
  guardando.value = true
  error.value = ''
  exito.value = ''

  try {
    const { data } = await http.post(`${ruta.value}/pagos`, {
      monto: form.monto,
      nota: form.nota || null,
    })
    exito.value = `Se registró un pago de ${dinero(data.data.monto)}.`
    form.nota = ''
    await cargar()
    emit('pagado')
  } catch (err) {
    if (axios.isAxiosError(err) && err.response?.status === 422) {
      const errors = err.response.data?.errors ?? {}
      error.value = (Object.values(errors)[0] as string[])?.[0] ?? 'No se pudo registrar el pago.'
    } else {
      error.value = 'No se pudo registrar el pago, intenta de nuevo.'
    }
  } finally {
    guardando.value = false
  }
}

onMounted(cargar)

const claseInput =
  'w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none disabled:bg-black/5'
</script>

<template>
  <Teleport to="body">
    <div
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4"
      role="dialog"
      aria-modal="true"
      aria-label="Cuenta del repartidor en la promoción"
    >
      <div
        class="max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-2xl bg-white p-5 shadow-lg shadow-black/10"
      >
        <p v-if="cargando && !detalle" class="text-sm text-black/50">Cargando...</p>

        <template v-if="detalle">
          <h2 class="text-base font-semibold text-heading">{{ detalle.conductor.nombre }}</h2>
          <p class="mt-1 text-sm text-black/60">
            {{ detalle.cuenta.envios }} envíos gratis · Generado
            <strong>{{ dinero(detalle.cuenta.generado) }}</strong> · Pagado
            <strong>{{ dinero(detalle.cuenta.pagado) }}</strong> · Pendiente
            <strong>{{ dinero(detalle.cuenta.pendiente) }}</strong>
          </p>

          <form
            v-if="puedeEditar"
            class="mt-4 flex flex-wrap items-end gap-3 rounded-lg bg-black/[0.03] p-3"
            @submit.prevent="pagar"
          >
            <label class="block w-32">
              <span class="mb-1 block text-sm font-medium text-heading">Monto ($)</span>
              <input
                v-model="form.monto"
                type="number"
                step="0.01"
                min="0.01"
                :max="detalle.cuenta.pendiente"
                :disabled="sinPendiente"
                required
                :class="claseInput"
              />
            </label>
            <label class="block min-w-48 flex-1">
              <span class="mb-1 block text-sm font-medium text-heading">Nota</span>
              <input
                v-model="form.nota"
                type="text"
                maxlength="120"
                :disabled="sinPendiente"
                placeholder="Efectivo, transferencia..."
                :class="claseInput"
              />
            </label>
            <button
              type="submit"
              :disabled="guardando || sinPendiente || !form.monto"
              class="rounded-lg bg-accent px-3 py-2 text-sm font-semibold text-white hover:opacity-90 disabled:cursor-not-allowed disabled:opacity-60"
            >
              Registrar pago
            </button>
          </form>
          <p v-if="error" role="alert" class="mt-2 text-sm text-red-600">{{ error }}</p>
          <p v-if="exito" class="mt-2 text-sm text-green-600">{{ exito }}</p>

          <h3 class="mt-5 mb-2 text-sm font-semibold tracking-wide text-black/50 uppercase">
            Envíos gratis
          </h3>
          <table class="w-full text-left text-sm">
            <thead>
              <tr
                class="border-b border-gray-200 text-xs font-semibold tracking-wide text-black/50 uppercase"
              >
                <th class="py-2 pr-4">Pedido</th>
                <th class="py-2 pr-4">Fecha</th>
                <th class="py-2 pr-4">Cliente</th>
                <th class="py-2 pr-4">Precio normal</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="detalle.envios.length === 0">
                <td colspan="4" class="py-4 text-center text-black/50">
                  Sin envíos gratis todavía.
                </td>
              </tr>
              <tr
                v-for="envio in detalle.envios"
                :key="envio.id_pedido"
                class="border-b border-gray-100 text-heading"
              >
                <td class="py-2 pr-4 font-medium">
                  {{ envio.numero_pedido ?? `#${envio.id_pedido}` }}
                </td>
                <td class="py-2 pr-4">{{ fecha(envio.confirmado_en) }}</td>
                <td class="py-2 pr-4">{{ envio.cliente ?? '—' }}</td>
                <td class="py-2 pr-4">{{ dinero(envio.importe_normal) }}</td>
              </tr>
            </tbody>
          </table>

          <h3 class="mt-5 mb-2 text-sm font-semibold tracking-wide text-black/50 uppercase">
            Pagos
          </h3>
          <table class="w-full text-left text-sm">
            <thead>
              <tr
                class="border-b border-gray-200 text-xs font-semibold tracking-wide text-black/50 uppercase"
              >
                <th class="py-2 pr-4">Fecha</th>
                <th class="py-2 pr-4">Monto</th>
                <th class="py-2 pr-4">Nota</th>
                <th class="py-2 pr-4">Registró</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="detalle.pagos.length === 0">
                <td colspan="4" class="py-4 text-center text-black/50">
                  Todavía no le registras pagos.
                </td>
              </tr>
              <tr
                v-for="pago in detalle.pagos"
                :key="pago.id_pago"
                class="border-b border-gray-100 text-heading"
              >
                <td class="py-2 pr-4">{{ fecha(pago.created_at) }}</td>
                <td class="py-2 pr-4 font-medium">{{ dinero(pago.monto) }}</td>
                <td class="py-2 pr-4">{{ pago.nota ?? '—' }}</td>
                <td class="py-2 pr-4">{{ pago.registrado_por ?? '—' }}</td>
              </tr>
            </tbody>
          </table>
        </template>

        <div class="mt-5 flex justify-end">
          <button
            type="button"
            class="rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-heading hover:bg-black/5"
            @click="emit('cerrar')"
          >
            Cerrar
          </button>
        </div>
      </div>
    </div>
  </Teleport>
</template>

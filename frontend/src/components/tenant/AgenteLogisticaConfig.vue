<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import http from '@/lib/http'
import UiAlert from '@/components/ui/UiAlert.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiToggle from '@/components/ui/UiToggle.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * Interruptor y tope diario del agente de logística (spec tenant/050, parte 3b; spec 047 v1.4).
 * Solo AdminCliente. Llega apagado: apagado, el bot de WhatsApp queda como siempre.
 */
const props = defineProps<{ slug: string; gastoHoy: number }>()
const prendido = defineModel<boolean>({ required: true })
const tope = defineModel<number>('tope', { required: true })
const telefonos = defineModel<string[]>('telefonos', { required: true })

const auth = useTenantAuthStore()
const puedeEditar = computed(() => !auth.esEspectador)

const guardando = ref(false)
const guardandoTope = ref(false)
const error = ref('')
const guardado = ref(false)
const topeEditado = ref(String(tope.value))
const guardandoTelefonos = ref(false)
const telefonosEditados = ref(telefonos.value.join(', '))
const telefonosGuardados = ref(false)

watch(tope, (valor) => {
  topeEditado.value = String(valor)
})

watch(telefonos, (valor) => {
  telefonosEditados.value = valor.join(', ')
})

const telefonosCambio = computed(
  () => telefonosEditados.value.trim() !== telefonos.value.join(', '),
)

const dolares = (valor: number) => valor.toFixed(2)
const topeCambio = computed(() => Number(topeEditado.value) !== tope.value)

async function cambiar(valor: boolean): Promise<void> {
  const anterior = prendido.value
  prendido.value = valor
  guardando.value = true
  error.value = ''
  try {
    await http.put(`/t/${props.slug}/configuracion/agente-logistica`, {
      agente_logistica: valor ? 'Si' : 'No',
    })
  } catch {
    prendido.value = anterior
    error.value = 'No se pudo cambiar. Intenta de nuevo.'
  } finally {
    guardando.value = false
  }
}

async function guardarTope(): Promise<void> {
  const valor = Number(topeEditado.value)
  if (!Number.isFinite(valor) || valor < 0 || valor > 100) {
    error.value = 'El tope va de 0 a 100 dólares.'
    return
  }
  guardandoTope.value = true
  error.value = ''
  guardado.value = false
  try {
    const { data } = await http.put(`/t/${props.slug}/configuracion/agente-tope`, {
      agente_tope_usd_dia: valor,
    })
    tope.value = Number(data.agente_tope_usd_dia)
    guardado.value = true
  } catch {
    error.value = 'No se pudo guardar el tope. Intenta de nuevo.'
  } finally {
    guardandoTope.value = false
  }
}
async function guardarTelefonos(): Promise<void> {
  guardandoTelefonos.value = true
  error.value = ''
  guardado.value = false
  telefonosGuardados.value = false
  try {
    const { data } = await http.put(`/t/${props.slug}/configuracion/agente-telefonos-prueba`, {
      agente_telefonos_prueba: telefonosEditados.value,
    })
    telefonos.value = data.agente_telefonos_prueba
    telefonosEditados.value = telefonos.value.join(', ')
    telefonosGuardados.value = true
  } catch (e: unknown) {
    const respuesta = (e as { response?: { status?: number; data?: { message?: string } } })
      .response
    error.value =
      respuesta?.status === 422 && respuesta.data?.message
        ? respuesta.data.message
        : 'No se pudieron guardar los teléfonos. Intenta de nuevo.'
  } finally {
    guardandoTelefonos.value = false
  }
}
</script>

<template>
  <div class="max-w-2xl space-y-5">
    <div class="space-y-4 rounded-lg border border-gray-200 p-4">
      <div class="flex items-start justify-between gap-6">
        <div>
          <p class="font-semibold text-heading">Agente de logística</p>
          <p class="mt-1 text-sm text-body">
            Atiende lo que escriben los clientes registrados: busca sus direcciones y envíos, cotiza
            con tus tarifas, arma el envío y le manda el resumen para que lo confirme con el botón.
            Nunca crea, cancela ni cambia un envío por su cuenta.
          </p>
          <p class="mt-2 text-sm text-body">
            Si no puede contestar o se llega al tope del día, contesta el bot de siempre. Apagado,
            el bot queda como siempre.
          </p>
        </div>
        <UiToggle
          :model-value="prendido"
          :disabled="guardando || !puedeEditar"
          aria-label="Agente de logística"
          @update:model-value="cambiar"
        />
      </div>

      <div class="flex flex-wrap items-end gap-3 border-t border-gray-100 pt-4">
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading"
            >Tope de gasto por día (USD)</span
          >
          <input
            v-model="topeEditado"
            type="number"
            min="0"
            max="100"
            step="0.5"
            :disabled="!puedeEditar"
            class="w-32 rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
          />
        </label>
        <UiButton
          v-if="puedeEditar"
          variant="secondary"
          :disabled="guardandoTope || !topeCambio"
          @click="guardarTope"
        >
          Guardar tope
        </UiButton>
        <p class="pb-2 text-sm text-body">
          Hoy: USD {{ dolares(gastoHoy) }} de {{ dolares(tope) }}
        </p>
      </div>

      <div class="space-y-2 border-t border-gray-100 pt-4">
        <label class="block">
          <span class="mb-1 block text-sm font-medium text-heading">Teléfonos de prueba</span>
          <span class="mb-2 block text-sm text-body">
            Si pones números aquí, el agente atiende solo a esos teléfonos y los demás clientes
            siguen con el bot de siempre. Déjalo vacío para que atienda a todos. Números de 10
            dígitos separados por coma, hasta 10.
          </span>
          <input
            v-model="telefonosEditados"
            type="text"
            inputmode="tel"
            placeholder="4611234567, 4617654321"
            :disabled="!puedeEditar"
            class="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
          />
        </label>
        <div class="flex flex-wrap items-center gap-3">
          <UiButton
            v-if="puedeEditar"
            variant="secondary"
            :disabled="guardandoTelefonos || !telefonosCambio"
            @click="guardarTelefonos"
          >
            Guardar teléfonos
          </UiButton>
          <p v-if="telefonos.length" class="text-sm font-medium text-heading">
            Solo para: {{ telefonos.join(', ') }}
          </p>
          <p v-else class="text-sm text-body">Atiende a todos los clientes registrados.</p>
        </div>
      </div>
    </div>

    <UiAlert v-if="error" variant="error">{{ error }}</UiAlert>
    <UiAlert v-else-if="guardado" variant="success">Tope guardado.</UiAlert>
    <UiAlert v-else-if="telefonosGuardados" variant="success">Teléfonos guardados.</UiAlert>
  </div>
</template>

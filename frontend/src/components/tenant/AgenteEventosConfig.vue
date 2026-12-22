<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import http from '@/lib/http'
import UiAlert from '@/components/ui/UiAlert.vue'
import UiButton from '@/components/ui/UiButton.vue'
import UiToggle from '@/components/ui/UiToggle.vue'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * Avisos del agente por eventos operativos (spec tenant/050, §5.8): interruptor aparte del agente de
 * WhatsApp (E5-02), tope diario propio (E5-07) y tiempos (E5-06). Solo AdminCliente. Llega apagado.
 */
export type TiemposEventos = Record<
  | 'sin_repartidor'
  | 'retraso_recogida'
  | 'retraso_entrega'
  | 'gps_perdido'
  | 'programado_sin_tomar'
  | 'revisar_cada'
  | 'revisiones_max',
  number
>

const props = defineProps<{ slug: string; gastoHoy: number }>()
const prendido = defineModel<boolean>({ required: true })
const tope = defineModel<number>('tope', { required: true })
const tiempos = defineModel<TiemposEventos>('tiempos', { required: true })

const CAMPOS: {
  llave: keyof TiemposEventos
  texto: string
  unidad: string
  min: number
  max: number
}[] = [
  {
    llave: 'sin_repartidor',
    texto: 'Envío sin repartidor',
    unidad: 'min de publicado',
    min: 1,
    max: 240,
  },
  {
    llave: 'programado_sin_tomar',
    texto: 'Programado sin tomar',
    unidad: 'min de publicado',
    min: 1,
    max: 240,
  },
  {
    llave: 'retraso_recogida',
    texto: 'Retraso en la recogida',
    unidad: 'min sin avanzar',
    min: 5,
    max: 240,
  },
  {
    llave: 'retraso_entrega',
    texto: 'Retraso en la entrega',
    unidad: 'min sin avanzar',
    min: 5,
    max: 480,
  },
  {
    llave: 'gps_perdido',
    texto: 'Sin ubicación del repartidor',
    unidad: 'min sin ubicación',
    min: 3,
    max: 120,
  },
  {
    llave: 'revisar_cada',
    texto: 'Revisar un aviso abierto cada',
    unidad: 'min',
    min: 2,
    max: 120,
  },
  {
    llave: 'revisiones_max',
    texto: 'Pasa a una persona tras',
    unidad: 'revisiones sin cambio',
    min: 1,
    max: 10,
  },
]

const auth = useTenantAuthStore()
const puedeEditar = computed(() => !auth.esEspectador)

const guardando = ref(false)
const guardandoAjustes = ref(false)
const error = ref('')
const guardado = ref(false)
const topeEditado = ref(String(tope.value))
const tiemposEditados = reactive<TiemposEventos>({ ...tiempos.value })

watch(tope, (valor) => {
  topeEditado.value = String(valor)
})
watch(tiempos, (valor) => Object.assign(tiemposEditados, valor))

const dolares = (valor: number) => valor.toFixed(2)

async function cambiar(valor: boolean): Promise<void> {
  const anterior = prendido.value
  prendido.value = valor
  guardando.value = true
  error.value = ''
  try {
    await http.put(`/t/${props.slug}/configuracion/agente-eventos`, {
      agente_eventos: valor ? 'Si' : 'No',
    })
    // El menú muestra "Avisos del agente" según este dato del usuario.
    if (auth.usuario) auth.usuario.agente_eventos = valor
  } catch {
    prendido.value = anterior
    error.value = 'No se pudo cambiar. Intenta de nuevo.'
  } finally {
    guardando.value = false
  }
}

async function guardarAjustes(): Promise<void> {
  const valor = Number(topeEditado.value)
  if (!Number.isFinite(valor) || valor < 0 || valor > 100) {
    error.value = 'El tope va de 0 a 100 dólares.'
    return
  }
  for (const campo of CAMPOS) {
    const n = Number(tiemposEditados[campo.llave])
    if (!Number.isInteger(n) || n < campo.min || n > campo.max) {
      error.value = `${campo.texto}: de ${campo.min} a ${campo.max}.`
      return
    }
  }
  guardandoAjustes.value = true
  error.value = ''
  guardado.value = false
  try {
    const { data } = await http.put(`/t/${props.slug}/configuracion/agente-eventos-ajustes`, {
      agente_eventos_tope_usd_dia: valor,
      tiempos: { ...tiemposEditados },
    })
    tope.value = Number(data.agente_eventos_tope_usd_dia)
    tiempos.value = data.agente_eventos_tiempos
    guardado.value = true
  } catch {
    error.value = 'No se pudieron guardar los ajustes. Intenta de nuevo.'
  } finally {
    guardandoAjustes.value = false
  }
}
</script>

<template>
  <div class="max-w-2xl space-y-5">
    <div class="space-y-4 rounded-lg border border-gray-200 p-4">
      <div class="flex items-start justify-between gap-6">
        <div>
          <p class="font-semibold text-heading">Avisos del agente</p>
          <p class="mt-1 text-sm text-body">
            Vigila los envíos: si uno se queda sin repartidor, se atrasa, el repartidor pierde la
            ubicación o avisa que no contestan, el agente lo revisa y te deja un aviso con lo que
            encontró y tus opciones. Lo sigue revisando y lo cierra solo cuando se resuelve.
          </p>
          <p class="mt-2 text-sm text-body">
            Nunca cambia, asigna ni cancela un envío, y no le escribe al cliente ni al repartidor.
            Va aparte del agente de WhatsApp.
          </p>
        </div>
        <UiToggle
          :model-value="prendido"
          :disabled="guardando || !puedeEditar"
          aria-label="Avisos del agente"
          @update:model-value="cambiar"
        />
      </div>

      <div class="grid gap-3 border-t border-gray-100 pt-4 sm:grid-cols-2">
        <label v-for="campo in CAMPOS" :key="campo.llave" class="block">
          <span class="mb-1 block text-sm font-medium text-heading">{{ campo.texto }}</span>
          <span class="flex items-center gap-2">
            <input
              v-model.number="tiemposEditados[campo.llave]"
              type="number"
              :min="campo.min"
              :max="campo.max"
              step="1"
              :disabled="!puedeEditar"
              class="w-24 rounded-lg border border-gray-300 px-3 py-2 text-sm text-heading focus:border-accent focus:ring-1 focus:ring-accent focus:outline-none"
            />
            <span class="text-sm text-body">{{ campo.unidad }}</span>
          </span>
        </label>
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
          :disabled="guardandoAjustes"
          @click="guardarAjustes"
        >
          Guardar ajustes
        </UiButton>
        <p class="pb-2 text-sm text-body">
          Hoy: USD {{ dolares(gastoHoy) }} de {{ dolares(tope) }}
        </p>
      </div>
      <p class="text-xs text-black/50">
        Pasado el tope, los avisos siguen llegando, pero sin la revisión del agente.
      </p>
    </div>

    <UiAlert v-if="error" variant="error">{{ error }}</UiAlert>
    <UiAlert v-else-if="guardado" variant="success">Ajustes guardados.</UiAlert>
  </div>
</template>

<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import axios from 'axios'
import { ESTADOS_FINALES, usePanelStore, type NotaPedido, type ViajeEnTurno } from '@/stores/panel'
import { useTenantAuthStore } from '@/stores/tenantAuth'

/**
 * spec tenant/047 por la 031 v1.9: lo que el despachador necesita saber de cada punto (quién
 * entrega y las indicaciones) y las notas que llegaron después de confirmar, en tiempo real.
 * Mientras se ve, las notas del cliente cuentan como vistas.
 *
 * spec 047 v1.1, sección 14: las notas se ven como conversación con quién escribió cada una, y el
 * despachador le escribe al repartidor desde aquí mientras el envío sigue vivo.
 */
const props = defineProps<{ viaje: ViajeEnTurno }>()

const panel = usePanelStore()
const auth = useTenantAuthStore()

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

const notas = computed(() => props.viaje.notas ?? [])

/** RN-MD-01 y RN-MD-02: con el envío vivo y para quien opera; el espectador solo mira. */
const puedeEscribir = computed(
  () => !auth.esEspectador && !ESTADOS_FINALES.includes(props.viaje.estado),
)

const hayAlgo = computed(
  () =>
    !!props.viaje.contacto_recogida_nombre ||
    !!props.viaje.referencias_recogida ||
    !!props.viaje.referencias_entrega ||
    notas.value.length > 0 ||
    puedeEscribir.value,
)

/** RN-MD-04: quién escribió cada nota. */
function autor(nota: NotaPedido): string {
  if (nota.origen === 'CLIENTE') return 'Cliente'
  if (nota.origen === 'REPARTIDOR') return 'Repartidor'
  return nota.nombre_usuario ? `Despacho · ${nota.nombre_usuario}` : 'Despacho'
}

const mensaje = ref('')
const enviando = ref(false)
const errorMensaje = ref('')

watch(
  () => props.viaje.id_pedido,
  () => {
    mensaje.value = ''
    errorMensaje.value = ''
  },
)

async function enviar() {
  const texto = mensaje.value.trim()
  if (texto === '' || enviando.value) return

  enviando.value = true
  errorMensaje.value = ''
  try {
    await panel.escribirAlRepartidor(props.viaje.id_pedido, texto)
    mensaje.value = ''
  } catch (err) {
    const datos = axios.isAxiosError(err)
      ? (err.response?.data as { message?: string; errors?: Record<string, string[]> } | undefined)
      : undefined
    errorMensaje.value =
      datos?.errors?.texto?.[0] ?? datos?.message ?? 'No se pudo enviar el mensaje.'
  } finally {
    enviando.value = false
  }
}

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

    <div
      v-if="notas.length || puedeEscribir"
      class="rounded-xl border border-amber-200 bg-amber-50 px-3 py-2"
    >
      <p class="text-xs font-semibold text-amber-800">Notas y mensajes</p>
      <ul v-if="notas.length" class="mt-1 flex flex-col gap-1" aria-live="polite">
        <li
          v-for="(nota, i) in notas"
          :key="nota.id_nota ?? `n-${i}`"
          class="text-heading"
          :class="nota.origen === 'DESPACHADOR' ? 'pl-4' : ''"
        >
          <span class="text-xs text-body">{{ hora(nota.created_at) }} · {{ autor(nota) }}</span>
          <span class="block whitespace-pre-line">{{ nota.texto }}</span>
        </li>
      </ul>
      <form v-if="puedeEscribir" class="mt-2 flex items-end gap-2" @submit.prevent="enviar">
        <textarea
          v-model="mensaje"
          rows="1"
          maxlength="500"
          placeholder="Escribir al repartidor…"
          aria-label="Escribir al repartidor"
          class="min-h-9 flex-1 resize-none rounded-lg border border-default bg-white px-2 py-1.5 text-sm text-heading focus:ring-2 focus:ring-accent focus:outline-none"
          @keydown.enter.exact.prevent="enviar"
        />
        <button
          type="submit"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-sidebar-activo text-white disabled:opacity-50"
          :disabled="enviando || mensaje.trim() === ''"
          aria-label="Enviar al repartidor"
        >
          <Icon icon="tabler:send" width="16" height="16" aria-hidden="true" />
        </button>
      </form>
      <p v-if="errorMensaje" class="mt-1 text-xs text-red-600" role="alert">{{ errorMensaje }}</p>
    </div>
  </section>
</template>

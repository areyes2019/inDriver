<script setup lang="ts">
import UiAyudaTutorial from '@/components/ui/UiAyudaTutorial.vue'
import { nextTick, ref, watch } from 'vue'
import { Icon } from '@iconify/vue'
import UiBadge from '@/components/ui/UiBadge.vue'
import UiEstadoConexion from '@/components/ui/UiEstadoConexion.vue'
import { usePanelStore, type ConductorActivo } from '@/stores/panel'
import { useOrdenEstable } from '@/composables/useOrdenEstable'
import { iniciales } from '@/lib/iniciales'

/**
 * Flotilla en línea (specs tenant/014, tenant/023, tenant/027).
 *
 * Desde la spec tenant/027 no pide datos ni escucha el canal: lee de `usePanelStore`. Antes
 * recargaba la lista entera con cinco eventos distintos —a la vez que `MapaConductores` hacía lo
 * mismo por su cuenta contra el mismo endpoint—, lo que agotaba el limitador y dejaba el panel en
 * "No se pudo cargar" justo cuando más se movía la operación.
 */

interface Toast {
  id: string
  texto: string
}

/**
 * Si está abierta lo decide `PanelView`. Desde la spec tenant/047 (D-17) vive dentro del recuadro del
 * mapa, con su propia pestaña pegada a su borde izquierdo, y convive con el chat de WhatsApp.
 */
const props = withDefaults(
  defineProps<{
    abierto: boolean
    /** spec tenant/047, D-39: con el chat minimizado arriba a la derecha, la Flotilla empieza debajo. */
    despejarArriba?: boolean
  }>(),
  { despejarArriba: false },
)

const emit = defineEmits<{ 'colapso-terminado': []; alternar: [] }>()

const panel = usePanelStore()

const toasts = ref<Toast[]>([])

const {
  elementos: conductores,
  congelar,
  descongelar,
} = useOrdenEstable(
  () => panel.conductoresOrdenados,
  (conductor) => conductor.id_conductor,
)

/** Primera letra de la regla única de iniciales (spec tenant/033, D-16). */
function inicial(nombre: string): string {
  return Array.from(iniciales(nombre))[0] ?? ''
}

/**
 * `vehiculos` solo conserva `placa` y `marca`: `modelo`, `anio` y `color` se eliminaron en la
 * migración del 4 de septiembre, así que no hay más que mostrar aquí.
 */
function textoVehiculo(conductor: ConductorActivo): string {
  if (!conductor.placa) return 'Sin vehículo'

  return conductor.marca ? `${conductor.marca} ${conductor.placa}` : conductor.placa
}

function textoSaldo(viajes: number): string {
  return `Saldo: ${viajes} ${viajes === 1 ? 'viaje' : 'viajes'}`
}

/**
 * El badge NO sale de `conductores.disponibilidad`: la app del repartidor solo escribe DISPONIBLE
 * al conectarse y FUERA_DE_SERVICIO al desconectarse (spec tenant/013), nunca OCUPADO — pintar ese
 * enum diría "Disponible" para alguien que va manejando con el paquete encima. La verdad de si está
 * ocupado es traer un pedido en curso (spec tenant/023).
 */
function badge(conductor: ConductorActivo): { texto: string; color: 'green' | 'orange' } {
  return conductor.pedido_asignado
    ? { texto: 'Ocupado', color: 'orange' }
    : { texto: 'Disponible', color: 'green' }
}

function mostrarToast(texto: string) {
  const id = crypto.randomUUID()
  toasts.value.push({ id, texto })
  setTimeout(() => {
    toasts.value = toasts.value.filter((toast) => toast.id !== id)
  }, 4000)
}

/**
 * spec tenant/023 v1.1 (D-55): con 10 o 15 motos en la calle, el despachador ubica a una desde la
 * lista. La lista no mueve el mapa: deja la petición en el store y `MapaConductores` la atiende.
 */
function verEnMapa(conductor: ConductorActivo) {
  if (conductor.latitud === null || conductor.longitud === null) {
    mostrarToast(`Aún no hay ubicación de ${conductor.nombre}`)
    return
  }

  panel.enfocarConductor(conductor.id_conductor)
}

// El aviso de "se puso en línea" (spec tenant/019) sigue siendo cosa de la vista: el store solo
// anuncia quién entró y aquí se decide cómo se ve.
watch(
  () => panel.ultimaConexionDeConductor,
  (conexion) => {
    if (conexion) mostrarToast(`${conexion.nombre} está en línea`)
  },
)

function sinAnimacion(): boolean {
  return window.matchMedia('(prefers-reduced-motion: reduce)').matches
}

// Con movimiento reducido la transición no ocurre y `transitionend` nunca llegaría, así que el mapa
// se quedaría sin remedirse: se avisa en cuanto el DOM refleja el cambio.
watch(
  () => props.abierto,
  () => {
    if (sinAnimacion()) nextTick(() => emit('colapso-terminado'))
  },
)

function onTransitionEnd(event: TransitionEvent) {
  if (event.propertyName === 'transform' && event.target === event.currentTarget) {
    emit('colapso-terminado')
  }
}
</script>

<template>
  <aside
    class="panel-deslizante absolute bottom-0 right-0 z-20 flex w-[min(20rem,85%)] md:w-[min(20rem,45%)] flex-col bg-white shadow-xl transition-transform duration-[400ms] ease-in-out"
    :class="[
      abierto ? 'translate-x-0' : 'translate-x-full',
      despejarArriba ? 'top-0 md:top-14' : 'top-0',
    ]"
    aria-label="Flotilla"
    data-tapa-mapa="derecha"
    @transitionend="onTransitionEnd"
  >
    <!-- spec tenant/047, D-17: la pestaña va pegada al borde izquierdo del panel; cerrado, queda en el
         borde derecho del recuadro del mapa. -->
    <button
      type="button"
      class="absolute right-full top-3 flex h-9 w-9 items-center justify-center rounded-l-lg bg-white shadow-md transition-colors hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent"
      :class="abierto ? 'text-sidebar-activo' : 'text-heading'"
      :aria-expanded="abierto"
      :aria-label="abierto ? 'Cerrar la Flotilla' : 'Abrir la Flotilla'"
      @click="emit('alternar')"
    >
      <Icon icon="tabler:car" width="20" height="20" aria-hidden="true" />
    </button>
    <div class="flex min-h-0 flex-1 flex-col" :inert="!abierto">
      <header class="flex items-center justify-between gap-2 border-b border-default px-4 py-3">
        <div class="flex min-w-0 items-center gap-2">
          <Icon icon="flat-color-icons:automotive" width="18" height="18" aria-hidden="true" />
          <h2 class="truncate text-xs font-semibold uppercase tracking-wide text-body">Flotilla</h2>
          <UiAyudaTutorial numero="05" />
          <UiEstadoConexion punto :estado="panel.conexion" :desincronizado="panel.desincronizado" />
        </div>
        <!-- RN-24: el contador cambia con una transición en vez de saltar de un número a otro. -->
        <Transition name="contador" mode="out-in">
          <span
            :key="panel.enLinea"
            class="shrink-0 rounded-full border border-success-text/20 bg-success-bg px-2.5 py-1 text-xs font-semibold text-success-text"
          >
            {{ panel.enLinea }} en línea
          </span>
        </Transition>
      </header>

      <UiEstadoConexion
        :estado="panel.conexion"
        :desincronizado="panel.desincronizado"
        @actualizar="panel.sincronizar()"
      />

      <div class="flex-1 overflow-y-auto px-4" @pointerenter="congelar" @pointerleave="descongelar">
        <!-- RN-16: esqueleto solo mientras no hay nada; después la lista ya no se vacía nunca. -->
        <ul v-if="!panel.hayDatos" class="flex flex-col" aria-hidden="true">
          <li
            v-for="n in 3"
            :key="n"
            class="flex animate-pulse items-start gap-3 border-b border-default py-3"
          >
            <span class="h-9 w-9 shrink-0 rounded-full bg-slate-200"></span>
            <div class="flex-1 space-y-2">
              <div class="h-3 w-2/3 rounded bg-slate-200"></div>
              <div class="h-3 w-1/2 rounded bg-slate-100"></div>
            </div>
          </li>
        </ul>

        <p v-else-if="conductores.length === 0" class="py-4 text-sm text-body">
          No hay conductores activos
        </p>

        <TransitionGroup v-else tag="ul" name="lista" class="flex flex-col">
          <li
            v-for="conductor in conductores"
            :key="conductor.id_conductor"
            class="border-b border-default last:border-b-0"
          >
            <!-- spec tenant/023 v1.1: la fila entera es un botón que centra el mapa en la moto. -->
            <button
              type="button"
              class="flex w-full cursor-pointer items-start gap-3 py-3 text-left transition-colors duration-300 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-inset focus-visible:ring-accent"
              :class="
                panel.estaResaltado(`conductor:${conductor.id_conductor}`)
                  ? 'bg-accent-soft'
                  : 'hover:bg-slate-50'
              "
              :aria-label="`Ver a ${conductor.nombre} en el mapa`"
              @click="verEnMapa(conductor)"
            >
              <span
                class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-accent-soft text-sm font-semibold text-accent"
                aria-hidden="true"
              >
                {{ inicial(conductor.nombre) }}
              </span>
              <span class="min-w-0 flex-1">
                <span class="block truncate text-sm font-semibold text-heading">
                  {{ conductor.nombre }}
                </span>
                <span class="block truncate text-sm font-semibold text-success-text">
                  {{ textoSaldo(conductor.saldo_viajes) }}
                </span>
                <span class="block truncate text-xs text-body/70">
                  {{ textoVehiculo(conductor) }}
                </span>
              </span>
              <UiBadge :text="badge(conductor).texto" :color="badge(conductor).color" />
            </button>
          </li>
        </TransitionGroup>
      </div>
    </div>
  </aside>

  <!--
    Hermano del `<aside>`, no hijo: con el `transform` del panel, los avisos se irían con él al
    colapsarlo. Van abajo a la izquierda del recuadro del mapa (spec tenant/047, D-17), donde no los
    tapa la Flotilla abierta.
  -->
  <div class="pointer-events-none absolute bottom-4 left-4 z-30 flex flex-col gap-2">
    <TransitionGroup name="lista">
      <div
        v-for="toast in toasts"
        :key="toast.id"
        class="pointer-events-auto rounded bg-heading px-4 py-2 text-sm text-white shadow-lg"
      >
        {{ toast.texto }}
      </div>
    </TransitionGroup>
  </div>
</template>

<style scoped>
/* RN-21: entrada, salida y reacomodo animados, con la misma gramática que "Viajes en turno". */
.lista-enter-active,
.lista-leave-active,
.lista-move {
  transition:
    opacity 200ms ease,
    transform 300ms ease;
}

.lista-enter-from {
  opacity: 0;
  transform: translateX(12px);
}

.lista-leave-to {
  opacity: 0;
  transform: translateX(12px);
}

.lista-leave-active {
  position: absolute;
  width: calc(100% - 2rem);
}

.contador-enter-active,
.contador-leave-active {
  transition:
    opacity 150ms ease,
    transform 150ms ease;
}

.contador-enter-from {
  opacity: 0;
  transform: translateY(-4px);
}

.contador-leave-to {
  opacity: 0;
  transform: translateY(4px);
}

/* RN-27: se respeta la preferencia de movimiento reducido del sistema operativo. */
@media (prefers-reduced-motion: reduce) {
  .lista-enter-active,
  .lista-leave-active,
  .lista-move,
  .contador-enter-active,
  .contador-leave-active {
    transition: none;
  }

  .lista-enter-from,
  .lista-leave-to,
  .contador-enter-from,
  .contador-leave-to {
    transform: none;
  }
}
</style>

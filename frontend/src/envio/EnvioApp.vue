<script setup lang="ts">
import { Icon } from '@iconify/vue'
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { iniciales } from '@/lib/iniciales'
import MapService from '@/services/maps/MapService'
import type { Coordenada } from '../pide/api/tipos'
import LineaProgreso from '../pide/components/LineaProgreso.vue'
import MapaCliente from '../pide/components/MapaCliente.vue'
import TarjetaRepartidor from '../pide/components/TarjetaRepartidor.vue'
import { estaBuscando, mensajeDe } from '../pide/lib/estados'
import { minutosRestantes } from '../pide/lib/geo'
import { avisarDesvio, NoDisponible, pedirEnvio, urlApi, type Envio, type Flotilla } from './api'
import { enlaceWhatsapp, leerDireccion } from './lib/enlaces'
import { crearContadorDeDesvio } from './lib/desvio'
import { escucharEnvio } from './tiempoReal'

/**
 * Seguimiento por enlace de un pedido de WhatsApp (spec tenant/043, §6). Página pública y ligera,
 * aparte de la app de clientes (D-11): sin sesión, sin "Instalar" y sin depender de que la app esté
 * prendida en la flotilla.
 */
const ID = 'mapa-envio'
const RESPALDO_MS = 15_000
/** RN-13: el servidor recalcula a lo más cada 30 segundos; avisar más seguido no sirve de nada. */
const ENTRE_AVISOS_DE_DESVIO_MS = 30_000

const direccion = leerDireccion(window.location.pathname)
const envio = ref<Envio | null>(null)
const noDisponible = ref<Flotilla | null | false>(false)
const errorDeRed = ref(false)
const caido = ref(false)
const mapaListo = ref(false)
const minutos = ref<number | null>(null)

let rutaDibujada = ''
let motoPuesta = false
let ultimoAvisoDeDesvio = 0
const desvio = crearContadorDeDesvio()
let dejarDeEscuchar: (() => void) | null = null
let respaldo: ReturnType<typeof setInterval> | null = null

const conMapa = computed(() => Boolean(envio.value && !envio.value.terminado && envio.value.tramo))
const buscando = computed(() => (envio.value ? estaBuscando(envio.value.estado) : false))
const whatsapp = computed(() =>
  envio.value?.repartidor
    ? enlaceWhatsapp(envio.value.repartidor.telefono, envio.value.numero)
    : null,
)
const entregado = computed(
  () => envio.value?.estado === 'ENTREGADO' || envio.value?.estado === 'DEVUELTO',
)
const nombreFlotilla = computed(
  () => envio.value?.flotilla.nombre || (noDisponible.value ? noDisponible.value.nombre : ''),
)

onMounted(async () => {
  if (!direccion) {
    noDisponible.value = null
    return
  }
  // "Avísale a quien recibe" (§7): el servidor arma el chat con el teléfono de quien recibe.
  if (direccion.avisar) {
    window.location.replace(urlApi(direccion.slug, direccion.clave, '/avisar'))
    return
  }

  await cargar()
  if (!envio.value || envio.value.terminado) return

  dejarDeEscuchar = escucharEnvio(direccion.slug, direccion.clave, {
    posicion: moverMoto,
    actualizado: () => void cargar(),
    caido: (si) => (caido.value = si),
  })
})

onBeforeUnmount(() => {
  dejarDeEscuchar?.()
  detenerRespaldo()
})

async function cargar(): Promise<void> {
  if (!direccion) return
  try {
    const datos = await pedirEnvio(direccion.slug, direccion.clave)
    const antes = envio.value
    envio.value = datos
    errorDeRed.value = false
    document.title = `Envío ${datos.numero} · ${datos.flotilla.nombre}`

    if (datos.terminado) {
      dejarDeEscuchar?.()
      dejarDeEscuchar = null
      detenerRespaldo()
      return
    }
    if (mapaListo.value && antes) {
      await nextTick()
      dibujarRuta()
      if (datos.posicion) moverMoto(datos.posicion)
    }
  } catch (e) {
    if (e instanceof NoDisponible) {
      envio.value = null
      noDisponible.value = e.flotilla
      dejarDeEscuchar?.()
      detenerRespaldo()
      return
    }
    // Sin red al abrir: se ve el aviso y el respaldo vuelve a intentar.
    if (!envio.value) errorDeRed.value = true
  }
}

// ---- Mapa ----------------------------------------------------------------------------------

function alListo(ok: boolean): void {
  mapaListo.value = ok
  rutaDibujada = ''
  motoPuesta = false
  const e = envio.value
  if (!ok || !e?.recogida || !e.entrega) return
  MapService.addMarker(ID, 'recogida', e.recogida, { color: '#16A34A', title: 'Recogida' })
  MapService.addMarker(ID, 'entrega', e.entrega, { color: '#DC2626', title: 'Entrega' })
  dibujarRuta()
  if (e.posicion) moverMoto(e.posicion)
}

/** El destino del tramo: la recogida al ir por el paquete y al regresar, la entrega al llevarlo. */
function destino(e: Envio): Coordenada | null {
  return e.tramo === 'ENTREGA' ? e.entrega : e.recogida
}

/**
 * RN-12 y RN-14: la ruta guardada por el servidor; sin ella, una recta hasta el destino. Hacia la
 * recogida va punteada, como en la app de clientes.
 */
function dibujarRuta(): void {
  const e = envio.value
  if (!mapaListo.value || !e?.tramo) {
    MapService.clearRoute(ID, 'ruta')
    rutaDibujada = ''
    minutos.value = null
    return
  }
  const hasta = destino(e)
  const desde = e.tramo === 'ENTREGA' && !e.posicion ? e.recogida : e.posicion
  const trazo = e.ruta?.puntos ?? (desde && hasta ? [desde, hasta] : [])
  const huella = `${e.tramo}:${JSON.stringify(trazo)}`
  if (huella === rutaDibujada || trazo.length < 2) return

  rutaDibujada = huella
  desvio.reiniciar()
  MapService.drawPath(ID, 'ruta', trazo, {
    color: '#6D28D9',
    estilo: e.tramo === 'RECOGIDA' ? 'GUIONES' : 'SOLIDO',
    preserveViewport: motoPuesta,
  })
  calcularMinutos()
}

function moverMoto(posicion: Coordenada): void {
  const e = envio.value
  if (!e?.repartidor || !e.tramo || !mapaListo.value) return
  e.posicion = posicion

  if (!motoPuesta) {
    MapService.addMarker(ID, 'moto', posicion, {
      color: e.repartidor.color,
      iniciales: iniciales(e.repartidor.nombre),
      title: e.repartidor.nombre,
    })
    motoPuesta = true
  } else {
    // RN-15: solo se mueve el marcador; el mapa no se vuelve a cargar.
    MapService.updateMarker(ID, 'moto', posicion)
  }

  // RN-13 (1.2): dos posiciones seguidas fuera de la ruta; un salto del GPS no basta.
  if (desvio.registrar(MapService.trimRoute(ID, 'ruta', posicion) === 'FUERA_DEL_TRAZO'))
    avisarSiSeDesvio()
  calcularMinutos()
}

/** RN-08: proporcional a lo que falta de la ruta; en el regreso no se muestra. */
function calcularMinutos(): void {
  const e = envio.value
  const segundos = e?.ruta?.segundos
  if (!e?.posicion || !e.ruta || !segundos) {
    minutos.value = null
    return
  }
  minutos.value = minutosRestantes(e.ruta.puntos, e.posicion, segundos / 60)
}

function avisarSiSeDesvio(): void {
  if (!direccion || Date.now() - ultimoAvisoDeDesvio < ENTRE_AVISOS_DE_DESVIO_MS) return
  ultimoAvisoDeDesvio = Date.now()
  // Si el servidor recalcula, avisa por el canal y la página vuelve a cargar (evento `actualizado`).
  void avisarDesvio(direccion.slug, direccion.clave)
}

// ---- Respaldo cuando se corta la conexión (RN-11) -------------------------------------------

function detenerRespaldo(): void {
  if (respaldo) clearInterval(respaldo)
  respaldo = null
}

watch(caido, (si) => {
  detenerRespaldo()
  if (si) {
    respaldo = setInterval(() => {
      if (!document.hidden) void cargar()
    }, RESPALDO_MS)
  } else {
    void cargar()
  }
})
</script>

<template>
  <!-- Enlace vencido o que no existe (RN-03): mismo texto en los dos casos -->
  <main
    v-if="noDisponible !== false"
    class="flex min-h-dvh flex-col items-center justify-center px-6 text-center"
  >
    <span class="flex size-24 items-center justify-center rounded-full bg-morado-50">
      <Icon icon="tabler:map-pin" class="size-12 text-morado-500" />
    </span>
    <h1 class="mt-6 font-titulo text-2xl font-extrabold text-tinta">
      Este seguimiento ya no está disponible
    </h1>
    <p v-if="nombreFlotilla" class="mt-2 text-suave">{{ nombreFlotilla }}</p>
  </main>

  <main
    v-else-if="errorDeRed"
    class="flex min-h-dvh flex-col items-center justify-center gap-4 px-6 text-center"
  >
    <Icon icon="tabler:wifi-off" class="size-12 text-morado-500" />
    <p class="text-tinta">No pudimos cargar tu envío. Revisa tu conexión.</p>
    <button
      type="button"
      class="rounded-full bg-morado-700 px-6 py-3 font-semibold text-white active:opacity-80"
      @click="cargar"
    >
      Intentar de nuevo
    </button>
  </main>

  <main v-else-if="envio" class="flex min-h-dvh flex-col bg-white">
    <!-- Encabezado: la marca de la flotilla y el folio -->
    <header class="pt-seguro flex items-center gap-3 px-4 pb-3">
      <img
        v-if="envio.flotilla.logoUrl"
        :src="envio.flotilla.logoUrl"
        :alt="envio.flotilla.nombre"
        class="size-10 rounded-full object-cover"
      />
      <span
        v-else
        class="flex size-10 items-center justify-center rounded-full bg-morado-100"
        aria-hidden="true"
      >
        <Icon icon="tabler:motorbike" class="size-6 text-morado-700" />
      </span>
      <div class="min-w-0">
        <p class="truncate font-semibold text-tinta">{{ envio.flotilla.nombre }}</p>
        <p class="text-sm text-suave">Envío {{ envio.numero }}</p>
      </div>
    </header>

    <Transition name="pantalla">
      <div
        v-if="caido && !envio.terminado"
        class="flex items-center justify-center gap-2 bg-tinta px-4 py-1.5 text-sm font-medium text-white"
        role="status"
      >
        <Icon icon="tabler:wifi-off" class="size-4" /> Reconectando…
      </div>
    </Transition>

    <!-- Terminado: solo el mensaje final, sin mapa (D-04) -->
    <section
      v-if="envio.terminado"
      class="flex flex-1 flex-col items-center justify-center px-6 pb-12 text-center"
    >
      <span
        class="flex size-24 items-center justify-center rounded-full"
        :class="entregado ? 'bg-green-100' : 'bg-red-50'"
      >
        <Icon
          :icon="entregado ? 'tabler:circle-check' : 'tabler:x'"
          class="size-14"
          :class="entregado ? 'text-exito' : 'text-peligro'"
        />
      </span>
      <h1 class="mt-6 font-titulo text-3xl font-extrabold text-tinta" aria-live="polite">
        {{ mensajeDe(envio.estado, envio.sinRepartidor) }}
      </h1>
      <p class="mt-2 text-suave">Gracias por enviar con {{ envio.flotilla.nombre }}.</p>
    </section>

    <!-- Buscando repartidor: pasa si el repartidor soltó el envío -->
    <section
      v-else-if="buscando"
      class="flex flex-1 flex-col items-center justify-center px-6 pb-12 text-center"
    >
      <span class="flex size-24 items-center justify-center rounded-full bg-morado-50">
        <Icon icon="tabler:motorbike" class="moto-avanza size-12 text-morado-700" />
      </span>
      <h1 class="mt-6 font-titulo text-2xl font-extrabold text-tinta" aria-live="polite">
        Estamos buscando un repartidor
      </h1>
      <p class="mt-2 text-suave">Esta página se actualiza sola.</p>
    </section>

    <!-- Seguimiento -->
    <template v-else>
      <div v-if="conMapa" class="relative h-[55dvh] shrink-0">
        <MapaCliente
          :id="ID"
          :centro="envio.posicion ?? envio.recogida ?? { lat: 0, lng: 0 }"
          @listo="alListo"
        />
      </div>

      <!-- RN-16: la tarjeta va debajo del mapa, sin encimarse: el logotipo y las condiciones de
           Google quedan a la vista en la esquina inferior. -->
      <section class="flex-1 rounded-t-[2rem] bg-white px-5 pt-5 pb-8 shadow-flotante">
        <h1 class="font-titulo text-2xl font-extrabold text-tinta" aria-live="polite">
          {{ mensajeDe(envio.estado, envio.sinRepartidor) }}
        </h1>

        <div class="mt-5">
          <LineaProgreso :estado="envio.estado" />
        </div>

        <div v-if="envio.repartidor" class="mt-6 rounded-3xl bg-fondo p-4">
          <TarjetaRepartidor
            :repartidor="envio.repartidor"
            :minutos="minutos"
            :numero="envio.numero"
            :whatsapp="whatsapp ?? undefined"
          />
        </div>

        <dl v-if="envio.entrega" class="mt-5 space-y-1 text-sm">
          <div class="flex justify-between gap-6">
            <dt class="text-suave">Recogida</dt>
            <dd class="truncate text-right">{{ envio.recogida?.direccion }}</dd>
          </div>
          <div class="flex justify-between gap-6">
            <dt class="text-suave">Entrega</dt>
            <dd class="truncate text-right">{{ envio.entrega.direccion }}</dd>
          </div>
        </dl>

        <!-- spec tenant/044, §6.4 -->
        <p v-if="envio.promocionCodigo" class="mt-4 text-sm font-semibold text-exito">
          🎁 Envío gratis con {{ envio.promocionCodigo }}
        </p>
      </section>
    </template>
  </main>

  <main v-else class="flex min-h-dvh items-center justify-center" aria-busy="true">
    <Icon icon="tabler:refresh" class="size-8 animate-spin text-morado-500" />
  </main>
</template>

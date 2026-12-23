<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import mapService from '@/services/maps/MapService'
import type { LatLngLike, ResultadoRecorte } from '@/services/maps/types'
import { SALTO_MS, ZOOM_ENFOQUE, rellenoPorPaneles } from '@/services/maps/enfoqueConPaneles'
import { iniciales } from '@/lib/iniciales'
import { useTenantAuthStore } from '@/stores/tenantAuth'
import { usePanelStore, type ConductorActivo } from '@/stores/panel'
import { sePuedeModificarRuta } from '@/lib/estadosPedido'
import TarjetaConductorMapa from './TarjetaConductorMapa.vue'

const emit = defineEmits<{ modificarRuta: [idPedido: number] }>()

/**
 * Mapa del Panel (specs tenant/009, tenant/021, tenant/026, tenant/027).
 *
 * Desde la spec tenant/027 no pide `/conductores/activos` ni escucha el canal: lee el mismo
 * `usePanelStore` que la lista de flotilla. Antes tenía su propia copia de los conductores y la
 * recargaba con cinco eventos, en paralelo con `ConductoresActivos` haciendo lo mismo — dos
 * peticiones idénticas por evento, contra el limitador que las dos compartían.
 */

const CONTAINER_ID = 'mapa-conductores'
const tenantAuth = useTenantAuthStore()
const panel = usePanelStore()

/**
 * RN-14 de la spec tenant/026: cada cuánto se repide la ruta del tramo H1 mientras el conductor
 * avanza. RN-24 usa la misma cadencia para repedir la de H2 mientras el conductor siga fuera de ella.
 */
const REDIBUJO_METROS = 50
const REDIBUJO_MS = 15_000

const mapaListo = ref(false)

/** Ids con marcador puesto ahora mismo, para saber cuándo hay que rehacer el conjunto. */
let idsConMarcador = new Set<number>()
/** Desde dónde y cuándo se trazó la línea de cada conductor, para no repedirla en cada punto. */
const ultimoTrazo = new Map<number, { hito: 'H1' | 'H2'; desde: LatLngLike; en: number }>()
/** Última línea pedida por conductor, para distinguir "cambió el hito" de "solo se movió". */
const ultimoSeguimiento = new Map<number, string>()

function rutaId(idConductor: number): string {
  return `ruta-${idConductor}`
}

function posicionDe(conductor: ConductorActivo): LatLngLike | null {
  if (conductor.latitud === null || conductor.longitud === null) return null
  return { lat: conductor.latitud, lng: conductor.longitud }
}

/** Haversine, en metros. Solo se usa para decidir si vale la pena repedir la ruta. */
function metrosEntre(a: LatLngLike, b: LatLngLike): number {
  const radio = 6371000
  const dLat = ((b.lat - a.lat) * Math.PI) / 180
  const dLng = ((b.lng - a.lng) * Math.PI) / 180
  const lat1 = (a.lat * Math.PI) / 180
  const lat2 = (b.lat * Math.PI) / 180
  const h = Math.sin(dLat / 2) ** 2 + Math.sin(dLng / 2) ** 2 * Math.cos(lat1) * Math.cos(lat2)
  return 2 * radio * Math.asin(Math.sqrt(h))
}

/**
 * Acorta el tramo H2 hasta donde va el conductor (spec tenant/026, RN-23). Lee la posición del store
 * porque también corre al terminar un trazado, y mientras Directions contestaba pudo haberse movido:
 * recargar el Panel a medio viaje debe mostrar solo lo que falta, no la ruta entera.
 */
function recortarHastaConductor(idConductor: number): ResultadoRecorte {
  const conductor = panel.conductores.get(idConductor)
  if (!conductor || conductor.pedido_asignado?.seguimiento?.hito !== 'H2') return 'SIN_TRAZO'

  const posicion = posicionDe(conductor)
  if (!posicion) return 'SIN_TRAZO'

  return mapService.trimRoute(CONTAINER_ID, rutaId(idConductor), posicion)
}

/** RN-14: no repedir la ruta si desde el último trazo del mismo hito no pasó lo suficiente. */
function trazoReciente(idConductor: number, hito: 'H1' | 'H2', ahora: LatLngLike): boolean {
  const previo = ultimoTrazo.get(idConductor)

  return (
    previo?.hito === hito &&
    metrosEntre(previo.desde, ahora) < REDIBUJO_METROS &&
    Date.now() - previo.en < REDIBUJO_MS
  )
}

/**
 * Una línea por conductor (spec tenant/026, RN-16): `drawRoute` reusa el mismo `routeId`, así que
 * entrar a H2 borra la de H1 sin que haya que limpiarla aparte. Sin envío activo no hay línea (RN-21).
 *
 * `desdeConductor` traza desde la posición viva aunque el servidor mande un origen fijo: es como se
 * rehace H2 cuando el conductor tomó otra calle (RN-24).
 */
function dibujarTramo(conductor: ConductorActivo, desdeConductor = false) {
  const seguimiento = conductor.pedido_asignado?.seguimiento ?? null

  if (!seguimiento) {
    mapService.clearRoute(CONTAINER_ID, rutaId(conductor.id_conductor))
    ultimoTrazo.delete(conductor.id_conductor)
    return
  }

  const origen = desdeConductor
    ? posicionDe(conductor)
    : (seguimiento.origen ?? posicionDe(conductor))
  if (!origen) return

  mapService
    .drawRoute(CONTAINER_ID, rutaId(conductor.id_conductor), [origen, seguimiento.destino], {
      color: seguimiento.color,
      estilo: seguimiento.estilo,
      preserveViewport: true,
    })
    .then(() => recortarHastaConductor(conductor.id_conductor))

  ultimoTrazo.set(conductor.id_conductor, {
    hito: seguimiento.hito,
    desde: origen,
    en: Date.now(),
  })
}

/**
 * Redibuja solo cuando hace falta. Un cambio de hito o de destino manda siempre; si la línea es la
 * misma, el tramo H1 sigue a la moto con la cadencia de la spec tenant/026 (RN-14), porque repedirle
 * una ruta a Directions en cada punto sería absurdo cuando el dibujo casi no cambia. El tramo H2 se
 * acorta sobre el trazo que ya se tiene (RN-15) y solo se repide, con esa misma cadencia, cuando el
 * conductor se salió de él (RN-24).
 */
function dibujarTramoSiCambio(conductor: ConductorActivo, forzar: boolean) {
  const seguimiento = conductor.pedido_asignado?.seguimiento ?? null
  const firma = JSON.stringify(seguimiento)
  const cambio = ultimoSeguimiento.get(conductor.id_conductor) !== firma
  ultimoSeguimiento.set(conductor.id_conductor, firma)

  if (!seguimiento) {
    if (cambio || forzar) dibujarTramo(conductor)
    return
  }

  if (cambio || forzar) {
    dibujarTramo(conductor)
    return
  }

  const ahora = posicionDe(conductor)

  if (seguimiento.hito === 'H2') {
    // Se recorta con la posición real, no con la del marcador animado: el marcador va un intervalo
    // atrás, y eso se confundiría con un desvío.
    if (recortarHastaConductor(conductor.id_conductor) !== 'FUERA_DEL_TRAZO') return
    if (!ahora || trazoReciente(conductor.id_conductor, 'H2', ahora)) return

    dibujarTramo(conductor, true)
    return
  }

  if (!ahora || trazoReciente(conductor.id_conductor, 'H1', ahora)) return

  dibujarTramo(conductor)
}

/**
 * spec tenant/047 v1.10 y spec tenant/033 v1.1 (D-10): el clic en el globo abre la tarjeta del
 * repartidor. Reemplaza al menú de la gotita de la spec tenant/046 (§12), cuyo "Modificar ruta" sigue
 * dentro de la tarjeta.
 */
const elementoTarjeta = document.createElement('div')
const conductorTarjeta = computed(() =>
  panel.tarjetaAbierta === null ? null : (panel.conductores.get(panel.tarjetaAbierta) ?? null),
)

/** spec tenant/046, §12: los envíos del conductor que todavía se pueden modificar. */
const enviosModificables = computed(() => {
  const id = panel.tarjetaAbierta
  const puedeModificar = tenantAuth.usuario?.modificar_ruta === true && !tenantAuth.esEspectador
  if (id === null || !puedeModificar) return []

  return [...panel.viajes.values()]
    .filter((viaje) => viaje.id_conductor === id && sePuedeModificarRuta(viaje.estado))
    .map((viaje) => ({ id_pedido: viaje.id_pedido, numero_pedido: viaje.numero_pedido }))
})

function colgarTarjeta(idConductor: number) {
  mapService.mostrarTarjeta(CONTAINER_ID, String(idConductor), elementoTarjeta, () => {
    // Al abrir otra tarjeta se cierra la anterior: solo esa no debe cerrar la nueva.
    if (panel.tarjetaAbierta === idConductor) panel.cerrarTarjeta()
  })
}

watch(
  () => panel.tarjetaAbierta,
  (id) => {
    if (!mapaListo.value) return
    if (id === null) mapService.cerrarTarjeta(CONTAINER_ID)
    else colgarTarjeta(id)
  },
  // Después de pintar: Google mide la tarjeta al abrirla, y para entonces ya debe tener contenido.
  { flush: 'post' },
)

function modificarRuta(idPedido: number) {
  panel.cerrarTarjeta()
  emit('modificarRuta', idPedido)
}

/** spec tenant/033 v1.1, D-21: si cada globo lleva hoy la marca 📝. */
const marcaPuesta = new Map<number, boolean>()

function opcionesDeGlobo(conductor: ConductorActivo) {
  return {
    title: conductor.nombre,
    color: conductor.color,
    iniciales: iniciales(conductor.nombre),
    marca: (conductor.mensajes_sin_leer ?? 0) > 0,
  }
}

/**
 * Lleva el mapa al estado que dice el store. Mientras el conjunto de conductores visibles no cambie
 * —el caso normal, porque lo que llega todo el rato son posiciones— solo se mueven los marcadores:
 * `MapService` no expone quitar uno suelto, así que rehacer el conjunto se reserva para cuando
 * alguien entra o sale.
 */
function sincronizarMapa(lista: ConductorActivo[]) {
  if (!mapaListo.value) return

  const visibles = lista.filter((conductor) => posicionDe(conductor) !== null)
  const ids = new Set(visibles.map((conductor) => conductor.id_conductor))
  const mismoConjunto =
    ids.size === idsConMarcador.size && [...ids].every((id) => idsConMarcador.has(id))

  // RN-MD-21: si el repartidor de la tarjeta se desconectó, su globo ya no está y la tarjeta se cierra.
  if (panel.tarjetaAbierta !== null && !ids.has(panel.tarjetaAbierta)) panel.cerrarTarjeta()

  if (!mismoConjunto) {
    mapService.clearMarkers(CONTAINER_ID)
    mapService.clearRoutes(CONTAINER_ID)
    ultimoTrazo.clear()
    ultimoSeguimiento.clear()

    for (const conductor of visibles) {
      mapService.addMarker(
        CONTAINER_ID,
        String(conductor.id_conductor),
        posicionDe(conductor) as LatLngLike,
        {
          ...opcionesDeGlobo(conductor),
          onClick: () => void panel.abrirTarjeta(conductor.id_conductor),
        },
      )
      marcaPuesta.set(conductor.id_conductor, opcionesDeGlobo(conductor).marca)
      dibujarTramoSiCambio(conductor, true)
    }

    idsConMarcador = ids
    // Los globos se rehicieron: la tarjeta abierta se vuelve a colgar del nuevo.
    if (panel.tarjetaAbierta !== null) colgarTarjeta(panel.tarjetaAbierta)
    return
  }

  for (const conductor of visibles) {
    mapService.updateMarker(
      CONTAINER_ID,
      String(conductor.id_conductor),
      posicionDe(conductor) as LatLngLike,
    )
    dibujarTramoSiCambio(conductor, false)

    const opciones = opcionesDeGlobo(conductor)
    if (marcaPuesta.get(conductor.id_conductor) !== opciones.marca) {
      mapService.actualizarIcono(CONTAINER_ID, String(conductor.id_conductor), opciones)
      marcaPuesta.set(conductor.id_conductor, opciones.marca)
    }
  }
}

watch(() => panel.conductoresOrdenados, sincronizarMapa)

onBeforeUnmount(() => panel.cerrarTarjeta())

/**
 * Lo que tapan los paneles que flotan sobre el mapa (`data-tapa-mapa`), medido en el momento del
 * clic: cualquiera puede estar colapsado y entonces queda fuera de la ventana.
 */
function medirRelleno() {
  const contenedor = document.getElementById(CONTAINER_ID)
  if (!contenedor) return { izquierda: 0, derecha: 0 }

  const rects = (lado: 'izquierda' | 'derecha') =>
    Array.from(document.querySelectorAll<HTMLElement>(`[data-tapa-mapa="${lado}"]`)).map((el) =>
      el.getBoundingClientRect(),
    )

  return rellenoPorPaneles(contenedor.getBoundingClientRect(), rects('izquierda'), rects('derecha'))
}

/** spec tenant/023 v1.1 (D-55): clic en un conductor de la Flotilla, una sola vez, sin seguirlo. */
watch(
  () => panel.enfoqueConductor,
  (enfoque) => {
    if (!enfoque || !mapaListo.value) return

    const conductor = panel.conductoresOrdenados.find(
      (candidato) => candidato.id_conductor === enfoque.id_conductor,
    )
    const posicion = conductor ? posicionDe(conductor) : null
    if (!posicion) return

    mapService.enfocar(CONTAINER_ID, posicion, {
      zoomMinimo: ZOOM_ENFOQUE,
      relleno: medirRelleno(),
    })
    mapService.destacarMarcador(CONTAINER_ID, String(enfoque.id_conductor), SALTO_MS)
  },
)

/** spec tenant/047, D-27: el viaje sin repartidor se ubica por su punto de recogida. */
watch(
  () => panel.enfoquePunto,
  (enfoque) => {
    if (!enfoque || !mapaListo.value) return

    mapService.enfocar(
      CONTAINER_ID,
      { lat: enfoque.lat, lng: enfoque.lng },
      { zoomMinimo: ZOOM_ENFOQUE, relleno: medirRelleno() },
    )
  },
)

onMounted(async () => {
  if (!mapService.hasApiKey()) return

  await mapService.initialize(CONTAINER_ID, { zoom: 12 })

  const ciudades = tenantAuth.usuario?.ciudades_tenant ?? []
  if (ciudades.length > 0) {
    mapService.fitToPositions(
      CONTAINER_ID,
      ciudades.map((ciudad) => ({ lat: ciudad.lat, lng: ciudad.lng, bounds: ciudad.bounds })),
    )
  }

  mapaListo.value = true
  // La carga inicial la hace el store; si ya llegó mientras se inicializaba Google, esto la pinta.
  sincronizarMapa(panel.conductoresOrdenados)
})

onBeforeUnmount(() => {
  mapService.destroy(CONTAINER_ID)
})

/**
 * spec tenant/023: el mapa es el fondo de todo el Panel y el panel de flotilla se colapsa encima de
 * él. Google no se entera solo de que su contenedor cambió de ancho, así que `PanelView` llama a
 * esto al terminar la animación.
 */
defineExpose({
  redimensionar: () => mapService.resize(CONTAINER_ID),
})
</script>

<template>
  <div
    v-if="mapService.hasApiKey()"
    :id="CONTAINER_ID"
    class="h-full w-full"
    data-testid="mapa-conductores"
  />
  <Teleport v-if="conductorTarjeta" :to="elementoTarjeta">
    <TarjetaConductorMapa
      :conductor="conductorTarjeta"
      :envios="enviosModificables"
      @cerrar="panel.cerrarTarjeta()"
      @modificar-ruta="modificarRuta"
    />
  </Teleport>
  <p v-else class="p-5 text-sm text-black/50">
    Configura la clave de Google Maps para ver el mapa.
  </p>
</template>

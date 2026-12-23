import { importLibrary, setOptions } from '@googlemaps/js-api-loader'
import BaseProvider from './BaseProvider'
import { dimensionesGlobo, urlGlobo } from './globoConductor'
import { desplazamientoX, zoomDeEnfoque, type RellenoHorizontal } from './enfoqueConPaneles'
import { estadoDeSugerencia } from './sugerencias'
import { sesionPlacesVencida } from './sesionPlaces'
import {
  iniciarMovimiento,
  planearMovimiento,
  posicionEnTramo,
  type MovimientoMarcador,
} from './interpolacionMarcador'
import { AVANCE_INICIAL, calcularAvance, trazoRestante, type AvanceRuta } from './recorteRuta'
import type {
  AccionMenuMarcador,
  AddressSuggestion,
  EstiloRuta,
  FitTarget,
  LatLngBoundsLike,
  LatLngLike,
  MapInitOptions,
  MarkerOptions,
  PolygonDrawOptions,
  ResolvedAddress,
  ResolvedCity,
  ResultadoRecorte,
  RouteOptions,
  RouteResult,
} from './types'

interface MapInstance {
  map: google.maps.Map
  markers: Map<string, google.maps.Marker>
  /** Hacia dónde se desliza cada marcador (spec tenant/028, §19). */
  movimientos: Map<string, MovimientoMarcador>
  /** Cuadro de animación pendiente; `null` si no hay ningún marcador en movimiento. */
  cuadroPendiente: number | null
  routes: Map<string, google.maps.Polyline>
  /** Trazo completo de cada línea y hasta dónde va recortado (spec tenant/026, RN-23). */
  recortes: Map<string, { trazo: LatLngLike[]; avance: AvanceRuta }>
  /** Último dibujo pedido por línea: una respuesta tardía de Directions no debe pintarse (RN-26). */
  dibujosVigentes: Map<string, number>
  ultimoDibujo: number
  directionsService: google.maps.DirectionsService
  polygon?: google.maps.Polygon
  polygonListeners: google.maps.MapsEventListener[]
  /**
   * El menú abierto sobre un marcador (spec tenant/046, §12) o la tarjeta del repartidor (spec
   * tenant/047 v1.10); uno a la vez.
   */
  menu?: google.maps.InfoWindow
  /** Quién se entera cuando se cierra la tarjeta abierta (su ✕ o un clic en el mapa). */
  alCerrarTarjeta?: () => void
  clicEnMapa?: google.maps.MapsEventListener
}

declare global {
  interface Window {
    gm_authFailure?: () => void
  }
}

// Ciudad de México — centro ficticio de respaldo, usado hasta que exista una ubicación real
// configurable por tenant.
const DEFAULT_CENTER: LatLngLike = { lat: 19.4326, lng: -99.1332 }

/** Holgura sobre el radio de la zona: una dirección en la orilla no debe quedar fuera. */
const HOLGURA_BUSQUEDA_M = 3_000

/**
 * Del centro del rectángulo a su esquina más lejana, más la holgura: ninguna sugerencia dentro de
 * la zona puede estar más lejos que esto.
 */
function radioDelRectangulo(bounds: LatLngBoundsLike, centro: LatLngLike): number {
  const aRad = (grados: number) => (grados * Math.PI) / 180
  const dLat = aRad(bounds.north - centro.lat)
  const dLng = aRad(bounds.east - centro.lng)
  const a =
    Math.sin(dLat / 2) ** 2 +
    Math.cos(aRad(centro.lat)) * Math.cos(aRad(bounds.north)) * Math.sin(dLng / 2) ** 2

  return 2 * 6_371_000 * Math.asin(Math.sqrt(a)) + HOLGURA_BUSQUEDA_M
}

let loaderPromise: Promise<void> | null = null

/** Carga el SDK de Google Maps una sola vez, sin importar cuántos mapas se inicialicen. */
function loadSdk(apiKey: string): Promise<void> {
  if (!loaderPromise) {
    // Evita que el error de autenticación de Google muestre un alert bloqueante; en su lugar
    // deja un aviso en consola con instrucciones.
    window.gm_authFailure = () => {
      console.warn(
        '⚠️ Google Maps: error de autenticación. Verifica VITE_GOOGLE_MAPS_API_KEY y el referente autorizado en Google Cloud Console.',
      )
    }

    setOptions({ key: apiKey })
    // `maps` trae Map/Marker/Polyline/Polygon, `places` el autocompletado y `routes` Directions.
    // No se carga `drawing`: `DrawingManager` está deprecado desde la versión 3.65 de la API
    // (ver "Decisión técnica" de tenant/016-geocerca-area-servicio.md) — el polígono de la
    // geocerca se arma a mano con clics sobre el mapa (ver `enablePolygonDrawing`).
    loaderPromise = Promise.all([
      importLibrary('maps'),
      importLibrary('places'),
      importLibrary('routes'),
    ]).then(() => undefined)
  }
  return loaderPromise
}

export default class GoogleProvider extends BaseProvider {
  private apiKey = import.meta.env.VITE_GOOGLE_MAPS_API_KEY as string | undefined
  private instances = new Map<string, MapInstance>()
  /** Plazo pendiente del salto de cada marcador destacado (spec tenant/023 v1.1). */
  private saltos = new Map<google.maps.Marker, number>()
  private suggestionCache = new Map<string, google.maps.places.PlacePrediction>()

  async initialize(containerId: string, options: MapInitOptions = {}): Promise<void> {
    if (!this.apiKey) {
      throw new Error('VITE_GOOGLE_MAPS_API_KEY no está configurada.')
    }

    await loadSdk(this.apiKey)

    const el = document.getElementById(containerId)
    if (!el) {
      throw new Error(`Contenedor #${containerId} no encontrado.`)
    }

    const existing = this.instances.get(containerId)
    if (existing && existing.map.getDiv() === el) {
      return
    }
    if (existing) {
      this.destroy(containerId)
    }

    const map = new google.maps.Map(el, {
      center: options.center ?? DEFAULT_CENTER,
      zoom: options.zoom ?? 12,
      disableDefaultUI: true,
      zoomControl: true,
    })

    this.instances.set(containerId, {
      map,
      markers: new Map(),
      movimientos: new Map(),
      cuadroPendiente: null,
      routes: new Map(),
      recortes: new Map(),
      dibujosVigentes: new Map(),
      ultimoDibujo: 0,
      directionsService: new google.maps.DirectionsService(),
      polygonListeners: [],
    })
  }

  addMarker(
    containerId: string,
    markerId: string,
    position: LatLngLike,
    options: MarkerOptions = {},
  ): void {
    const instance = this.instances.get(containerId)
    if (!instance) return

    instance.markers.get(markerId)?.setMap(null)

    const marker = new google.maps.Marker({
      map: instance.map,
      position,
      title: options.title,
      label: options.icon,
      icon: this.iconoDeMarcador(options),
      draggable: options.draggable ?? false,
    })
    if (options.onDragEnd) {
      const alSoltar = options.onDragEnd
      marker.addListener('dragend', () => {
        const punto = marker.getPosition()
        if (punto) alSoltar({ lat: punto.lat(), lng: punto.lng() })
      })
    }
    if (options.onClick) marker.addListener('click', options.onClick)
    instance.markers.set(markerId, marker)
    instance.movimientos.set(markerId, iniciarMovimiento(position))
  }

  /** Desliza el marcador hasta la posición nueva en vez de brincar (spec tenant/028, §19). */
  updateMarker(containerId: string, markerId: string, position: LatLngLike): void {
    const instance = this.instances.get(containerId)
    const marker = instance?.markers.get(markerId)
    const actual = instance?.movimientos.get(markerId)
    if (!instance || !marker || !actual) return

    const siguiente = planearMovimiento(
      actual,
      marker.getPosition()?.toJSON() ?? actual.destino,
      position,
      performance.now(),
      this.puedeAnimar(),
    )
    if (!siguiente) return

    instance.movimientos.set(markerId, siguiente)

    if (!siguiente.tramo) {
      marker.setPosition(position)
      return
    }

    this.pedirCuadro(instance)
  }

  /**
   * Con la pestaña oculta el navegador pausa los cuadros, así que el marcador se coloca directo y al
   * volver ya está donde debe. `prefers-reduced-motion` es una preferencia de accesibilidad.
   */
  private puedeAnimar(): boolean {
    return !document.hidden && !window.matchMedia('(prefers-reduced-motion: reduce)').matches
  }

  private pedirCuadro(instance: MapInstance): void {
    if (instance.cuadroPendiente !== null) return

    instance.cuadroPendiente = requestAnimationFrame((ahora) =>
      this.avanzarMarcadores(instance, ahora),
    )
  }

  /** Un solo ciclo por mapa, que se detiene en cuanto no queda ningún marcador en movimiento. */
  private avanzarMarcadores(instance: MapInstance, ahora: number): void {
    instance.cuadroPendiente = null

    let quedanEnMovimiento = false

    instance.movimientos.forEach((movimiento, markerId) => {
      if (!movimiento.tramo) return

      const { posicion, terminado } = posicionEnTramo(movimiento.destino, movimiento.tramo, ahora)
      instance.markers.get(markerId)?.setPosition(posicion)

      if (terminado) {
        movimiento.tramo = null
      } else {
        quedanEnMovimiento = true
      }
    })

    if (quedanEnMovimiento) {
      this.pedirCuadro(instance)
    }
  }

  clearMarkers(containerId: string): void {
    const instance = this.instances.get(containerId)
    if (!instance) return
    if (instance.cuadroPendiente !== null) {
      cancelAnimationFrame(instance.cuadroPendiente)
      instance.cuadroPendiente = null
    }
    instance.movimientos.clear()
    instance.markers.forEach((marker) => marker.setMap(null))
    instance.markers.clear()
  }

  async drawRoute(
    containerId: string,
    routeId: string,
    points: LatLngLike[],
    options: RouteOptions = {},
  ): Promise<RouteResult | null> {
    const instance = this.instances.get(containerId)
    if (!instance || points.length < 2) return null

    instance.routes.get(routeId)?.setMap(null)
    instance.routes.delete(routeId)
    instance.recortes.delete(routeId)

    const dibujo = ++instance.ultimoDibujo
    instance.dibujosVigentes.set(routeId, dibujo)
    const sigueVigente = () => instance.dibujosVigentes.get(routeId) === dibujo

    const origin = points[0] as LatLngLike
    const destination = points[points.length - 1] as LatLngLike
    const color = options.color ?? '#6366F1'
    const trazo = this.opcionesDeTrazo(color, options.estilo)

    try {
      const response = await instance.directionsService.route({
        origin,
        destination,
        travelMode: google.maps.TravelMode.DRIVING,
      })

      const route = response.routes[0]
      const trazoCompleto =
        route?.overview_path.map((point) => ({ lat: point.lat(), lng: point.lng() })) ?? points

      // La línea se dibuja a mano en vez de con `DirectionsRenderer`: el renderer solo traslada a
      // su polilínea las propiedades de trazo (color, opacidad, grosor) y descarta `icons`, que es
      // con lo que se arman los guiones. El resultado era que el tramo H1 salía con la línea base
      // invisible (`strokeOpacity: 0`) y sin los símbolos encima — o sea, sin nada. Con `Polyline`
      // propia el trazo se aplica entero, igual que en la rama de respaldo de abajo y que en
      // `panda_express`.
      if (sigueVigente()) {
        this.pintarLinea(instance, routeId, trazoCompleto, trazo)

        // Lo que hacía `preserveViewport: false` del renderer: encuadrar la ruta recién trazada.
        if (!(options.preserveViewport ?? false) && route?.bounds) {
          instance.map.fitBounds(route.bounds)
        }
      }

      const leg = route?.legs[0]
      if (!leg?.distance || !leg?.duration) return null

      return {
        distance: leg.distance.text,
        duration: leg.duration.text,
        distanceKm: leg.distance.value / 1000,
        path: trazoCompleto,
      }
    } catch {
      // RN-20: si Directions no contesta, recta entre los extremos con el MISMO color y el mismo
      // estilo — degradar el trazo escondería que la ruta es aproximada.
      if (sigueVigente()) {
        this.pintarLinea(instance, routeId, points, trazo)
      }
      return null
    }
  }

  drawPath(
    containerId: string,
    routeId: string,
    path: LatLngLike[],
    options: RouteOptions = {},
  ): void {
    const instance = this.instances.get(containerId)
    if (!instance || path.length < 2) return

    // Un `drawRoute` del mismo id que siga en camino ya no debe pintar encima de esta.
    instance.dibujosVigentes.set(routeId, ++instance.ultimoDibujo)
    this.pintarLinea(
      instance,
      routeId,
      path,
      this.opcionesDeTrazo(options.color ?? '#6366F1', options.estilo),
    )

    if (!(options.preserveViewport ?? false)) {
      const limites = new google.maps.LatLngBounds()
      path.forEach((punto) => limites.extend(punto))
      instance.map.fitBounds(limites)
    }
  }

  private pintarLinea(
    instance: MapInstance,
    routeId: string,
    path: LatLngLike[],
    trazo: google.maps.PolylineOptions,
  ): void {
    instance.routes.get(routeId)?.setMap(null)
    instance.routes.set(
      routeId,
      new google.maps.Polyline({ map: instance.map, path, geodesic: true, ...trazo }),
    )
    instance.recortes.set(routeId, { trazo: path, avance: AVANCE_INICIAL })
  }

  /**
   * Borra de la línea lo que el conductor ya recorrió (spec tenant/026, RN-23). Trabaja sobre el
   * trazo ya calculado, sin consultar Directions. Si la línea aún no llega o el conductor va fuera
   * de ella no la toca, y lo dice en el resultado para que quien llama decida si pide otra ruta.
   */
  trimRoute(containerId: string, routeId: string, position: LatLngLike): ResultadoRecorte {
    const instance = this.instances.get(containerId)
    const recorte = instance?.recortes.get(routeId)
    const polilinea = instance?.routes.get(routeId)
    if (!recorte || !polilinea) return 'SIN_TRAZO'

    const resultado = calcularAvance(recorte.trazo, recorte.avance, position)
    if (resultado.tipo !== 'AVANZO') return resultado.tipo

    recorte.avance = resultado.avance
    polilinea.setPath(trazoRestante(recorte.trazo, resultado.avance))
    return 'RECORTADO'
  }

  getRoutePath(containerId: string, routeId: string): LatLngLike[] | null {
    return this.instances.get(containerId)?.recortes.get(routeId)?.trazo ?? null
  }

  /**
   * Google no tiene una propiedad "línea punteada": un trazo discontinuo se hace con la línea
   * invisible (`strokeOpacity: 0`) y un símbolo repetido encima. De ahí que `GUIONES` no sea un
   * parámetro más, sino otra forma de armar las opciones.
   */
  private opcionesDeTrazo(color: string, estilo?: EstiloRuta): google.maps.PolylineOptions {
    if (estilo !== 'GUIONES') {
      return { strokeColor: color, strokeWeight: 5 }
    }

    return {
      strokeColor: color,
      strokeOpacity: 0,
      icons: [
        {
          icon: {
            path: 'M 0,-1 0,1',
            strokeColor: color,
            strokeOpacity: 1,
            strokeWeight: 4,
            scale: 3,
          },
          offset: '0',
          repeat: '14px',
        },
      ],
    }
  }

  /**
   * Sin color, el pin rojo por defecto de Google. Con color e iniciales, el globo de la spec
   * tenant/033, anclado en la punta. Con solo color, un punto del color del conductor (spec
   * tenant/026, RN-18) para poder ligarlo de un vistazo con su polilínea.
   */
  private iconoDeMarcador(
    options: MarkerOptions,
  ): google.maps.Icon | google.maps.Symbol | undefined {
    if (!options.color) return undefined
    if (options.iniciales === undefined) return this.puntoDeColor(options.color)

    // La punta de la gota es la posición del conductor, con o sin la marca 📝 (spec 033 v1.1).
    const { ancho, alto, puntaX, puntaY } = dimensionesGlobo(options.marca)
    return {
      url: urlGlobo(options.color, options.iniciales, options.marca),
      scaledSize: new google.maps.Size(ancho, alto),
      anchor: new google.maps.Point(puntaX, puntaY),
    }
  }

  private puntoDeColor(color: string): google.maps.Symbol {
    return {
      path: google.maps.SymbolPath.CIRCLE,
      scale: 8,
      fillColor: color,
      fillOpacity: 1,
      strokeColor: '#FFFFFF',
      strokeWeight: 2,
    }
  }

  clearRoute(containerId: string, routeId: string): void {
    const instance = this.instances.get(containerId)
    if (!instance) return
    instance.routes.get(routeId)?.setMap(null)
    instance.routes.delete(routeId)
    instance.recortes.delete(routeId)
    instance.dibujosVigentes.delete(routeId)
  }

  clearRoutes(containerId: string): void {
    const instance = this.instances.get(containerId)
    if (!instance) return
    instance.routes.forEach((route) => route.setMap(null))
    instance.routes.clear()
    instance.recortes.clear()
    instance.dibujosVigentes.clear()
  }

  /** Centro actual del mapa (spec tenant/035, "Elegir en el mapa"), o `null` si aún no hay mapa. */
  getCenter(containerId: string): LatLngLike | null {
    return this.instances.get(containerId)?.map.getCenter()?.toJSON() ?? null
  }

  centerOn(containerId: string, position: LatLngLike, zoom?: number): void {
    const instance = this.instances.get(containerId)
    if (!instance) return
    instance.map.setCenter(position)
    if (zoom !== undefined) {
      instance.map.setZoom(zoom)
    }
  }

  /**
   * Centra `position` en el hueco que dejan los paneles que flotan sobre el mapa y sube el zoom a
   * `zoomMinimo` si estaba más lejos, sin alejarlo nunca (spec tenant/023 v1.1, RN-1.1-3 y 4). El
   * centro se corre con la proyección en vez de un `panBy` tras el `panTo`: encadenados, el segundo
   * interrumpe la animación del primero.
   */
  enfocar(
    containerId: string,
    position: LatLngLike,
    opciones: { zoomMinimo: number; relleno: RellenoHorizontal },
  ): void {
    const instance = this.instances.get(containerId)
    if (!instance) return

    const { map } = instance
    const zoom = zoomDeEnfoque(map.getZoom(), opciones.zoomMinimo)
    if (zoom !== map.getZoom()) map.setZoom(zoom)

    const proyeccion = map.getProjection()
    const punto = proyeccion?.fromLatLngToPoint(position)
    if (!proyeccion || !punto) {
      map.panTo(position)
      return
    }

    const escala = 2 ** zoom
    const centro = proyeccion.fromPointToLatLng(
      new google.maps.Point(punto.x + desplazamientoX(opciones.relleno) / escala, punto.y),
    )
    map.panTo(centro ?? position)
  }

  /**
   * Salto temporal del marcador (RN-1.1-6). Un segundo clic antes de que termine reinicia el plazo.
   * Con movimiento reducido no salta (RN-1.1-11): basta el resaltado de la fila.
   */
  destacarMarcador(containerId: string, markerId: string, ms: number): void {
    const marker = this.instances.get(containerId)?.markers.get(markerId)
    if (!marker || !this.puedeAnimar()) return

    const pendiente = this.saltos.get(marker)
    if (pendiente !== undefined) clearTimeout(pendiente)

    marker.setAnimation(google.maps.Animation.BOUNCE)
    this.saltos.set(
      marker,
      window.setTimeout(() => {
        marker.setAnimation(null)
        this.saltos.delete(marker)
      }, ms),
    )
  }

  /**
   * Google calcula el viewport una sola vez, al montar el mapa: si el contenedor cambia de tamaño
   * después (spec tenant/023: el panel de flotilla se colapsa y el mapa gana un 20% de ancho), la
   * superficie nueva queda en gris hasta que el usuario arrastra. `resize` la fuerza a remedirse
   * conservando el centro, que `fitBounds` no garantiza.
   */
  resize(containerId: string): void {
    const instance = this.instances.get(containerId)
    if (!instance) return

    const centro = instance.map.getCenter()
    google.maps.event.trigger(instance.map, 'resize')
    if (centro) {
      instance.map.setCenter(centro)
    }
  }

  /**
   * Token de sesión de Places (spec tenant/035, RN-48): las teclas de una búsqueda y la dirección
   * elegida se cobran como una sola sesión. Se crea en la primera búsqueda y se suelta al elegir.
   * *(Versión 1.8 de la 035; spec 006, NE-12)* Si pasan 3 minutos sin buscar, caduca y la siguiente
   * búsqueda abre otra. La usan la app de clientes y el Panel.
   */
  private sesionBusqueda: google.maps.places.AutocompleteSessionToken | null = null
  /** Cuándo se usó la sesión por última vez (ms). */
  private sesionUltimoUso: number | null = null

  async searchAddress(
    query: string,
    bounds?: LatLngBoundsLike | null,
    opciones: { sesion?: boolean } = {},
  ): Promise<AddressSuggestion[]> {
    if (!this.apiKey || !query.trim()) return []

    await loadSdk(this.apiKey)

    if (opciones.sesion) {
      const ahora = Date.now()
      if (!this.sesionBusqueda || sesionPlacesVencida(this.sesionUltimoUso, ahora)) {
        this.sesionBusqueda = new google.maps.places.AutocompleteSessionToken()
      }
      this.sesionUltimoUso = ahora
    }

    // Con `origin`, Google devuelve la distancia de cada sugerencia sin costo extra. Sirve de segundo
    // filtro: `locationRestriction` a veces deja pasar calles de otro estado con el mismo nombre
    // (pasó con "López Mateos" en Celaya, que sugería Tecomán, Colima).
    const origen = bounds
      ? { lat: (bounds.north + bounds.south) / 2, lng: (bounds.east + bounds.west) / 2 }
      : null
    const radioMaximo = bounds && origen ? radioDelRectangulo(bounds, origen) : null

    const { suggestions } =
      await google.maps.places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
        input: query,
        ...(opciones.sesion && this.sesionBusqueda
          ? { sessionToken: this.sesionBusqueda, includedRegionCodes: ['mx'] }
          : {}),
        ...(bounds && origen
          ? {
              origin: origen,
              locationRestriction: {
                north: bounds.north,
                south: bounds.south,
                east: bounds.east,
                west: bounds.west,
              },
            }
          : {}),
      })

    const clave = bounds ? `${bounds.north},${bounds.south},${bounds.east},${bounds.west}` : ''
    if (clave !== this.estadosDeZona.clave) {
      this.estadosDeZona = { clave, estados: new Set() }
    }

    // Primero las que traen distancia: se quedan si caen en la zona, y de ellas se aprende en qué
    // estado está la zona ("Gto."). Google no manda la distancia de algunas calles; esas solo pasan
    // si son del mismo estado (así se colaba "México 45, Saláices, Chih." en Celaya).
    // `placePrediction` se lee una sola vez por sugerencia: el SDK no garantiza devolver el mismo
    // objeto en cada lectura, así que nada aquí depende de comparar objetos.
    const predicciones = suggestions
      .map((suggestion) => suggestion.placePrediction)
      .filter((prediction): prediction is google.maps.places.PlacePrediction => !!prediction)
      .map((prediction) => ({
        prediction,
        texto: prediction.text.text,
        distancia: typeof prediction.distanceMeters === 'number' ? prediction.distanceMeters : null,
      }))

    if (radioMaximo !== null) {
      for (const { texto, distancia } of predicciones) {
        if (distancia === null || distancia > radioMaximo) continue
        const estado = estadoDeSugerencia(texto)
        if (estado) this.estadosDeZona.estados.add(estado)
      }
    }

    const estados = this.estadosDeZona.estados
    const aceptada = ({ texto, distancia }: { texto: string; distancia: number | null }) => {
      if (radioMaximo === null) return true
      if (distancia !== null) return distancia <= radioMaximo
      const estado = estadoDeSugerencia(texto)
      return estados.size === 0 || estado === null || estados.has(estado)
    }

    this.suggestionCache.clear()
    const results: AddressSuggestion[] = []
    // En el orden en que Google las mandó.
    for (const item of predicciones) {
      if (!aceptada(item)) continue
      this.suggestionCache.set(item.prediction.placeId, item.prediction)
      results.push({ id: item.prediction.placeId, label: item.texto })
    }
    return results
  }

  /** Estados en los que cae la zona de búsqueda actual, aprendidos de las sugerencias con distancia. */
  private estadosDeZona: { clave: string; estados: Set<string> } = { clave: '', estados: new Set() }

  async resolveAddress(suggestionId: string): Promise<ResolvedAddress | null> {
    const prediction = this.suggestionCache.get(suggestionId)
    if (!prediction) return null

    const place = prediction.toPlace()
    await place.fetchFields({ fields: ['formattedAddress', 'location'] })
    // La sesión termina al elegir: la siguiente búsqueda abre otra (RN-48).
    this.sesionBusqueda = null
    this.sesionUltimoUso = null
    if (!place.location) return null

    return {
      address: place.formattedAddress ?? '',
      lat: place.location.lat(),
      lng: place.location.lng(),
    }
  }

  /**
   * La dirección legible de un punto del mapa (spec tenant/006, versión 2026-12-17, NE-07): al soltar
   * un marcador de la ventana "Nuevo envío", su campo muestra la calle del punto nuevo. `null` si
   * Google no devuelve nada. La librería `geocoding` se carga aquí, solo cuando se usa.
   */
  async reverseGeocode(position: LatLngLike): Promise<string | null> {
    if (!this.apiKey) return null

    await loadSdk(this.apiKey)

    try {
      const { Geocoder } = (await importLibrary('geocoding')) as google.maps.GeocodingLibrary
      const { results } = await new Geocoder().geocode({ location: position })
      return results[0]?.formatted_address ?? null
    } catch {
      return null
    }
  }

  async searchCity(query: string): Promise<AddressSuggestion[]> {
    if (!this.apiKey || !query.trim()) return []

    await loadSdk(this.apiKey)

    const { suggestions } =
      await google.maps.places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
        input: query,
        includedPrimaryTypes: ['locality'],
      })

    this.suggestionCache.clear()
    const results: AddressSuggestion[] = []
    for (const suggestion of suggestions) {
      const prediction = suggestion.placePrediction
      if (!prediction) continue
      this.suggestionCache.set(prediction.placeId, prediction)
      results.push({ id: prediction.placeId, label: prediction.text.text })
    }
    return results
  }

  async resolveCity(suggestionId: string): Promise<ResolvedCity | null> {
    const prediction = this.suggestionCache.get(suggestionId)
    if (!prediction) return null

    const place = prediction.toPlace()
    await place.fetchFields({ fields: ['displayName', 'location', 'viewport'] })
    if (!place.location) return null

    const viewport = place.viewport

    return {
      nombre: place.displayName ?? prediction.text.text,
      lat: place.location.lat(),
      lng: place.location.lng(),
      bounds: viewport
        ? {
            north: viewport.getNorthEast().lat(),
            east: viewport.getNorthEast().lng(),
            south: viewport.getSouthWest().lat(),
            west: viewport.getSouthWest().lng(),
          }
        : null,
    }
  }

  fitToPositions(containerId: string, targets: FitTarget[]): void {
    const instance = this.instances.get(containerId)
    if (!instance || targets.length === 0) return

    const bounds = new google.maps.LatLngBounds()
    for (const target of targets) {
      if (target.bounds) {
        bounds.extend({ lat: target.bounds.north, lng: target.bounds.east })
        bounds.extend({ lat: target.bounds.south, lng: target.bounds.west })
      } else {
        bounds.extend({ lat: target.lat, lng: target.lng })
      }
    }
    instance.map.fitBounds(bounds)
  }

  /**
   * `google.maps.drawing.DrawingManager` está deprecado desde la versión 3.65 de la Maps
   * JavaScript API (ya no crea overlays), así que el polígono se arma a mano: un
   * `google.maps.Polygon` editable vacío, y cada clic sobre el mapa le agrega un vértice a su
   * `path` mientras no vengan `initialPoints` (editar una geocerca ya dibujada solo la carga
   * editable, sin escuchar más clics).
   */
  enablePolygonDrawing(containerId: string, options: PolygonDrawOptions): void {
    const instance = this.instances.get(containerId)
    if (!instance) return

    this.disablePolygonDrawing(containerId)

    // `paths: []` (arreglo vacío) deja `polygon.getPath()` en `undefined` de forma permanente en
    // esta versión de la API — hay que omitir la propiedad para dibujar desde cero (sin vértices).
    const polygon = new google.maps.Polygon({
      map: instance.map,
      ...(options.initialPoints ? { paths: options.initialPoints } : {}),
      editable: true,
    })
    instance.polygon = polygon

    const emitChange = () => {
      const points: LatLngLike[] = []
      polygon.getPath().forEach((latLng) => points.push({ lat: latLng.lat(), lng: latLng.lng() }))
      options.onChange(points)
    }

    const path = polygon.getPath()
    instance.polygonListeners.push(
      path.addListener('insert_at', emitChange),
      path.addListener('remove_at', emitChange),
      path.addListener('set_at', emitChange),
    )

    if (!options.initialPoints || options.initialPoints.length === 0) {
      instance.polygonListeners.push(
        instance.map.addListener('click', (event: google.maps.MapMouseEvent) => {
          if (event.latLng) polygon.getPath().push(event.latLng)
        }),
      )
    } else {
      emitChange()
    }
  }

  disablePolygonDrawing(containerId: string): void {
    const instance = this.instances.get(containerId)
    if (!instance) return

    instance.polygonListeners.forEach((listener) => listener.remove())
    instance.polygonListeners = []

    instance.polygon?.setMap(null)
    instance.polygon = undefined
  }

  /**
   * Un menú pequeño anclado al marcador (spec tenant/046, §12). El contenido se arma con nodos y no
   * con HTML en texto, para que el nombre de un conductor nunca se interprete como marcado.
   */
  mostrarMenu(
    containerId: string,
    markerId: string,
    titulo: string,
    acciones: AccionMenuMarcador[],
  ): void {
    const instance = this.instances.get(containerId)
    const marker = instance?.markers.get(markerId)
    if (!instance || !marker) return

    const contenido = document.createElement('div')
    contenido.style.cssText = 'display:flex;flex-direction:column;gap:6px;min-width:170px;'

    const encabezado = document.createElement('p')
    encabezado.textContent = titulo
    encabezado.style.cssText = 'margin:0;font-weight:600;font-size:13px;color:#111827;'
    contenido.appendChild(encabezado)

    for (const accion of acciones) {
      const boton = document.createElement('button')
      boton.type = 'button'
      boton.textContent = accion.texto
      boton.style.cssText =
        'text-align:left;padding:6px 8px;border-radius:8px;border:1px solid #e5e7eb;background:#f8fafc;font-size:13px;cursor:pointer;color:#111827;'
      boton.addEventListener('click', () => {
        instance.menu?.close()
        accion.alElegir()
      })
      contenido.appendChild(boton)
    }

    this.cerrarMenu(containerId)
    instance.menu = new google.maps.InfoWindow({ content: contenido })
    instance.menu.open({ map: instance.map, anchor: marker })
  }

  actualizarIcono(containerId: string, markerId: string, options: MarkerOptions): void {
    const marker = this.instances.get(containerId)?.markers.get(markerId)
    marker?.setIcon(this.iconoDeMarcador(options) ?? null)
  }

  /**
   * spec tenant/047 v1.10, RN-MD-21: la tarjeta del repartidor. Usa el mismo lugar que el menú, así
   * que abrir una cierra la otra. Se cierra con su ✕ o con un clic en el mapa.
   */
  mostrarTarjeta(
    containerId: string,
    markerId: string,
    elemento: HTMLElement,
    alCerrar: () => void,
  ): void {
    const instance = this.instances.get(containerId)
    const marker = instance?.markers.get(markerId)
    if (!instance || !marker) return

    this.cerrarMenu(containerId)
    const tarjeta = new google.maps.InfoWindow({ content: elemento, maxWidth: 320 })
    instance.menu = tarjeta
    instance.alCerrarTarjeta = alCerrar
    tarjeta.addListener('closeclick', () => this.cerrarMenu(containerId))
    instance.clicEnMapa = instance.map.addListener('click', () => this.cerrarMenu(containerId))
    tarjeta.open({ map: instance.map, anchor: marker, shouldFocus: false })
  }

  cerrarMenu(containerId: string): void {
    const instance = this.instances.get(containerId)
    if (!instance) return
    instance.menu?.close()
    instance.menu = undefined
    instance.clicEnMapa?.remove()
    instance.clicEnMapa = undefined
    const alCerrar = instance.alCerrarTarjeta
    instance.alCerrarTarjeta = undefined
    alCerrar?.()
  }

  destroy(containerId: string): void {
    this.cerrarMenu(containerId)
    this.clearMarkers(containerId)
    this.clearRoutes(containerId)
    this.disablePolygonDrawing(containerId)
    this.instances.delete(containerId)
  }
}

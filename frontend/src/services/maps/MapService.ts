import GoogleProvider from './GoogleProvider'
import type {
  AccionMenuMarcador,
  AddressSuggestion,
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
import type { RellenoHorizontal } from './enfoqueConPaneles'

/**
 * Único punto de acceso a Google Maps para toda la app (patrón Facade + Singleton). Ningún
 * componente Vue debe importar `GoogleProvider` directamente — todos pasan por aquí, para que
 * cambiar de proveedor de mapas en el futuro no requiera tocar los componentes.
 */
class MapService {
  private provider = new GoogleProvider()

  hasApiKey(): boolean {
    return Boolean(import.meta.env.VITE_GOOGLE_MAPS_API_KEY)
  }

  initialize(containerId: string, options: MapInitOptions = {}): Promise<void> {
    return this.provider.initialize(containerId, options)
  }

  addMarker(
    containerId: string,
    markerId: string,
    position: LatLngLike,
    options: MarkerOptions = {},
  ): void {
    this.provider.addMarker(containerId, markerId, position, options)
  }

  updateMarker(containerId: string, markerId: string, position: LatLngLike): void {
    this.provider.updateMarker(containerId, markerId, position)
  }

  clearMarkers(containerId: string): void {
    this.provider.clearMarkers(containerId)
  }

  drawRoute(
    containerId: string,
    routeId: string,
    points: LatLngLike[],
    options: RouteOptions = {},
  ): Promise<RouteResult | null> {
    return this.provider.drawRoute(containerId, routeId, points, options)
  }

  /**
   * Dibuja una ruta que ya viene calculada, sin consultar Directions (spec tenant/043, RN-12: la pide
   * el servidor una vez y la comparten todos los que abren el enlace). Con dos puntos es una recta.
   */
  drawPath(
    containerId: string,
    routeId: string,
    path: LatLngLike[],
    options: RouteOptions = {},
  ): void {
    this.provider.drawPath(containerId, routeId, path, options)
  }

  /** Acorta la línea hasta donde va el conductor, sin consultar Directions (spec tenant/026, RN-23). */
  trimRoute(containerId: string, routeId: string, position: LatLngLike): ResultadoRecorte {
    return this.provider.trimRoute(containerId, routeId, position)
  }

  /** Trazo completo de la línea que se ve, sin recortar, o `null` si no hay ninguna pintada. */
  getRoutePath(containerId: string, routeId: string): LatLngLike[] | null {
    return this.provider.getRoutePath(containerId, routeId)
  }

  /** Borra la línea de un solo conductor sin tocar las de los demás (spec tenant/026, RN-21). */
  clearRoute(containerId: string, routeId: string): void {
    this.provider.clearRoute(containerId, routeId)
  }

  clearRoutes(containerId: string): void {
    this.provider.clearRoutes(containerId)
  }

  getCenter(containerId: string): LatLngLike | null {
    return this.provider.getCenter(containerId)
  }

  centerOn(containerId: string, position: LatLngLike, zoom?: number): void {
    this.provider.centerOn(containerId, position, zoom)
  }

  resize(containerId: string): void {
    this.provider.resize(containerId)
  }

  enfocar(
    containerId: string,
    position: LatLngLike,
    opciones: { zoomMinimo: number; relleno: RellenoHorizontal },
  ): void {
    this.provider.enfocar(containerId, position, opciones)
  }

  destacarMarcador(containerId: string, markerId: string, ms: number): void {
    this.provider.destacarMarcador(containerId, markerId, ms)
  }

  /** `sesion: true` agrupa la búsqueda en una sesión de Places (app de clientes, spec 035 RN-48). */
  searchAddress(
    query: string,
    bounds?: LatLngBoundsLike | null,
    opciones: { sesion?: boolean } = {},
  ): Promise<AddressSuggestion[]> {
    return this.provider.searchAddress(query, bounds, opciones)
  }

  resolveAddress(suggestionId: string): Promise<ResolvedAddress | null> {
    return this.provider.resolveAddress(suggestionId)
  }

  /** Dirección legible de un punto del mapa, o `null` (spec tenant/006, NE-07). */
  reverseGeocode(position: LatLngLike): Promise<string | null> {
    return this.provider.reverseGeocode(position)
  }

  searchCity(query: string): Promise<AddressSuggestion[]> {
    return this.provider.searchCity(query)
  }

  resolveCity(suggestionId: string): Promise<ResolvedCity | null> {
    return this.provider.resolveCity(suggestionId)
  }

  fitToPositions(containerId: string, targets: FitTarget[]): void {
    this.provider.fitToPositions(containerId, targets)
  }

  enablePolygonDrawing(containerId: string, options: PolygonDrawOptions): void {
    this.provider.enablePolygonDrawing(containerId, options)
  }

  disablePolygonDrawing(containerId: string): void {
    this.provider.disablePolygonDrawing(containerId)
  }

  /** Menú pequeño sobre un marcador, p. ej. "Modificar ruta" en la gotita (spec tenant/046, §12). */
  mostrarMenu(
    containerId: string,
    markerId: string,
    titulo: string,
    acciones: AccionMenuMarcador[],
  ): void {
    this.provider.mostrarMenu(containerId, markerId, titulo, acciones)
  }

  cerrarMenu(containerId: string): void {
    this.provider.cerrarMenu(containerId)
  }

  /** spec tenant/033 v1.1, D-21: cambia el dibujo de un marcador (la marca 📝) sin rehacerlo. */
  actualizarIcono(containerId: string, markerId: string, options: MarkerOptions): void {
    this.provider.actualizarIcono(containerId, markerId, options)
  }

  /**
   * spec tenant/047 v1.10, RN-MD-21: la tarjeta del repartidor, colgada de su globo. `elemento` lo
   * llena Vue; `alCerrar` corre cuando Google la cierra (su ✕ o un clic en el mapa).
   */
  mostrarTarjeta(
    containerId: string,
    markerId: string,
    elemento: HTMLElement,
    alCerrar: () => void,
  ): void {
    this.provider.mostrarTarjeta(containerId, markerId, elemento, alCerrar)
  }

  cerrarTarjeta(containerId: string): void {
    this.provider.cerrarMenu(containerId)
  }

  destroy(containerId: string): void {
    this.provider.destroy(containerId)
  }
}

export default new MapService()

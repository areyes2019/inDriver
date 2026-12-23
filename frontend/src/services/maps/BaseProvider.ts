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
 * Contrato que todo proveedor de mapas debe cumplir (patrón Strategy). Cada mapa se identifica
 * por el `containerId` de su `<div>`, para poder tener varios mapas activos a la vez (ej. el mapa
 * de conductores y una vista previa de ruta dentro de un formulario, al mismo tiempo).
 *
 * Como JavaScript no tiene interfaces nativas, cada método lanza un error si un proveedor no lo
 * sobrescribe (fail-fast).
 */
export default class BaseProvider {
  async initialize(_containerId: string, _options: MapInitOptions = {}): Promise<void> {
    throw new Error('Method "initialize" must be implemented')
  }

  addMarker(
    _containerId: string,
    _markerId: string,
    _position: LatLngLike,
    _options: MarkerOptions = {},
  ): void {
    throw new Error('Method "addMarker" must be implemented')
  }

  updateMarker(_containerId: string, _markerId: string, _position: LatLngLike): void {
    throw new Error('Method "updateMarker" must be implemented')
  }

  clearMarkers(_containerId: string): void {
    throw new Error('Method "clearMarkers" must be implemented')
  }

  async drawRoute(
    _containerId: string,
    _routeId: string,
    _points: LatLngLike[],
    _options: RouteOptions = {},
  ): Promise<RouteResult | null> {
    throw new Error('Method "drawRoute" must be implemented')
  }

  drawPath(
    _containerId: string,
    _routeId: string,
    _path: LatLngLike[],
    _options: RouteOptions = {},
  ): void {
    throw new Error('Method "drawPath" must be implemented')
  }

  trimRoute(_containerId: string, _routeId: string, _position: LatLngLike): ResultadoRecorte {
    throw new Error('Method "trimRoute" must be implemented')
  }

  getRoutePath(_containerId: string, _routeId: string): LatLngLike[] | null {
    throw new Error('Method "getRoutePath" must be implemented')
  }

  clearRoutes(_containerId: string): void {
    throw new Error('Method "clearRoutes" must be implemented')
  }

  centerOn(_containerId: string, _position: LatLngLike, _zoom = 13): void {
    throw new Error('Method "centerOn" must be implemented')
  }

  resize(_containerId: string): void {
    throw new Error('Method "resize" must be implemented')
  }

  /** Centra en el hueco que dejan los paneles, sin alejar el zoom (spec tenant/023 v1.1). */
  enfocar(
    _containerId: string,
    _position: LatLngLike,
    _opciones: { zoomMinimo: number; relleno: RellenoHorizontal },
  ): void {
    throw new Error('Method "enfocar" must be implemented')
  }

  /** Hace saltar un marcador durante `ms` milisegundos (spec tenant/023 v1.1, RN-1.1-6). */
  destacarMarcador(_containerId: string, _markerId: string, _ms: number): void {
    throw new Error('Method "destacarMarcador" must be implemented')
  }

  async searchAddress(
    _query: string,
    _bounds?: LatLngBoundsLike | null,
  ): Promise<AddressSuggestion[]> {
    throw new Error('Method "searchAddress" must be implemented')
  }

  async resolveAddress(_suggestionId: string): Promise<ResolvedAddress | null> {
    throw new Error('Method "resolveAddress" must be implemented')
  }

  async reverseGeocode(_position: LatLngLike): Promise<string | null> {
    throw new Error('Method "reverseGeocode" must be implemented')
  }

  async searchCity(_query: string): Promise<AddressSuggestion[]> {
    throw new Error('Method "searchCity" must be implemented')
  }

  async resolveCity(_suggestionId: string): Promise<ResolvedCity | null> {
    throw new Error('Method "resolveCity" must be implemented')
  }

  fitToPositions(_containerId: string, _targets: FitTarget[]): void {
    throw new Error('Method "fitToPositions" must be implemented')
  }

  enablePolygonDrawing(_containerId: string, _options: PolygonDrawOptions): void {
    throw new Error('Method "enablePolygonDrawing" must be implemented')
  }

  disablePolygonDrawing(_containerId: string): void {
    throw new Error('Method "disablePolygonDrawing" must be implemented')
  }

  destroy(_containerId: string): void {
    throw new Error('Method "destroy" must be implemented')
  }

  mostrarMenu(
    _containerId: string,
    _markerId: string,
    _titulo: string,
    _acciones: AccionMenuMarcador[],
  ): void {
    throw new Error('Method "mostrarMenu" must be implemented')
  }

  actualizarIcono(_containerId: string, _markerId: string, _options: MarkerOptions): void {
    throw new Error('Method "actualizarIcono" must be implemented')
  }

  mostrarTarjeta(
    _containerId: string,
    _markerId: string,
    _elemento: HTMLElement,
    _alCerrar: () => void,
  ): void {
    throw new Error('Method "mostrarTarjeta" must be implemented')
  }

  cerrarMenu(_containerId: string): void {
    throw new Error('Method "cerrarMenu" must be implemented')
  }
}

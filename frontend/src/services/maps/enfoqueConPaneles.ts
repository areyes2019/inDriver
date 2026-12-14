/**
 * Centrar una moto en la parte del mapa que se ve (spec tenant/023 v1.1, D-55). Sin dependencias de
 * Google ni del DOM: recibe rectángulos ya medidos para poder probarse aparte.
 *
 * El mapa del Panel cubre toda la ventana y los paneles flotan encima (spec tenant/023, RN-2): a la
 * izquierda "Viajes en turno" (junto al menú lateral), a la derecha la Flotilla o el chat. Un panel
 * colapsado sale de la ventana con `transform`, así que su rectángulo ya no se cruza con el mapa y
 * tapa 0.
 */

export interface Rectangulo {
  left: number
  right: number
}

export interface RellenoHorizontal {
  izquierda: number
  derecha: number
}

/** Zoom de "nivel de calle" (RN-1.1-3): si el mapa ya está más cerca, no se aleja. */
export const ZOOM_ENFOQUE = 16

/** Cuánto dura el salto del marcador (RN-1.1-6). */
export const SALTO_MS = 2000

/** Cuántos píxeles tapan los paneles por cada lado del mapa. */
export function rellenoPorPaneles(
  mapa: Rectangulo,
  izquierdos: Rectangulo[],
  derechos: Rectangulo[],
): RellenoHorizontal {
  const ancho = mapa.right - mapa.left
  const recortar = (valor: number) => Math.min(Math.max(valor, 0), ancho)

  const izquierda = Math.max(0, ...izquierdos.map((panel) => recortar(panel.right - mapa.left)))
  const derecha = Math.max(0, ...derechos.map((panel) => recortar(mapa.right - panel.left)))

  // Si entre los dos taparan todo, no hay hueco que centrar: se usa el centro real.
  if (izquierda + derecha >= ancho) return { izquierda: 0, derecha: 0 }

  return { izquierda, derecha }
}

/**
 * Píxeles que hay que mover el mapa (para `panBy`) después de centrar el punto, para que quede en
 * medio del hueco visible. Positivo mueve la vista a la derecha, es decir, el punto a la izquierda.
 */
export function desplazamientoX(relleno: RellenoHorizontal): number {
  return (relleno.derecha - relleno.izquierda) / 2
}

export function zoomDeEnfoque(zoomActual: number | undefined, zoomMinimo = ZOOM_ENFOQUE): number {
  return zoomActual !== undefined && zoomActual > zoomMinimo ? zoomActual : zoomMinimo
}

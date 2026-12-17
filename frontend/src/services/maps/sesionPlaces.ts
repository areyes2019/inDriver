/**
 * Cuánto dura sin uso una sesión de Places antes de cerrarse sola (spec tenant/035 v1.8, RN-48; spec
 * tenant/006, NE-12). Google recomienda no alargar las sesiones: una búsqueda abandonada no debe
 * dejar abierta la sesión para la siguiente, que puede llegar mucho después.
 */
export const MINUTOS_SESION_PLACES = 3

/** ¿La sesión, usada por última vez en `ultimoUso` (ms), ya caducó en `ahora` (ms)? */
export function sesionPlacesVencida(ultimoUso: number | null, ahora: number): boolean {
  return ultimoUso === null || ahora - ultimoUso >= MINUTOS_SESION_PLACES * 60_000
}

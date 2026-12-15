/**
 * Spec tenant/043, RN-13 (1.2, D-14): la página avisa al servidor que la moto cambió de camino solo
 * cuando dos posiciones seguidas quedan fuera de la ruta. Un salto del GPS no basta.
 */
export const POSICIONES_FUERA_PARA_AVISAR = 2

export interface ContadorDeDesvio {
  /** Anota una posición; devuelve `true` cuando hay que avisar. */
  registrar(fueraDeLaRuta: boolean): boolean
  /** Con una ruta nueva la cuenta empieza de cero. */
  reiniciar(): void
}

export function crearContadorDeDesvio(necesarias = POSICIONES_FUERA_PARA_AVISAR): ContadorDeDesvio {
  let seguidas = 0
  return {
    registrar(fuera) {
      seguidas = fuera ? seguidas + 1 : 0
      return seguidas >= necesarias
    },
    reiniciar() {
      seguidas = 0
    },
  }
}

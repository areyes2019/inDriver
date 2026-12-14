import assert from 'node:assert/strict'
import { test } from 'node:test'
import {
  ZOOM_ENFOQUE,
  desplazamientoX,
  rellenoPorPaneles,
  zoomDeEnfoque,
} from '../enfoqueConPaneles.ts'

const mapa = { left: 0, right: 1000 }

test('con los dos paneles abiertos, mide lo que tapa cada lado (spec tenant/023 v1.1)', () => {
  // Menú lateral de 64 px + "Viajes en turno" al 20 %, y la Flotilla al 20 % a la derecha.
  const relleno = rellenoPorPaneles(mapa, [{ left: 64, right: 264 }], [{ left: 800, right: 1000 }])
  assert.deepEqual(relleno, { izquierda: 264, derecha: 200 })
  // El hueco visible va de 264 a 800: su centro es 532, 32 px a la derecha del centro real.
  assert.equal(desplazamientoX(relleno), -32)
})

test('un panel colapsado fuera de la ventana no tapa nada', () => {
  const relleno = rellenoPorPaneles(
    mapa,
    [{ left: -264, right: -64 }],
    [{ left: 1000, right: 1200 }],
  )
  assert.deepEqual(relleno, { izquierda: 0, derecha: 0 })
  assert.equal(desplazamientoX(relleno), 0)
})

test('sin paneles el centro es el centro real', () => {
  assert.deepEqual(rellenoPorPaneles(mapa, [], []), { izquierda: 0, derecha: 0 })
})

test('se toma el más ancho de los paneles de un mismo lado', () => {
  const relleno = rellenoPorPaneles(
    mapa,
    [],
    [
      { left: 800, right: 1000 },
      { left: 1000, right: 1416 },
    ],
  )
  assert.deepEqual(relleno, { izquierda: 0, derecha: 200 })
})

test('si los paneles taparan todo el mapa, se centra en el centro real', () => {
  const relleno = rellenoPorPaneles(mapa, [{ left: 0, right: 600 }], [{ left: 400, right: 1000 }])
  assert.deepEqual(relleno, { izquierda: 0, derecha: 0 })
})

test('el zoom sube a nivel de calle pero nunca aleja (RN-1.1-3)', () => {
  assert.equal(zoomDeEnfoque(12), ZOOM_ENFOQUE)
  assert.equal(zoomDeEnfoque(undefined), ZOOM_ENFOQUE)
  assert.equal(zoomDeEnfoque(16), 16)
  assert.equal(zoomDeEnfoque(18), 18)
})

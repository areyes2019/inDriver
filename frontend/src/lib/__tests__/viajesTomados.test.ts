import assert from 'node:assert/strict'
import { test } from 'node:test'
import { destinoDelEta, lineaDeHitos, pasaFiltro } from '../viajesTomados.ts'

const vacios = {
  TOMADO: null,
  ARRIBADO: null,
  EN_CAMINO: null,
  ARRIBADO_A_ENTREGA: null,
  EN_REGRESO: null,
  ENTREGADO: null,
}

test('los filtros separan recogida, entrega y completados (spec tenant/047, D-32)', () => {
  assert.equal(pasaFiltro('ARRIBADO', 'recogida'), true)
  assert.equal(pasaFiltro('EN_REGRESO', 'entrega'), true)
  assert.equal(pasaFiltro('EN_CAMINO', 'recogida'), false)
  assert.equal(pasaFiltro('CANCELADO', 'completados'), false)
  assert.equal(pasaFiltro('CANCELADO', 'todos'), true)
})

test('en camino: lo anterior hecho, Recogido actual y lo que falta en gris (D-35)', () => {
  const { pasos, corte } = lineaDeHitos('EN_CAMINO', {
    ...vacios,
    TOMADO: '2026-12-18T10:00:00-06:00',
    ARRIBADO: '2026-12-18T10:08:00-06:00',
    EN_CAMINO: '2026-12-18T10:12:00-06:00',
  })

  assert.equal(corte, null)
  assert.deepEqual(
    pasos.map((paso) => [paso.etiqueta, paso.situacion]),
    [
      ['Tomado', 'hecho'],
      ['Arribado', 'hecho'],
      ['Recogido', 'actual'],
      ['Llegado', 'falta'],
      ['Completado', 'falta'],
    ],
  )
})

test('"En regreso" solo aparece si el viaje lo tuvo, y completado deja todo hecho', () => {
  const { pasos } = lineaDeHitos('ENTREGADO', {
    ...vacios,
    EN_REGRESO: '2026-12-18T10:30:00-06:00',
  })

  assert.deepEqual(
    pasos.map((paso) => paso.etiqueta),
    ['Tomado', 'Arribado', 'Recogido', 'Llegado', 'En regreso', 'Completado'],
  )
  assert.ok(pasos.every((paso) => paso.situacion === 'hecho'))
  assert.equal(lineaDeHitos('TOMADO', vacios).pasos.length, 5)
})

test('un viaje cancelado se corta después del último paso con hora', () => {
  const { pasos, corte } = lineaDeHitos('CANCELADO', {
    ...vacios,
    TOMADO: '2026-12-18T10:00:00-06:00',
    ARRIBADO: '2026-12-18T10:08:00-06:00',
  })

  assert.deepEqual(corte, { despuesDe: 1, motivo: 'Cancelado' })
  assert.deepEqual(
    pasos.map((paso) => paso.situacion),
    ['hecho', 'hecho', 'falta', 'falta', 'falta'],
  )
})

test('el ETA va a la recogida, a la entrega o al origen, y no hay ETA al terminar (RN-09)', () => {
  assert.equal(destinoDelEta('ARRIBADO'), 'recogida')
  assert.equal(destinoDelEta('ARRIBADO_A_ENTREGA'), 'entrega')
  assert.equal(destinoDelEta('EN_REGRESO'), 'origen')
  assert.equal(destinoDelEta('ENTREGADO'), null)
})

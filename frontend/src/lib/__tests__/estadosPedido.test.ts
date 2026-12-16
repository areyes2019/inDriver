import assert from 'node:assert/strict'
import { test } from 'node:test'
import {
  faseDe,
  sePuedeCambiarRecogida,
  sePuedeCancelar,
  sePuedeCerrarPorIncidencia,
  sePuedeModificarRuta,
} from '../estadosPedido.ts'

test('agrupa los estados internos en las fases de la spec tenant/006', () => {
  assert.equal(faseDe('PENDIENTE'), 'Pendiente')
  assert.equal(faseDe('PUBLICADO'), 'Publicado')
  assert.equal(faseDe('TOMADO'), 'En recogida')
  assert.equal(faseDe('ARRIBADO'), 'En recogida')
  assert.equal(faseDe('EN_CAMINO'), 'En entrega')
  assert.equal(faseDe('ARRIBADO_A_ENTREGA'), 'En entrega')
  assert.equal(faseDe('EN_REGRESO'), 'En regreso')
  assert.equal(faseDe('ENTREGADO'), 'Completado')
  assert.equal(faseDe('DEVUELTO'), 'Devuelto')
})

test('solo se cancela en Pendiente, Publicado y En recogida', () => {
  for (const estado of ['PENDIENTE', 'PUBLICADO', 'TOMADO', 'ARRIBADO']) {
    assert.equal(sePuedeCancelar(estado), true, estado)
    assert.equal(sePuedeCerrarPorIncidencia(estado), false, estado)
  }
})

test('En entrega no se cancela: se cierra por incidencia', () => {
  for (const estado of ['EN_CAMINO', 'ARRIBADO_A_ENTREGA', 'EN_REGRESO']) {
    assert.equal(sePuedeCancelar(estado), false, estado)
    assert.equal(sePuedeCerrarPorIncidencia(estado), true, estado)
  }
})

test('un estado final no admite ninguna de las dos', () => {
  for (const estado of ['ENTREGADO', 'CANCELADO', 'INCIDENCIA', 'DEVUELTO']) {
    assert.equal(sePuedeCancelar(estado), false, estado)
    assert.equal(sePuedeCerrarPorIncidencia(estado), false, estado)
  }
})

test('la ruta se modifica hasta antes de entregar; la recogida, solo antes de recoger (spec 046, §5)', () => {
  for (const estado of ['PENDIENTE', 'PUBLICADO', 'TOMADO', 'ARRIBADO']) {
    assert.equal(sePuedeModificarRuta(estado), true, estado)
    assert.equal(sePuedeCambiarRecogida(estado), true, estado)
  }
  for (const estado of ['EN_CAMINO', 'ARRIBADO_A_ENTREGA']) {
    assert.equal(sePuedeModificarRuta(estado), true, estado)
    assert.equal(sePuedeCambiarRecogida(estado), false, estado)
  }
  for (const estado of ['EN_REGRESO', 'ENTREGADO', 'DEVUELTO', 'CANCELADO', 'INCIDENCIA']) {
    assert.equal(sePuedeModificarRuta(estado), false, estado)
  }
})

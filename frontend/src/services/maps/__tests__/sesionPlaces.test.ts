import assert from 'node:assert/strict'
import { test } from 'node:test'
import { sesionPlacesVencida } from '../sesionPlaces.ts'

const ahora = Date.UTC(2026, 11, 17, 12, 0, 0)

test('sin uso previo no hay sesión que reutilizar', () => {
  assert.equal(sesionPlacesVencida(null, ahora), true)
})

test('una sesión usada hace menos de 3 minutos sigue abierta', () => {
  assert.equal(sesionPlacesVencida(ahora - 2 * 60_000, ahora), false)
  assert.equal(sesionPlacesVencida(ahora - (3 * 60_000 - 1), ahora), false)
})

test('a los 3 minutos sin teclear la sesión caduca', () => {
  assert.equal(sesionPlacesVencida(ahora - 3 * 60_000, ahora), true)
  assert.equal(sesionPlacesVencida(ahora - 10 * 60_000, ahora), true)
})

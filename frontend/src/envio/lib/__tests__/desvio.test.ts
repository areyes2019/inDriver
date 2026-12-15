import { test } from 'node:test'
import assert from 'node:assert/strict'
import { crearContadorDeDesvio } from '../desvio.ts'

test('una sola posición fuera de la ruta no avisa', () => {
  const c = crearContadorDeDesvio()
  assert.equal(c.registrar(true), false)
})

test('dos posiciones seguidas fuera sí avisan, y las siguientes también', () => {
  const c = crearContadorDeDesvio()
  c.registrar(true)
  assert.equal(c.registrar(true), true)
  assert.equal(c.registrar(true), true)
})

test('volver a la ruta reinicia la cuenta', () => {
  const c = crearContadorDeDesvio()
  c.registrar(true)
  assert.equal(c.registrar(false), false)
  assert.equal(c.registrar(true), false)
})

test('una ruta nueva reinicia la cuenta', () => {
  const c = crearContadorDeDesvio()
  c.registrar(true)
  c.reiniciar()
  assert.equal(c.registrar(true), false)
})

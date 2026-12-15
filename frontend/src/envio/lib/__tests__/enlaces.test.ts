import { test } from 'node:test'
import assert from 'node:assert/strict'
import { enlaceWhatsapp, leerDireccion } from '../enlaces.ts'

const CLAVE = 'k7Qm2xPa9Lr4k7Qm2xPa9Lr4'

test('lee la flotilla y la clave de la dirección', () => {
  assert.deepEqual(leerDireccion(`/envio/moto-panda/${CLAVE}`), {
    slug: 'moto-panda',
    clave: CLAVE,
    avisar: false,
  })
})

test('reconoce "Avísale a quien recibe"', () => {
  assert.equal(leerDireccion(`/envio/moto-panda/${CLAVE}/avisar`)?.avisar, true)
})

test('una clave corta o con símbolos no es una dirección válida', () => {
  assert.equal(leerDireccion('/envio/moto-panda/1520'), null)
  assert.equal(leerDireccion(`/envio/moto-panda/${CLAVE.slice(0, 23)}!`), null)
})

test('el chat del repartidor lleva la lada 52 y el folio', () => {
  assert.equal(
    enlaceWhatsapp('461 700 1122', 'PED-000012'),
    'https://wa.me/524617001122?text=Hola%2C%20soy%20el%20cliente%20del%20env%C3%ADo%20%23PED-000012',
  )
  assert.equal(enlaceWhatsapp('524617001122', 'X')?.startsWith('https://wa.me/524617001122?'), true)
  assert.equal(enlaceWhatsapp('', 'X'), null)
})

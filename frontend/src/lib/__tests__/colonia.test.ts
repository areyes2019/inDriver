import assert from 'node:assert/strict'
import { test } from 'node:test'
import { coloniaDe, coloniaOTramo } from '../colonia.ts'

test('toma el segundo tramo de una dirección de Google (spec tenant/047, D-26)', () => {
  assert.equal(
    coloniaDe('Real del Seminario 122, Valle del Real, 38024 Celaya, Gto., México'),
    'Valle del Real',
  )
})

test('prefiere el tramo que dice "Col." o "Colonia", sin el prefijo', () => {
  assert.equal(coloniaDe('Av. Juárez 10, Col. Las Insurgentes, Celaya'), 'Las Insurgentes')
  assert.equal(coloniaDe('Hidalgo 5, Zona Centro, Colonia Alameda, 38000 Celaya'), 'Alameda')
})

test('no confunde el código postal ni un número con la colonia', () => {
  assert.equal(coloniaDe('Hidalgo 5, 38000 Celaya, Gto.'), null)
  assert.equal(coloniaDe('Hidalgo 5, 120, Celaya'), null)
})

test('con menos de tres tramos o sin dirección no hay colonia', () => {
  assert.equal(coloniaDe('Plaza principal, Celaya'), null)
  assert.equal(coloniaDe(''), null)
  assert.equal(coloniaDe(null), null)
})

test('sin colonia, se muestra el primer tramo de la dirección', () => {
  assert.equal(coloniaOTramo('Plaza principal, Celaya'), 'Plaza principal')
  assert.equal(coloniaOTramo('Hidalgo 5, Col. Centro, Celaya'), 'Centro')
  assert.equal(coloniaOTramo(null), '')
})

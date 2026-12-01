import assert from 'node:assert/strict'
import { test } from 'node:test'
import { normalizarNumeroTutorial, TUTORIALES, urlReproductor } from '../../data/tutoriales.ts'
import { redireccionValida } from '../redireccionLogin.ts'

test('el catálogo tiene los 10 tutoriales en orden (spec tenant/038, RN-01)', () => {
  assert.deepEqual(
    TUTORIALES.map((t) => t.numero),
    ['01', '02', '03', '04', '05', '06', '07', '08', '09', '10'],
  )
})

test('el número de la dirección se normaliza (RN-02, RN-03)', () => {
  const casos: Array<[unknown, string | null]> = [
    ['04', '04'],
    ['4', '04'],
    ['10', '10'],
    ['99', null],
    ['00', null],
    ['abc', null],
    ['4.0', null],
    ['', null],
    [undefined, null],
    [['04'], null],
  ]
  for (const [valor, esperado] of casos) {
    assert.equal(normalizarNumeroTutorial(valor), esperado, String(valor))
  }
})

test('todos los reproductores usan youtube-nocookie (RN-05)', () => {
  for (const t of TUTORIALES) {
    assert.ok(urlReproductor(t).startsWith('https://www.youtube-nocookie.com/embed/'))
  }
})

test('el regreso después del login solo acepta rutas de la misma flotilla (RN-06)', () => {
  const casos: Array<[unknown, string | null]> = [
    ['/demo/panel/tutoriales/07', '/demo/panel/tutoriales/07'],
    ['/demo/panel/conductores?x=1', '/demo/panel/conductores?x=1'],
    ['/otra/panel', null],
    ['/demo', null],
    ['/demostracion/panel', null],
    ['//sitio.com/demo/', null],
    ['https://sitio.com/demo/', null],
    ['/demo/\\sitio.com', null],
    [undefined, null],
    [['/demo/panel'], null],
  ]
  for (const [valor, esperado] of casos) {
    assert.equal(redireccionValida(valor, 'demo'), esperado, String(valor))
  }
})

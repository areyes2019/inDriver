import assert from 'node:assert/strict'
import { test } from 'node:test'
import {
  aplicarMensaje,
  debeSonar,
  marcarLeidas,
  tituloConContador,
  totalSinLeer,
  type ConversacionRepartidor,
} from '../mensajesRepartidores.ts'

function renglon(id: number, sinLeer: number, idUltimo: number): ConversacionRepartidor {
  return {
    id_conductor: id,
    nombre: `Repartidor ${id}`,
    color: '#123456',
    conectado: true,
    sin_leer: sinLeer,
    ultimo: { id_mensaje: idUltimo, texto: 'Hola', origen: 'DESPACHADOR', created_at: null },
  }
}

test('una respuesta del repartidor sube su renglón y suma una sin abrir (spec 047 v1.11, RN-MD-41)', () => {
  const lista = [renglon(1, 0, 10), renglon(2, 0, 5)]
  const nueva = aplicarMensaje(lista, {
    id_conductor: 2,
    id_mensaje: 11,
    texto: 'Todo bien 👍',
    origen: 'REPARTIDOR',
    created_at: '2026-12-26T10:00:00-06:00',
  })

  assert.ok(nueva)
  assert.deepEqual(
    nueva.map((c) => c.id_conductor),
    [2, 1],
  )
  assert.equal(nueva[0]?.sin_leer, 1)
  assert.equal(nueva[0]?.ultimo.texto, 'Todo bien 👍')
  assert.equal(totalSinLeer(nueva), 1)
})

test('un mensaje de despacho sube el renglón sin sumar', () => {
  const nueva = aplicarMensaje([renglon(1, 0, 10), renglon(2, 1, 5)], {
    id_conductor: 2,
    id_mensaje: 12,
    texto: '¿Vienes?',
    origen: 'DESPACHADOR',
    created_at: null,
  })

  assert.equal(nueva?.[0]?.id_conductor, 2)
  assert.equal(nueva?.[0]?.sin_leer, 1)
})

test('un aviso repetido no cuenta dos veces y uno de alguien fuera de la lista pide recargar', () => {
  const lista = [renglon(1, 1, 10)]
  const repetido = { id_conductor: 1, id_mensaje: 10, texto: 'x', origen: 'REPARTIDOR' as const, created_at: null }

  assert.equal(aplicarMensaje(lista, repetido), lista)
  assert.equal(aplicarMensaje(lista, { ...repetido, id_conductor: 9, id_mensaje: 20 }), null)
})

test('abrir la conversación deja sus respuestas en cero sin tocar a los demás (RN-MD-25)', () => {
  const lista = [renglon(1, 2, 10), renglon(2, 3, 5)]
  const nueva = marcarLeidas(lista, 1)

  assert.equal(totalSinLeer(nueva), 3)
  assert.equal(marcarLeidas(nueva, 1), nueva)
})

test('el renglón lleva el folio del viaje del último mensaje (spec 047 v1.12, RN-MD-50)', () => {
  const nueva = aplicarMensaje([renglon(1, 0, 10)], {
    id_conductor: 1,
    id_mensaje: 11,
    texto: 'Voy para allá',
    origen: 'REPARTIDOR',
    created_at: null,
    numero_pedido: 'ENV-000047',
  })

  assert.equal(nueva?.[0]?.ultimo.numero_pedido, 'ENV-000047')
})

test('solo suena cuando el repartidor escribe primero, una vez y nunca para el espectador (D-70, RN-MD-53)', () => {
  const primero = {
    id_conductor: 1,
    id_mensaje: 30,
    texto: 'Problema con la moto',
    origen: 'REPARTIDOR' as const,
    created_at: null,
    escribe_primero: true,
  }
  const sonaron = new Set<number>()

  assert.equal(debeSonar(primero, false, sonaron), true)
  assert.equal(debeSonar(primero, true, sonaron), false)
  assert.equal(debeSonar(primero, false, new Set([30])), false)
  assert.equal(debeSonar({ ...primero, escribe_primero: false }, false, sonaron), false)
  assert.equal(debeSonar({ ...primero, origen: 'DESPACHADOR' }, false, sonaron), false)
  assert.equal(debeSonar({ ...primero, escribe_primero: undefined }, false, sonaron), false)
})

test('el título de la pestaña lleva el número sin repetirlo (RN-MD-45)', () => {
  assert.equal(tituloConContador('Vlyyt', 3), '(3) Vlyyt')
  assert.equal(tituloConContador('(3) Vlyyt', 5), '(5) Vlyyt')
  assert.equal(tituloConContador('(5) Vlyyt', 0), 'Vlyyt')
  assert.equal(tituloConContador('Vlyyt', 0), 'Vlyyt')
})

import assert from 'node:assert/strict'
import { test } from 'node:test'
import {
  cuantoFalta,
  horaAmPm,
  horasVigentes,
  leerHorasProgramables,
} from '../horasProgramables.ts'

const MIN = 60_000
const ahora = Date.UTC(2026, 11, 20, 19, 7) // 13:07 en Celaya

const horas = [
  { hora: '13:15', inicioMs: ahora + 8 * MIN },
  { hora: '13:30', inicioMs: ahora + 23 * MIN },
  { hora: '13:45', inicioMs: ahora + 38 * MIN },
]

test('solo deja las horas que están al menos 15 minutos después de ahora', () => {
  assert.deepEqual(
    horasVigentes(horas, ahora, 15).map((h) => h.hora),
    ['13:30', '13:45'],
  )
})

test('conforme pasa el tiempo, las horas se van quitando', () => {
  assert.deepEqual(
    horasVigentes(horas, ahora + 9 * MIN, 15).map((h) => h.hora),
    ['13:45'],
  )
})

test('usa la hora del servidor aunque el reloj del equipo vaya adelantado', () => {
  const datos = leerHorasProgramables(
    {
      ahora_ms: ahora,
      anticipacion_min: 15,
      ventana_min: 60,
      abierto_ahora: true,
      horario: 'Todos los días, a cualquier hora',
      dias: [
        {
          clave: 'hoy',
          fecha: '2026-12-20',
          horas: [{ hora: '13:30', inicio_ms: ahora + 23 * MIN }],
        },
      ],
    },
    ahora + 20 * MIN,
  )
  assert.equal(datos.desfaseMs, -20 * MIN)
  assert.equal(datos.dias[0]!.horas[0]!.inicioMs, ahora + 23 * MIN)
})

test('dice cuánto falta en palabras cortas', () => {
  assert.equal(cuantoFalta(ahora + 23 * MIN, ahora), 'en 23 min')
  assert.equal(cuantoFalta(ahora + 60 * MIN, ahora), 'en 1 h')
  assert.equal(cuantoFalta(ahora + 135 * MIN, ahora), 'en 2 h 15 min')
})

test('muestra la hora con am y pm', () => {
  assert.equal(horaAmPm('18:15'), '6:15 pm')
  assert.equal(horaAmPm('09:30'), '9:30 am')
  assert.equal(horaAmPm('00:00'), '12:00 am')
  assert.equal(horaAmPm('12:45'), '12:45 pm')
})

import assert from 'node:assert/strict'
import { describe, it } from 'node:test'
import { AVANCE_INICIAL, calcularAvance } from '../recorteRuta.ts'

// Una calle recta hacia el norte, de unos 1.1 km, partida en dos tramos.
const TRAZO = [
  { lat: 20.5268, lng: -100.838 },
  { lat: 20.5318, lng: -100.838 },
  { lat: 20.5368, lng: -100.838 },
]

// A media calle del primer tramo, unos 280 m al norte del inicio.
const SOBRE_EL_TRAZO = { lat: 20.5293, lng: -100.838 }
// Mismo punto, unos 200 m al este: otra calle.
const OTRA_CALLE = { lat: 20.5293, lng: -100.8361 }

describe('calcularAvance', () => {
  it('avanza cuando el conductor va sobre el trazo', () => {
    const resultado = calcularAvance(TRAZO, AVANCE_INICIAL, SOBRE_EL_TRAZO)

    assert.equal(resultado.tipo, 'AVANZO')
    assert.equal(resultado.tipo === 'AVANZO' && resultado.avance.tramo, 0)
  })

  it('no avanza si la posición se repite', () => {
    const primero = calcularAvance(TRAZO, AVANCE_INICIAL, SOBRE_EL_TRAZO)
    assert.equal(primero.tipo, 'AVANZO')
    if (primero.tipo !== 'AVANZO') return

    assert.deepEqual(calcularAvance(TRAZO, primero.avance, SOBRE_EL_TRAZO), { tipo: 'SIN_AVANCE' })
  })

  it('un brinco corto del GPS hacia atrás no cuenta como desvío', () => {
    const primero = calcularAvance(TRAZO, AVANCE_INICIAL, SOBRE_EL_TRAZO)
    if (primero.tipo !== 'AVANZO') return assert.fail('debía avanzar')

    // Unos 20 m atrás: sigue dentro de la tolerancia de 80 m.
    const atras = { lat: 20.5291, lng: -100.838 }

    assert.deepEqual(calcularAvance(TRAZO, primero.avance, atras), { tipo: 'SIN_AVANCE' })
  })

  it('avisa que va fuera del trazo cuando el conductor toma otra calle', () => {
    assert.deepEqual(calcularAvance(TRAZO, AVANCE_INICIAL, OTRA_CALLE), {
      tipo: 'FUERA_DEL_TRAZO',
    })
  })

  it('volver a la parte ya recorrida cuenta como ir fuera del trazo', () => {
    const avanceSegundoTramo = { tramo: 1, fraccion: 0.5 }

    assert.deepEqual(calcularAvance(TRAZO, avanceSegundoTramo, SOBRE_EL_TRAZO), {
      tipo: 'FUERA_DEL_TRAZO',
    })
  })
})

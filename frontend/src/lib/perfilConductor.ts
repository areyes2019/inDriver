/**
 * Licencia, despachador y vehículo de un conductor (spec tenant/003, tenant/004 y tenant/037, D7).
 * Lo capturan "Nuevo conductor" y "Autorizar" una solicitud de registro con
 * `PerfilConductorCampos.vue`.
 */
export interface PerfilConductor {
  numero_licencia: string
  fecha_vencimiento_licencia: string
  id_despachador: string | number
  placa: string
  marca: string
}

export function perfilConductorVacio(): PerfilConductor {
  return {
    numero_licencia: '',
    fecha_vencimiento_licencia: '',
    id_despachador: '',
    placa: '',
    marca: '',
  }
}

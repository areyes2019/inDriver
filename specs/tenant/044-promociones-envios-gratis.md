# SPEC-044 — Promociones: envíos gratis con código por WhatsApp

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-044 |
| Módulo | Pedidos / Promociones |
| Versión | 1.1 |
| Estado | Aprobada el 2026-12-15 (asunciones, adiciones técnicas y modalidad Prepago, §18). Implementada el 2026-12-15 (ver §19). v1.1 (2026-12-16): respuestas al código con tono de bienvenida (ver §20) |
| Depende de | SPEC tenant/006 (pedidos y máquina de estados), SPEC tenant/013 (app del repartidor), SPEC tenant/015 (tarifas, modalidad Prepago/Comisión), SPEC tenant/030 (comisiones y liquidaciones), SPEC tenant/031 (pedidos por WhatsApp), SPEC tenant/043 (Ver mi envío) |
| Modifica | SPEC tenant/031 → 1.4, SPEC tenant/043 → 1.3, SPEC tenant/013 (sección "Cambios por la spec 044") |
| Reemplaza | — |

---

> **Nombres:** las clases, tablas, columnas y rutas nuevas son propuestas y pueden cambiar al programarlas.

> **Producción:** nada de esta spec se despliega sin autorización expresa del dueño. Todo sale
> apagado: ninguna flotilla tiene promociones hasta que Moto Panda la habilita (D-07).

> **Primera versión de un motor más grande.** La historia completa (descuentos por porcentaje,
> fidelización, patrocinadores flotilla y comercio, promociones de toda la plataforma) queda para
> versiones futuras. Esta versión resuelve un caso: el dueño regala envíos con un código y paga a
> los repartidores lo que no cobraron.

## 1. Historia de usuario

Como dueño quiero crear una promoción con un código (por ejemplo PANDA04) que le dé a cada cliente
3 envíos gratis, con un tope de 50 envíos en toda la campaña. El cliente escribe el código en
WhatsApp y su envío le sale en $0. El repartidor gana lo mismo que en cualquier envío, porque yo le
pago lo que no cobró, y el sistema me dice cuánto le debo a cada repartidor.

**Ejemplo.** Lanzo 50 envíos gratis de $45. El repartidor A hace 20, B hace 20 y C hace 10. El
reporte dice: A $900, B $900, C $450, total $2,250. Registro los pagos y el reporte me muestra lo que
falta.

## 2. Objetivo

- La tarifa del envío **nunca se modifica**: `pedidos.importe_envio` guarda el precio normal. La
  promoción es un dato aparte que dice cuánto no se le cobra al cliente.
- Comisiones, viajes prepagados, consumo de viajes de la flotilla y tarifa de regreso se calculan
  con el precio normal, como si no hubiera promoción.
- Lo que el repartidor dejó de cobrar queda registrado por envío, y el dueño lleva la cuenta de lo
  que le paga.

## 3. Alcance

**Incluye**

- Un tipo de promoción: **envíos gratis con código**.
- Pantalla **Promociones** en el Panel de la flotilla (solo `AdminCliente`): crear, editar, pausar,
  reporte por repartidor y registro de pagos.
- Interruptor por flotilla en la administración central de Moto Panda.
- Canal WhatsApp: reconocer el código, aplicarlo, mostrarlo en el resumen y en las respuestas.
- App del repartidor: $0 por cobrar una vez tomado el envío, sin publicar otra versión.
- Panel: etiqueta en la lista y desglose en el detalle del envío.
- Ver mi envío (spec 043): leyenda de envío gratis.

**No incluye**

- Descuentos por porcentaje o importe fijo, tope en pesos por envío, fidelización.
- Promociones de toda la plataforma, por ciudad o por grupo de clientes; patrocinadores flotilla o
  comercio.
- Promociones en la app de clientes (spec 035) y en la captura del Panel.
- Que el sistema mueva dinero: el dueño le paga al repartidor en efectivo o transferencia y solo lo
  registra.
- El letrero "Promoción PANDA04" dentro de la app del repartidor: el dato llega desde ya (D-01),
  pero la app lo mostrará en su siguiente versión publicada.

## 4. Decisiones

| # | Decisión |
|---|---|
| D-01 | **App del repartidor (adición 1, opción C).** El servidor manda en `importe_envio` lo que el repartidor cobra, y además un objeto `promocion` con el código y el precio normal, para que la siguiente versión de la app ponga el letrero. Funciona con la app ya instalada. Ajuste encontrado al redactar: la oferta y la lista de disponibles siguen mostrando el precio normal ("+ $45", lo que el repartidor gana); el $0 solo aparece desde que el repartidor toma el envío (RN-30) |
| D-02 | **Todo vive en la base de la flotilla (adición 2, opción A).** Promoción, clientes que la activaron, usos y pagos. Una promoción no existe para otra flotilla |
| D-03 | **Llave al apartar (adición 3, opción A).** El envío gratis se aparta en la misma transacción que crea el pedido, con `lockForUpdate` sobre la fila de la promoción. Es imposible pasar del tope total o del tope por cliente |
| D-04 | **Código por texto exacto, antes de la IA (adición 4, opción C).** El servidor busca el código en el mensaje; la IA nunca decide si hay código. Si el mensaje habla de código, cupón o promo y no coincide ninguno, el bot pide que lo vuelva a escribir |
| D-05 | **Aplica en cualquier forma de pago (adición 5, opción C).** Paga el que envía o paga el que recibe: el envío vale $0 para quien lo pague, y el bot se lo deja claro al vendedor. La tarifa de regreso no es gratis |
| D-06 | **Se marca en todos lados (adición 6, opción A).** Lista y detalle del Panel, y Ver mi envío |
| D-07 | **Interruptor central (adición 7, opción C).** Moto Panda habilita las promociones por flotilla desde su administración. Apagado por defecto |
| D-08 | **Pruebas (adición 8, opción C).** Las 13 pruebas automáticas de §13 y una prueba real con una flotilla de prueba |

## 5. Actores y permisos

| Actor | Puede |
|---|---|
| ADMIN_CENTRAL | Habilitar o deshabilitar promociones en una flotilla |
| AdminCliente (dueño de la flotilla) | Crear, editar, pausar y reanudar promociones; ver el reporte; registrar pagos a repartidores. Solo si la flotilla está habilitada |
| Despachador | Ve la etiqueta y el desglose en los envíos. No crea promociones ni aplica códigos |
| Cliente de WhatsApp | Escribe el código; recibe envíos gratis |
| Repartidor | Ve "+ $45" al ofertar y "Cobrar $0" al entregar |

## 6. Pantallas

### 6.1 Administración central — detalle de la flotilla

Un interruptor **Promociones** (sí/no) en `DetalleTenantView.vue`. Al cambiarlo se anota en
`logs_centrales` (`tipo = 'PROMOCIONES'`, `accion = 'CAMBIO_ESTADO'`).

### 6.2 Panel de la flotilla — Promociones

Entrada nueva en el menú lateral, solo para `AdminCliente` y solo si la flotilla está habilitada.

**Lista.** Una fila por promoción: nombre, código, estado (Activa / Pausada / Terminada), usados de
tope ("32 de 50"), vigencia, total generado y pendiente de pagar.

**Formulario.** Nombre, código, envíos gratis por cliente, tope total de envíos, fecha de inicio,
fecha de fin. Botón Pausar / Reanudar.

**Detalle y reporte.** Encabezado con los números de la campaña: apartados (envíos confirmados en
camino), usados, disponibles, total generado, pagado y pendiente. Debajo, una fila por repartidor:

| Repartidor | Envíos gratis | Generado | Pagado | Pendiente | |
|---|---|---|---|---|---|
| A | 20 | $900.00 | $500.00 | $400.00 | Registrar pago |
| B | 20 | $900.00 | $900.00 | $0.00 | |
| C | 10 | $450.00 | $0.00 | $450.00 | Registrar pago |

Al abrir un repartidor: sus envíos gratis (folio, fecha, cliente, precio normal) y sus pagos (fecha,
monto, nota, quién lo registró). Debajo, la lista de clientes que activaron el código, con cuántos
envíos gratis llevan.

**Registrar pago.** Monto y nota opcional. No admite más que el pendiente del repartidor en esa
promoción (RN-42).

### 6.3 Panel — envíos

- **Lista** (Viajes en turno e historial): junto al importe, la etiqueta "🎁 PANDA04".
- **Detalle**: "Envío normal: $45.00 · Promoción PANDA04: −$45.00 · Cobrar: $0.00".

### 6.4 Ver mi envío (spec 043)

Una línea "🎁 Envío gratis con PANDA04" bajo los datos del envío. Solo con el uso apartado o
confirmado.

## 7. Mensajes de WhatsApp

Frases fijas en `FrasesBot`, con varias versiones al azar (031, D17). Ejemplos (los textos vigentes
son los de la v1.1, §20):

| Clave | Texto de ejemplo |
|---|---|
| `promo_activada` | "¡Listo! Tu código PANDA04 te da 3 envíos gratis. Te quedan 3 🎁" |
| `promo_ya_activada` | "Tu código PANDA04 ya está activo. Te quedan 2 envíos gratis" |
| `promo_agotada_cliente` | "Ya usaste tus 3 envíos gratis de PANDA04. ¡Gracias por usarlos!" |
| `promo_terminada` | "La promoción PANDA04 ya terminó, pero con gusto te llevamos tu envío a su precio normal" |
| `promo_no_encontrada` | "No encontré ese código. ¿Me lo escribes de nuevo?" |
| `promo_se_acabo_al_confirmar` | "La promoción PANDA04 se acaba de terminar; tu envío cuesta $45. ¿Lo confirmo?" |

**Resumen del pedido** (031, `resumen()`), con el tachado de WhatsApp (`~texto~`):

- Paga el que envía: `🛵 Envío: ~$45~ $0 🎁 PANDA04 (te quedan 2)`.
- Paga el que recibe: `🛵 Envío: ~$45~ $0 para {destinatario} 🎁 PANDA04 (te quedan 2)`.
- Contra entrega: el total que paga el comprador baja el envío ("cobra $300 por el producto, el
  envío va gratis"). La línea del regreso dice: "Si {destinatario} no paga, te regresa el paquete y
  tú le devuelves $300 de adelanto más $14 por el regreso" (sin el envío; RN-23).

"Te quedan" cuenta el envío del resumen como ya usado.

## 8. Modelo de datos (base de la flotilla)

### Tabla nueva `promociones`

| Columna | Tipo | Uso |
|---|---|---|
| `id_promocion` | PK | |
| `nombre` | varchar(80) | Para el Panel |
| `codigo` | varchar(20), único | Guardado ya normalizado: mayúsculas, solo letras y números (RN-01) |
| `envios_por_cliente` | smallint ≥ 1 | 3 en el ejemplo |
| `tope_envios` | int ≥ 1 | 50 en el ejemplo |
| `fecha_inicio`, `fecha_fin` | date | Vigencia, los dos días incluidos, hora de la flotilla |
| `estado` | enum `ACTIVA`, `PAUSADA` | "Terminada" no se guarda: se deduce por fecha o tope (RN-05) |
| `id_usuario` | FK nula | Quién la creó |
| `created_at`, `updated_at` | | |

### Tabla nueva `promocion_clientes`

Quién activó el código. Activar no gasta envíos.

| Columna | Tipo | Uso |
|---|---|---|
| `id` | PK | |
| `id_promocion` | FK | |
| `telefono` | varchar(20) | E.164, el de la conversación (031) |
| `id_cliente` | FK nula | Si ya está registrado |
| `activada_en` | datetime | |
| | `UNIQUE(id_promocion, telefono)` | Activar dos veces no duplica |

### Tabla nueva `promocion_usos`

Un envío gratis.

| Columna | Tipo | Uso |
|---|---|---|
| `id_uso` | PK | |
| `id_promocion` | FK | |
| `id_pedido` | FK, **única** | Un pedido, a lo más un uso |
| `telefono` | varchar(20) | Para el tope por cliente |
| `id_conductor` | FK nula | Se anota al confirmarse (RN-21) |
| `importe_normal` | decimal(10,2) | El `importe_envio` del pedido al crearse (RN-20) |
| `estado` | enum `APARTADO`, `CONFIRMADO`, `LIBERADO` | RN-21, RN-22 |
| `confirmado_en`, `liberado_en` | datetime nulos | |
| `created_at`, `updated_at` | | |

Índices: `(id_promocion, estado)`, `(id_promocion, telefono, estado)`, `(id_promocion, id_conductor, estado)`.

### Tabla nueva `promocion_pagos`

Lo que el dueño le paga a un repartidor por una promoción. Registro interno: el sistema no mueve
dinero (igual que `liquidaciones_comision`, spec 030).

| Columna | Tipo | Uso |
|---|---|---|
| `id_pago` | PK | |
| `id_promocion` | FK | |
| `id_conductor` | FK | |
| `monto` | decimal(10,2) > 0 | |
| `nota` | varchar(120) nula | |
| `id_usuario` | FK nula | Quién lo registró |
| `created_at`, `updated_at` | | |

No se editan ni se borran.

### Configuración

- `configuraciones_tenant`, clave nueva `promociones` (`Si`/`No`, por defecto `No`). Solo la escribe
  la administración central (D-07); el Panel de la flotilla la lee pero no la cambia.

### Lo que no cambia

`pedidos` no recibe columnas: la promoción de un pedido se lee de `promocion_usos` (relación
`hasOne` con estado distinto de `LIBERADO`). `importe_envio`, `tarifa_regreso`,
`comisiones_conductor`, `prepago_descontado` y `consumos_viajes_tenant` siguen exactamente igual.

## 9. Endpoints

**Administración central**

- `PATCH /api/v1/admin/tenants/{tenant}/promociones` — `{ habilitado: bool }`.

**Panel** (`/t/{slug}`, `AdminCliente`, 403 si la flotilla no está habilitada)

- `GET /promociones` — lista con números.
- `POST /promociones` — crear.
- `PUT /promociones/{promocion}` — editar (RN-04).
- `PATCH /promociones/{promocion}/estado` — pausar o reanudar.
- `GET /promociones/{promocion}` — detalle con reporte por repartidor y clientes.
- `GET /promociones/{promocion}/conductores/{conductor}` — envíos y pagos del repartidor.
- `POST /promociones/{promocion}/conductores/{conductor}/pagos` — registrar pago.

**Cambios en respuestas existentes**

- `Tenant\PedidoResource` (Panel): objeto `promocion` (`codigo`, `importe_normal`, `importe_cobrar`)
  o `null`.
- `Tenant\Conductor\PedidoResource` (app del repartidor): RN-30 y RN-31.
- `Tenant\Conductor\PedidoOfertaResource`: sin cambios en `importe_envio` (RN-30); agrega
  `promocion` para la app futura.
- Respuesta pública de Ver mi envío (043): `promocion_codigo` o `null`.

## 10. Reglas de negocio

### La promoción

- **RN-01.** El código se guarda y se compara normalizado: mayúsculas, sin espacios, guiones ni
  signos, sin acentos. Debe tener entre 4 y 20 letras o números y ser único en la flotilla.
  "Panda 04", "panda-04" y "PANDA04" son el mismo código.
- **RN-02.** Una promoción se puede usar cuando: la flotilla está habilitada, `estado = ACTIVA`, hoy
  está entre `fecha_inicio` y `fecha_fin`, y los usos `APARTADO` + `CONFIRMADO` son menos que
  `tope_envios`.
- **RN-03.** Pausar impide activaciones y apartados nuevos; los envíos ya apartados se respetan.
- **RN-04.** Con al menos un uso, ya no se cambian el código ni los envíos por cliente. El nombre y
  la fecha de fin se pueden cambiar. El tope total puede subir, o bajar sin quedar por debajo de los
  ya usados. Nada de esto cambia un uso ya registrado.
- **RN-05.** "Terminada" es una promoción vencida o con el tope lleno. Se muestra así en el Panel;
  si se sube el tope o se amplía la fecha, vuelve a estar activa.

### El código en WhatsApp

- **RN-10.** Si la flotilla no está habilitada, el bot no busca códigos: el mensaje sigue su camino
  de siempre.
- **RN-11.** Después de BAJA/ALTA (031, RN-51) y antes de la IA, el servidor normaliza el texto
  recibido (RN-01) y busca si contiene el código de alguna promoción de la flotilla, activa o no.
  - Si es una promoción usable (RN-02): activa el código para ese teléfono (`promocion_clientes`,
    sin duplicar) y responde `promo_activada`, o `promo_ya_activada` si ya estaba activo.
  - Si existe pero no es usable: `promo_terminada`.
  - Si el cliente ya gastó sus envíos: `promo_agotada_cliente`.
  - (Ver RN-11a, v1.1: saludo antes de la respuesta.)
- **RN-12.** Si no encontró ningún código pero el mensaje contiene "código", "cupón", "promo" o
  "promoción" (sin importar acentos ni mayúsculas), responde `promo_no_encontrada` y no adivina.
- **RN-13.** El código se quita del texto antes de pasarlo a la IA. Si el mensaje trae además datos
  del pedido ("panda04, quiero mandar un pastel a..."), la respuesta del código va como aviso
  y el pedido sigue igual que hoy (031, `avanzar()`).
- **RN-14.** (Ver RN-14a, v1.1.) Si la hoja ya estaba en el resumen, al activar el código el bot vuelve a mandar el
  resumen con el envío gratis.
- **RN-15.** Con el código activo, todos los envíos siguientes del mismo teléfono salen gratis hasta
  gastar los de la promoción, sin volver a escribirlo (asunción 9).
- **RN-16.** Si un teléfono tiene activadas varias promociones usables, se usa la que activó
  primero.

### El dinero de cada envío

- **RN-20.** Al confirmar el pedido (031, `confirmar()`), en una sola transacción: se bloquea la
  fila de la promoción (`lockForUpdate`), se cuentan los usos del total y del teléfono, se crea el
  pedido con su `importe_envio` normal y se inserta el uso `APARTADO` con `importe_normal` igual a
  ese `importe_envio`. Si entre el resumen y la confirmación ya no queda envío gratis (tope lleno,
  promoción pausada o vencida, o el cliente los gastó en otro chat), no se crea el pedido: la hoja
  vuelve al resumen con el precio normal y el bot responde `promo_se_acabo_al_confirmar`.
- **RN-21.** Al pasar el pedido a `ENTREGADO` o `DEVUELTO` (los "viajes trabajados" que ya generan
  comisión, spec 006 y 030), el uso pasa a `CONFIRMADO` y se anota `id_conductor`. Va diferido
  hasta que el pedido quedó guardado, como la comisión (`diferir()` en `PedidoEstadoService`), y
  sin repetir si `saved()` corre dos veces.
- **RN-22.** Al pasar a `CANCELADO` o `INCIDENCIA`, el uso pasa a `LIBERADO`: el envío gratis
  vuelve al cliente y al tope total (asunción 11). `INCIDENCIA` se trata como cancelación porque
  tampoco genera comisión.
- **RN-23.** El envío gratis cubre solo `importe_envio`. No cubre `importe_cobro` (producto),
  `cargo_extra` (cambios sobre el envío, spec 022) ni `tarifa_regreso`. La tarifa de regreso se
  sigue calculando sobre el precio normal. En un regreso, el vendedor devuelve el adelanto y paga la
  tarifa de regreso, pero no el envío.
- **RN-24.** El precio normal queda fijo al crearse el pedido. Si después cambian las tarifas, lo
  que se le debe al repartidor no cambia (asunción 18).
- **RN-25.** Un pedido programado aparta su envío gratis al confirmarse y lo conserva hasta su
  hora (asunción 23); si vence la promoción mientras tanto, el envío sigue siendo gratis.
- **RN-26.** Comisión, viaje prepagado y consumo de la flotilla se calculan con el `importe_envio`
  normal, sin cambio de código en `PedidoEstadoService::liquidarConductor()` ni en
  `consumirViajeDelTenant()`.

### App del repartidor

- **RN-30.** `PedidoOfertaResource` y el pedido en la lista de disponibles (`PUBLICADO`, sin
  conductor) mandan el `importe_envio` normal: es lo que el repartidor gana ("+ $45").
- **RN-31.** Desde `TOMADO`, `Conductor\PedidoResource` manda en `importe_envio` lo que el
  repartidor cobra: `0` con un uso apartado o confirmado. `tarifa_regreso` va normal. Con eso la
  app ya instalada muestra "Cobrar: $0" (o solo el producto en contra entrega) y, en un regreso,
  cobra al vendedor adelanto + tarifa de regreso, sin el envío (`dineroViaje.js`).
- **RN-32.** Los dos resources agregan `promocion: { codigo, importe_normal }` o `null`. La app
  actual lo ignora; la siguiente versión publicada mostrará "Envío: $0 — Promoción PANDA04".

### Reporte y pagos

- **RN-40.** Generado por repartidor = suma de `importe_normal` de sus usos `CONFIRMADO` en la
  promoción. Pagado = suma de `promocion_pagos`. Pendiente = generado − pagado. Se calculan siempre
  de las tablas, sin contadores guardados.
- **RN-41.** Los usos `APARTADO` aparecen en el encabezado como "en camino" y no cuentan como
  generados.
- **RN-42.** Registrar un pago bloquea al conductor (`lockForUpdate`, como
  `LiquidacionComisionService`), vuelve a calcular el pendiente y rechaza un monto de cero o mayor
  que el pendiente. Se anota en `auditoria`.
- **RN-43.** Los pagos de promoción son una cuenta aparte: no tocan `liquidaciones_comision`,
  `ventas_viajes_conductor` ni `conductores.saldo`.

### Aislamiento

- **RN-50.** Una promoción solo existe en su flotilla: un código de otra flotilla no se reconoce.
- **RN-51.** Los envíos sin promoción no cambian en nada: mismas respuestas, mismos mensajes,
  mismas cuentas.

## 11. Cambios en archivos

| Archivo | Cambio |
|---|---|
| Migraciones tenant (nuevas) | `promociones`, `promocion_clientes`, `promocion_usos`, `promocion_pagos` |
| Modelos `Promocion`, `PromocionCliente`, `PromocionUso`, `PromocionPago` (nuevos) | §8 |
| `ConfiguracionTenant` | Constante `PROMOCIONES` |
| `App\Services\PromocionService` (nuevo) | Normalizar y buscar códigos, activar, calcular lo que queda, apartar con llave, confirmar, liberar, reporte. Único lugar con esta lógica: la app de clientes y el Panel lo usarán en versiones futuras |
| `App\Services\PagoPromocionService` (nuevo) | RN-42 |
| `ConversacionWhatsappService` | Búsqueda del código antes de la IA (RN-11 a RN-14); `resumen()` con el envío gratis (§7); `confirmar()` aparta dentro de la transacción (RN-20) |
| `FrasesBot` y su archivo de frases | Claves de §7 |
| `PedidoEstadoService` | Diferir confirmar o liberar el uso en `ENTREGADO`/`DEVUELTO` y `CANCELADO`/`INCIDENCIA` (RN-21, RN-22) |
| `Tenant\Conductor\PedidoResource`, `PedidoOfertaResource` | RN-30 a RN-32 |
| `Tenant\PedidoResource` | Objeto `promocion` |
| `SeguimientoPublicoController` | `promocion_codigo` |
| `Admin\TenantController` (o controlador nuevo) | Interruptor de D-07, con `logs_centrales` |
| `Tenant\PromocionController` (nuevo) | Endpoints del Panel |
| Frontend Panel | `PromocionesView.vue` (lista, formulario, detalle), entrada en el menú lateral, etiqueta y desglose en envíos |
| Frontend central | Interruptor en `DetalleTenantView.vue` |
| Página de Ver mi envío | Leyenda de §6.4 |
| `specs/tenant/031`, `043`, `013` | Versiones que apuntan aquí |

## 12. Criterios de aceptación

1. Con la flotilla sin habilitar no se ve Promociones en el Panel y el bot no reconoce ningún
   código.
2. Moto Panda habilita la flotilla y el dueño crea PANDA04 (3 por cliente, tope 50, vigencia).
3. "Hola, tengo el código panda 04" activa el código y el bot dice que le quedan 3.
4. El resumen muestra `~$45~ $0 🎁 PANDA04 (te quedan 2)`; al confirmar se crea el pedido con
   `importe_envio = 45` y un uso apartado.
5. El repartidor ve "+ $45" en la oferta y "Cobrar: $0" tras tomar el envío, con la app ya
   instalada.
6. Al entregarse, el uso queda confirmado a nombre del repartidor y su comisión o su viaje
   prepagado se calculan con $45.
7. El cuarto envío del mismo teléfono sale a precio normal.
8. Con 50 usos, el código responde que la promoción terminó.
9. Cancelar un envío gratis le devuelve el envío al cliente y al tope.
10. "Tengo el cupón pandda04" recibe "No encontré ese código. ¿Me lo escribes de nuevo?".
11. El Panel muestra "🎁 PANDA04" en la lista y el desglose en el detalle; Ver mi envío muestra
    "Envío gratis con PANDA04".
12. El reporte muestra por repartidor sus envíos, generado, pagado y pendiente; registrar un pago
    baja el pendiente y no admite más de lo pendiente.
13. En contra entrega el comprador paga solo el producto; en un regreso el vendedor paga el
    adelanto y la tarifa de regreso, sin el envío.

## 13. Pruebas automáticas

1. `PromocionCodigoTest`: "Panda 04", "panda-04" y "PANDA04" se reconocen; "pandda04" no se
   aplica, y con "cupón" en el mensaje responde `promo_no_encontrada`.
2. `PromocionTopesTest`: un teléfono usa 3 y el 4.º cuesta normal.
3. `PromocionTopesTest`: con 50 usos el 51.º cuesta normal.
4. `PromocionConcurrenciaTest`: dos confirmaciones simultáneas con 1 envío disponible: solo una lo
   aparta y la otra recibe `promo_se_acabo_al_confirmar` sin pedido creado.
5. `PromocionCicloTest`: `CANCELADO` e `INCIDENCIA` liberan; `ENTREGADO` y `DEVUELTO` confirman con
   el conductor; un `saved()` repetido no duplica.
6. `PromocionVigenciaTest`: vencida y pausada no se aplican; un apartado antes de vencer se respeta.
7. `PromocionRepartidorTest`: oferta con 45, pedido tomado con 0; la comisión (modalidad Comisión) y
   `prepago_descontado` (modalidad Prepago) iguales que sin promoción.
8. `PromocionContraEntregaTest`: el comprador paga solo el producto; `tarifa_regreso` sobre 45; el
   regreso no cobra el envío.
9. `PromocionReporteTest`: el ejemplo A 20, B 20, C 10 a $45 da $900, $900 y $450.
10. `PagoPromocionTest`: un pago baja el pendiente; cero o más del pendiente se rechaza; dos pagos
    simultáneos no pagan de más.
11. `PromocionHabilitacionTest`: con la flotilla sin habilitar, el bot ignora el código y los
    endpoints del Panel responden 403.
12. `PromocionAislamientoTest`: el código de una flotilla no funciona en otra.
13. Las pruebas actuales de WhatsApp, comisiones, prepago y app del repartidor pasan sin cambios
    (RN-51).

## 14. Plan de implementación

1. Tablas, modelos, `PromocionService` y sus pruebas (1 a 6, 12).
2. WhatsApp: código, resumen, apartado al confirmar.
3. Ciclo del pedido y resources de la app del repartidor (pruebas 5, 7, 8).
4. Reporte y pagos (pruebas 9, 10).
5. Pantallas del Panel, interruptor central y Ver mi envío.
6. Despliegue con todo apagado; prueba real en una flotilla de prueba: activar PANDA04, hacer 3
   envíos con un repartidor de prueba (uno cancelado), revisar el reporte y registrar un pago.

## 15. Riesgos

- **Repartidor con la app vieja.** Mientras no se publique una versión nueva, ve "Cobrar: $0" sin
  la palabra "promoción". Se mitiga con D-01 y avisándoles a los repartidores de la flotilla.
- **Cuentas nuevas para repetir el regalo.** El tope es por teléfono; alguien con varios números
  puede usar varias veces el código. Con un tope total de 50 el costo máximo está acotado. Las
  medidas contra cuentas falsas quedan para la versión grande.
- **Código compartido en redes.** Cualquiera que lo vea puede usarlo. El tope total y la pausa son
  el control.
- **El dueño le paga al repartidor fuera del sistema.** Si no lo registra, el reporte dirá que le
  debe. El reporte es su herramienta de control, no un pago automático.

## 16. Adiciones técnicas aprobadas

1. App del repartidor: monto por cobrar en el campo de siempre más el dato de promoción (D-01).
2. Todo en la base de la flotilla (D-02).
3. Llave al apartar (D-03).
4. Código por texto exacto antes de la IA, con ayuda si se escribió mal (D-04).
5. Aplica en cualquier forma de pago, con aviso al vendedor (D-05).
6. Etiqueta en el Panel y en Ver mi envío (D-06).
7. Interruptor central por flotilla (D-07).
8. 13 pruebas automáticas y prueba real (D-08).

## 17. Asunciones aprobadas (2026-12-15)

1. La crea el dueño de la flotilla desde el Panel, en "Promociones".
2. Un solo tipo: envíos gratis con código.
3. Se configura con nombre, código, envíos por cliente, tope total, fechas e interruptor activa/pausada.
4. El código no distingue mayúsculas, minúsculas ni espacios.
5. El envío sale gratis completo, sin tope en pesos.
6. El cliente puede escribir el código en cualquier momento antes de confirmar.
7. El bot confirma el código y dice cuántos envíos le quedan.
8. El resumen muestra el precio normal tachado, el descuento y "Envío: $0".
9. Los envíos se cuentan por teléfono; basta con poner el código una vez.
10. El envío gratis cubre solo el envío, no el cobro de producto.
11. Si el envío se cancela, se le regresa al cliente y no cuenta en el tope.
12. Por ahora solo en WhatsApp.
13. El repartidor ve "Cobrar envío: $0 (promoción)" (el letrero llega con la siguiente versión de la app, D-01).
14. Su comisión o su viaje prepagado se calculan con el precio normal.
15. El sistema no le paga al repartidor; el dueño le paga y lo registra.
16. Reporte con una fila por repartidor: envíos, cuánto suman y cuánto se le ha pagado.
17. Registro de pagos con lo que falta por pagar, como en comisiones.
18. Cada envío guarda su precio normal; cambiar las tarifas no cambia lo que se le debe.
19. Un cargo extra no es gratis: lo paga el cliente.
20. Al llegar al tope o a la fecha de fin, el código deja de funcionar y el bot lo avisa.

## 18. Modalidad de la flotilla (resuelto el 2026-12-15)

La flotilla donde se usará PANDA04 trabaja con **Prepago**: el repartidor se queda con el efectivo
del envío, así que lo que no cobró es exactamente lo que el dueño le debe. El reporte de §6.2 es una
deuda con cada repartidor, y el ejemplo de la §1 aplica tal cual.

En una flotilla con **Comisión**, donde el repartidor entrega el efectivo y la flotilla le paga su
comisión, un envío gratis no le quita nada al repartidor: su comisión sigue igual (RN-26) y quien deja
de recibir el envío es la flotilla. Ahí el reporte se leería como "lo que la flotilla dejó de
recibir", no como deuda. Esta versión no cambia nada por modalidad; si alguna vez se habilita en una
flotilla con Comisión, se revisa antes.

## 19. Cómo quedó (2026-12-15)

- **Servicios.** `App\Services\Promociones\PromocionService` (normalizar, buscar, activar, apartar,
  confirmar, liberar, reporte) y `PagoPromocionService` (RN-42). `ActivacionPromocion` y
  `PromocionNoDisponible` en la misma carpeta. `App\Support\PromocionDePedido` arma el objeto
  `promocion` para el Panel, la app del repartidor y Ver mi envío.
- **Apartado en la transacción del alta.** `CreacionPedidoService::crear()` recibe un tercer
  parámetro opcional `$alInsertar`, que corre dentro de la transacción que inserta el pedido y antes
  de publicarlo. Si lanza `PromocionNoDisponible`, el pedido no se crea. El Panel y la app de
  clientes no lo pasan y siguen igual.
- **La hoja recuerda la promoción del resumen.** Columna nueva `whatsapp_solicitudes.id_promocion`
  (misma migración). Al confirmar se aparta exactamente la promoción con la que se mandó el resumen;
  sin esto, una promoción pausada después del resumen creaba el pedido a precio normal sin avisar.
  Lo encontró la prueba de "se termina antes de confirmar".
- **Código con al menos una letra.** El formulario rechaza códigos solo de números ("2024"), para
  que un número de calle o de teléfono en un mensaje no active una promoción.
- **RN-12 afinada.** "No encontré ese código" sale cuando el mensaje habla de código, cupón o promo
  y además es corto (4 palabras o menos) o trae una palabra con letras y números ("pandda04"). Así
  "¿tienen alguna promo para hoy?" sigue a la IA como siempre.
- **Mensaje con solo el código.** No pasa por la IA: con el resumen en pantalla se reenvía con el
  envío gratis; con un pedido a medias se repite la pregunta; sin pedido se pregunta qué se envía.
- **Cierre del uso.** `PedidoEstadoService::cerrarPromocion()` difiere `confirmar()` en
  `ENTREGADO`/`DEVUELTO` y `liberar()` en `CANCELADO`/`INCIDENCIA` (RN-21, RN-22).
- **Teléfono del uso.** E.164 (`+524611234567`); sin teléfono en el webhook, `wa:{BSUID}`.
- **Panel.** La lista de Viajes en turno no muestra importes, así que la etiqueta "🎁 PANDA04" va
  junto al folio. El detalle muestra "Envío normal", "🎁 Promoción PANDA04 −$45" y "Envío a
  cobrar $0" (no "Cobrar", porque en contra entrega el repartidor sí cobra el producto). El cobro al
  vendedor por regreso ya no suma el envío cuando es gratis.
- **Menú.** "Promociones" aparece con `promociones = true` en la respuesta del usuario del Panel
  (`AuthController::respuestaUsuario`). Tras habilitarla desde el central, el dueño la ve al volver
  a entrar o recargar.
- **Pantallas.** `views/tenant/promociones/PromocionesView.vue` (lista y detalle en
  `/{slug}/panel/promociones/{id?}`), `components/promociones/PromocionFormModal.vue` y
  `RepartidorPromocionModal.vue`. Interruptor en `DetalleTenantView.vue` del central.
- **Pruebas.** `tests/Feature/Tenant/PromocionTest.php` (15), 6 casos nuevos en
  `WhatsappAsistenteTest.php` y 1 en `SeguimientoEnlaceTest.php`.

## 20. Versión 1.1 (2026-12-16): respuestas al código con tono de bienvenida

**Por qué.** El dueño lanza la promoción PANDA03 (3 envíos gratis por cliente). Pidió que, cuando el
cliente escriba el código, el bot conteste con calidez ("con gusto te atendemos", "¿deseas un
envío?"). No hace falta entrenar a la IA: el código lo reconoce el servidor antes de la IA (D-04,
RN-11) y la respuesta sale de frases fijas, así que se reescriben esas frases. PANDA03 no requiere
código: se crea en el Panel → Promociones con la flotilla habilitada (D-07).

**Asunciones aprobadas.**

1. PANDA03 es una promoción como PANDA04 (3 envíos por teléfono), dada de alta en el Panel.
2. Se reconoce como se escriba: "Panda03", "panda 03", "PANDA-03" (RN-01).
3. El cambio de tono vale para todos los códigos, no solo PANDA03.
4. Cada frase tiene al menos dos versiones al azar (031, D17).
5. Si PANDA03 y PANDA04 están vigentes a la vez, un teléfono puede activar las dos; se usa primero
   la que activó antes (RN-16). Sin cambios.

**Reglas nuevas.**

- **RN-11a.** Si toca saludar (031: sin mensajes del bot en las últimas horas), la respuesta al
  código empieza con el saludo de la hora ("¡Hola! Buenas tardes."). Vale también para
  `promo_no_encontrada`. Si el mensaje traía además el pedido, ese saludo es el único: la respuesta
  del pedido ya no saluda otra vez ni se le pide a la IA que salude.
- **RN-14a.** Si el mensaje traía solo el código y no hay pedido a medias, después del aviso el bot
  invita a pedir con `promo_invitar` (en lugar de `en_que_ayudo`). Con pedido a medias o con el
  resumen en pantalla sigue RN-14.

**Mensajes (sustituyen los ejemplos de §7).**

| Clave | Texto (primera versión) |
|---|---|
| `promo_activada` | "¡Con gusto te atendemos! 😊 Tu código PANDA03 ya quedó activado: tienes 3 envíos gratis 🎁" |
| `promo_ya_activada` | "¡Con gusto te atendemos! 😊 Tu código PANDA03 sigue activo. Te quedan 2 envíos gratis 🎁" |
| `promo_agotada_cliente` | "Ya usaste tus 3 envíos gratis de PANDA03, ¡gracias por aprovecharlos! 😊 Con gusto te seguimos atendiendo a precio normal." |
| `promo_terminada` | "La promoción PANDA03 ya terminó, pero con gusto te atendemos y te llevamos tu envío a su precio normal 😊" |
| `promo_no_encontrada` | "¡Con gusto te ayudo! 😊 No encontré ese código. ¿Me lo escribes de nuevo?" |
| `promo_invitar` (nueva) | "¿Deseas hacer un envío? Cuéntame qué te llevamos y a dónde 🏍️" |

`promo_activada` ya no repite "Te quedan 3": al activar, los que quedan son los que da el código.

**Ejemplo completo.** El cliente escribe solo "Panda03" a las 4 de la tarde, por primera vez:

> ¡Hola! Buenas tardes. ¡Con gusto te atendemos! 😊 Tu código PANDA03 ya quedó activado: tienes 3
> envíos gratis 🎁 ¿Deseas hacer un envío? Cuéntame qué te llevamos y a dónde 🏍️

Con el pedido en el mismo mensaje ("Panda03, mando un pastel a…"), el aviso va arriba y sigue el
pedido de siempre (RN-13).

**Archivos.** `FrasesBot` (frases de §7 y `promo_invitar`); `ConversacionWhatsappService`
(`conSaludo()`, saludo único en el flujo con código, `soloCodigo()` con `promo_invitar`).
Pruebas: los 7 casos de promociones de `WhatsappAsistenteTest.php`, con la hora fija a las 16:00.

**Para que PANDA03 funcione:** habilitar promociones en la flotilla desde el central y crear
PANDA03 en el Panel → Promociones (3 envíos por cliente, tope y fechas).

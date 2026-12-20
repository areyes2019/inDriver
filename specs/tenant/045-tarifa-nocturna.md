# SPEC-045 — Tarifa nocturna

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-045 |
| Módulo | Configuración / Tarifas |
| Versión | 1.1 |
| Estado | Aprobada el 2026-12-15 (16 asunciones, 5 adiciones técnicas y la decisión del cargo extra). Implementada el 2026-12-15 (ver §13); sin desplegar. Versión 1.1 aprobada el 2026-12-17 (RN-17 bis: el Panel cotiza con la ruta medida por el servidor). Nota del 2026-12-20: programados solo hoy o mañana, de 15 en 15 (spec 006 versión 2026-12-20); sin cambio de reglas aquí |
| Depende de | SPEC tenant/006 (fórmula del total, redondeo y máquina de estados), SPEC tenant/015 (tarifas del tenant), SPEC tenant/022 (cargo extra por cambio de destino), SPEC tenant/030 (comisiones), SPEC tenant/031 (pedidos por WhatsApp), SPEC tenant/035 (app de clientes), SPEC tenant/044 (promociones) |
| Modifica | SPEC tenant/015 (sección "Cambios por la spec 045"), SPEC tenant/006 (sección "Cambios por la spec 045"), SPEC tenant/031 → 1.6, SPEC tenant/035 → 1.7 |
| Reemplaza | — |

---

> **Nombres:** las claves, columnas, clases y rutas nuevas son propuestas y pueden cambiar al
> programarlas.

> **Producción:** nada de esta spec se despliega sin autorización expresa del dueño. Sale apagada en
> todas las flotillas: mientras el dueño de cada una no la encienda, todo se cobra como hoy.

## 1. Historia de usuario

Como dueño de flotilla quiero configurar una tarifa nocturna, para cobrar más los envíos que se piden
de noche.

**Ejemplo.** De día cobro banderazo $35 con 3 km incluidos y $8 por kilómetro adicional. Enciendo la
tarifa nocturna de 22:00 a 06:00 con banderazo $45 y $10 por kilómetro adicional. Un envío de 5 km
pedido a las 23:15 cuesta 45 + (5 − 3) × 10 = $65. El mismo envío a las 14:00 cuesta 35 + 2 × 8 =
$51, que se redondea a $50.

## 2. Objetivo

- Que cada flotilla pueda cobrar distinto de noche sin tocar su tarifa de día.
- Que el precio salga igual en el Panel, en WhatsApp y en la app de clientes, porque lo calcula
  siempre el servidor con la hora del centro de México.
- Que quede registrado qué envíos se cobraron con tarifa nocturna.

## 3. Alcance

**Incluye**

- Configuración de la tarifa nocturna en la pantalla de Configuración (solo `AdminCliente`).
- Cálculo del precio con tarifa nocturna en el Panel, en el bot de WhatsApp y en la app de clientes.
- Marca "nocturna" en cada envío y etiqueta en la lista y el detalle del Panel.
- Aviso "Incluye tarifa nocturna" al cliente en la cotización de WhatsApp y de la app.
- Respeto del precio cotizado durante 5 minutos al cambiar de horario.
- Cargo extra por cambio de destino (spec 022) con el precio por kilómetro del horario del envío.

**No incluye**

- Horarios distintos por día de la semana, días festivos o más de dos horarios.
- Tarifa nocturna como recargo en pesos o en porcentaje (es una tarifa propia, D-01).
- Cambios en la app del repartidor: ya muestra el importe que le toca cobrar, sea cual sea.
- Cambios en los tutoriales ni en la página de inicio de motopanda.mx.
- Recalcular el precio al **editar** un envío desde el Panel; esta spec solo cubre la creación.

## 4. Decisiones

| ID | Decisión |
|---|---|
| D-01 | La tarifa nocturna es una tarifa completa: su propio banderazo y su propio precio por kilómetro adicional. Los kilómetros incluidos en el banderazo son los de día (asunción 6) |
| D-02 | Un solo horario, igual todos los días, con hora de inicio y de fin. Puede cruzar la medianoche (asunciones 3 y 4) |
| D-03 | Manda la hora del centro de México (`app.timezone_operacion`), nunca la del teléfono o la computadora de quien pide (asunción 5) |
| D-04 | Decide la hora en que se pide el envío. En un programado decide `hora_desde` (asunción 8) |
| D-05 | Cada envío guarda si se cobró con tarifa nocturna (adición 1) |
| D-06 | En el Panel, el precio lo calcula el servidor, no el navegador (adición 3) |
| D-07 | Un precio cotizado en WhatsApp o en la app se respeta 5 minutos aunque cambie el horario. Pasado ese tiempo se vuelve a cotizar (adición 4) |
| D-08 | La tarifa de regreso y el cargo extra por cambio de destino usan el horario que tuvo el envío, no el del momento del regreso o del cambio (asunción 13 y decisión del cargo extra) |
| D-09 | Encendida, no se guarda incompleta; apagada, sus campos se conservan para volver a encenderla (adición 2) |

## 5. Configuración

En la pantalla de Configuración (spec 015), dentro del bloque de Tarifas, se agrega **Tarifa
nocturna**:

| Campo | Tipo | Regla |
|---|---|---|
| Encendida | Interruptor | Apagada por defecto |
| Desde | Hora (HH:MM) | Obligatoria si está encendida |
| Hasta | Hora (HH:MM) | Obligatoria si está encendida; distinta de "Desde" |
| Banderazo nocturno | Pesos, con centavos | Obligatorio si está encendida; mínimo 0 |
| Kilómetro adicional nocturno | Pesos, con centavos | Obligatorio si está encendida; mínimo 0 |

Debajo de los campos se lee una frase de ayuda: "Se cobra de 22:00 a 06:00, todos los días. Los
kilómetros incluidos son los mismos que de día."

### `configuraciones_tenant` (claves nuevas)

| Clave | Valor |
|---|---|
| `tarifa_nocturna_activa` | `'1'` o `'0'` |
| `tarifa_nocturna_desde` | `'HH:MM'` |
| `tarifa_nocturna_hasta` | `'HH:MM'` |
| `tarifa_nocturna_banderazo` | decimal como texto |
| `tarifa_nocturna_km_adicional` | decimal como texto |

`GET /configuracion` devuelve las cinco. `PUT /configuracion` las guarda solo con `AdminCliente`; el
`Despachador` las lee pero no las cambia (asunción 1).

## 6. Reglas de negocio

### Horario

- **RN-01.** Un momento está en horario nocturno si la tarifa está encendida y su hora (en
  `app.timezone_operacion`) cumple:
  - si `desde < hasta` (por ejemplo, 00:00 a 06:00): `desde ≤ hora < hasta`;
  - si `desde > hasta` (cruza la medianoche, por ejemplo, 22:00 a 06:00): `hora ≥ desde` **o**
    `hora < hasta`.
  La hora de inicio cuenta como noche y la de fin ya cuenta como día: con 22:00 a 06:00, las 22:00
  son noche y las 06:00 son día.
- **RN-02.** El momento que se evalúa es:
  - "Lo antes posible": la hora en que se cotiza.
  - Programado: `fecha_servicio` + `hora_desde`. Si la ventana cruza el cambio de horario, no
    importa: decide el inicio.
  - *Nota del 2026-12-20 (spec 006 versión 2026-12-20):* ahora la hora se elige de una lista de Hoy o
    Mañana, de 15 en 15. Cambiar el día o la hora borra el cálculo del Panel y la cotización de la
    app, y en WhatsApp olvida el precio si cambia de día a noche (RN-13): el precio siempre se vuelve a
    calcular con la hora nueva.

### Cálculo

- **RN-03.** La fórmula y el redondeo son los de la spec 006, con la tarifa que toque:

  ```
  de día:   banderazo          + max(0, km − km_incluidos) × km_adicional
  de noche: banderazo_nocturno + max(0, km − km_incluidos) × km_adicional_nocturno
  importe_envio = redondearTarifa(total)   // múltiplo de $5, mínimo $5
  ```

- **RN-04.** La tarifa nocturna solo se usa si está encendida **y** completa. Si por algún motivo le
  falta un dato (por ejemplo, alguien lo borró de la base de datos), se cobra la de día, como si
  estuviera apagada. El bloqueo de la spec 006 (sin las tres tarifas de día no se crean envíos) no
  cambia.
- **RN-05.** Una vez cotizado, el precio no cambia aunque el viaje empiece o termine en otro horario
  (asunción 9).
- **RN-06.** Cambiar la tarifa nocturna solo afecta a los envíos que se cotizan después. Los envíos
  ya creados conservan su `importe_envio` (asunción 16).

### Marca en el envío

- **RN-07.** `pedidos.tarifa_nocturna` (booleano, `false` por defecto) se guarda al crear el envío en
  cualquier canal y no cambia después. Los envíos de antes de esta spec quedan en `false`.

### Lo que depende del importe

- **RN-08.** Tarifa de regreso (comprador que no paga un contra entrega): sigue siendo el porcentaje
  de `importe_envio` de hoy (`PedidoEstadoService::PORCENTAJE_TARIFA_REGRESO`). Como ese importe ya
  es el nocturno, no se programa nada (asunción 13).
- **RN-09.** Cargo extra por cambio de destino (spec 022): usa el kilómetro adicional nocturno si
  `pedidos.tarifa_nocturna = true` y el de día si no, sin importar la hora del cambio (D-08). Toma
  el valor configurado en el momento del cambio.
- **RN-10.** Promociones (spec 044): el envío gratis sigue siendo gratis de noche. `importe_envio`
  guarda el precio nocturno normal, así que lo que el dueño le paga al repartidor por ese envío es
  el precio nocturno (asunción 14).
- **RN-11.** Comisión del repartidor (spec 030): con modalidad Comisión se calcula como hoy sobre
  `importe_envio`, así que de noche gana proporcionalmente más. Con modalidad Prepago el costo por
  viaje no cambia (asunción 15).

### Precio respetado al cambiar de horario

- **RN-12.** En WhatsApp y en la app de clientes, al confirmar:
  - si pasaron **5 minutos o menos** desde la cotización, se respeta el precio cotizado aunque ya
    sea otro horario;
  - si pasaron **más de 5 minutos** y el horario (día o noche) que toca ahora es distinto al que
    se cotizó, se vuelve a cotizar, se le muestra al cliente el precio nuevo y se le pide confirmar
    otra vez;
  - si pasaron más de 5 minutos pero el horario es el mismo, se respeta el precio (salvo las reglas
    de vencimiento que cada canal ya tiene).
- **RN-13.** En un programado el horario depende de `hora_desde`, que no cambia con el paso del
  tiempo; RN-12 solo cambia algo si el cliente corrigió la hora.
- **RN-14.** En el Panel no aplica: el servidor calcula con la hora en que se guarda (RN-17).

### Lo que ve el cliente

- **RN-15.** Si la cotización es nocturna, el resumen de WhatsApp y el paso de confirmación de la
  app agregan la línea **"Incluye tarifa nocturna"** junto al precio. Con promoción de envío gratis
  se muestra igual, debajo del precio tachado.

### Lo que ve la flotilla

- **RN-16.** En el Panel, los envíos con `tarifa_nocturna = true` llevan la etiqueta **Nocturna** en
  la lista de envíos y en el detalle del envío (asunción 12).

### El Panel calcula en el servidor

- **RN-17.** Al capturar un envío, el Panel ya no arma el precio con las tarifas que leyó: le pide al
  servidor el precio para la distancia que midió y el momento del envío ("lo antes posible" o la
  fecha y hora programadas). El servidor devuelve importe y si es nocturna. Al guardar, el Panel
  manda también la distancia; el servidor recalcula, y si su importe no coincide con el que mostró
  el Panel (por ejemplo, cambió el horario mientras se capturaba), responde `422` con el precio
  nuevo y el Panel lo muestra para que el despachador guarde otra vez.
- **RN-17 bis.** *(Versión 1.1, 2026-12-17)* Reemplaza a RN-17. Con la ventana "Nuevo envío" (spec
  006, versión 2026-12-17) el Panel ya no mide la distancia: manda las dos ubicaciones y el horario a
  `POST /pedidos/calcular`, y el servidor mide la ruta por calles, valida la zona y aplica la tarifa
  del momento (de día o nocturna), igual que WhatsApp y la app. El precio viaja en un **sello** del
  Panel que vence a los 10 minutos, y se respeta 5 minutos aunque cambie el horario de tarifa (como
  RN-12): pasado ese tiempo, si cambió, `POST /pedidos` responde `422` con el precio nuevo. Así un
  mismo envío cuesta igual en los tres canales. `POST /pedidos/cotizar` se retira, y `POST /pedidos`
  sin sello ya no se acepta (la pestaña vieja recibe "Actualiza la página").

## 7. Modelo de datos

### `pedidos` (columna nueva)

| Columna | Tipo | Nota |
|---|---|---|
| `tarifa_nocturna` | `boolean`, default `false` | RN-07 |

### `whatsapp_solicitudes` (columnas nuevas)

| Columna | Tipo | Nota |
|---|---|---|
| `cotizado_en` | `timestamp`, nulable | Cuándo se calculó `importe_envio`. Se borra junto con el importe |
| `tarifa_nocturna` | `boolean`, default `false` | Horario con el que se cotizó |

### Sello de la app de clientes (spec 035, RN-23)

Agrega `cotizado_en` (timestamp) y `tarifa_nocturna` (booleano). La vigencia del sello sigue en 10
minutos; los 5 minutos de RN-12 se evalúan con `cotizado_en`.

## 8. Backend (Laravel)

- **`ConfiguracionTenant`:** las cinco constantes nuevas de §5.
- **`TarifaService`:**
  - `vigentes(?CarbonInterface $momento = null)` devuelve las tarifas que tocan en ese momento
    (ahora, si no se pasa) y una llave `nocturna: bool`. Sigue devolviendo `null` si faltan las
    tres tarifas de día.
  - `esNocturno(CarbonInterface $momento): bool` aplica RN-01 en `app.timezone_operacion`.
  - `kmAdicional(bool $nocturna): float` para el cargo extra (RN-09).
  - `importe()` y `redondear()` no cambian.
- **`CotizacionPedidoService::cotizar()`:** recibe el momento del envío (RN-02) y lo pasa a
  `vigentes()`. `ResultadoCotizacion` agrega `nocturna`.
- **`ConfiguracionController`:** valida y guarda las claves nuevas con las reglas de §5 (D-09).
  Mensajes: "Falta la hora de inicio", "Falta la hora de fin", "Falta el banderazo nocturno",
  "Falta el kilómetro adicional nocturno", "La hora de inicio y la de fin no pueden ser iguales".
- **Ruta nueva del Panel:** `POST /pedidos/cotizar` (`Despachador`, `AdminCliente`) con
  `distancia_km`, `lo_antes_posible`, `fecha_servicio` y `hora_desde`. Devuelve `importe_envio` y
  `tarifa_nocturna`.
- *(Versión 1.1)* `POST /pedidos/cotizar` se retira y lo reemplaza `POST /pedidos/calcular` (RN-17
  bis; detalle en spec 006, versión 2026-12-17).
- **`PedidoController@store`:** *(versión 1.1: exige el sello del cálculo en lugar de
  `distancia_km`; RN-17 bis)* exige `distancia_km`, recalcula con `TarifaService` (RN-17), guarda
  `tarifa_nocturna` y responde `422` con `importe_envio` nuevo si no coincide.
- **`CreacionPedidoService::crear()`:** acepta y guarda `tarifa_nocturna`.
- **`ConversacionWhatsappService`:** `cotizar()` guarda `cotizado_en` y `tarifa_nocturna`;
  `confirmar()` aplica RN-12 antes de crear el pedido; el resumen agrega la línea de RN-15 (frase en
  `FrasesBot`).
- **`CotizacionApp` y `SelloCotizacion`:** sellan `cotizado_en` y `tarifa_nocturna` y aplican RN-12
  al confirmar con el mismo camino de RN-24 de la spec 035 (precio distinto → la app lo muestra y
  pide confirmar).
- **`CambioEnvioService`:** usa `TarifaService::kmAdicional($pedido->tarifa_nocturna)` (RN-09).
- **`PedidoResource`** (Panel): expone `tarifa_nocturna`.
- **`SembrarPedidos`:** sigue funcionando con la firma nueva de `vigentes()`.

## 9. Frontend (Vue 3)

- **`ConfiguracionView.vue`:** bloque "Tarifa nocturna" de §5, con interruptor; los campos se
  muestran solo con el interruptor encendido y se marcan en rojo con el mensaje del servidor.
- **`NuevaEntregaPanel.vue`:** `totalViaje` deja de calcularse en el navegador; llama a
  `POST /pedidos/cotizar` cuando cambian la distancia, "lo antes posible", la fecha o la hora, y
  manda `distancia_km` al guardar. Si el guardado responde `422` con un precio nuevo, lo muestra y
  deja guardar otra vez. `redondearTarifa()` se queda para las pruebas que ya existen.
  *(Versión 1.1)* `NuevaEntregaPanel.vue` se retira: la ventana "Nuevo envío" calcula con
  `POST /pedidos/calcular` al pulsar "Calcular envío" (RN-17 bis).
- **Lista de envíos y `DetalleEnvioPanel.vue`:** etiqueta "Nocturna" (RN-16).
- **App de clientes, `PasoConfirmacion.vue`:** línea "Incluye tarifa nocturna" (RN-15).

## 10. Pruebas automáticas

1. Tarifa apagada: el precio es el de día a cualquier hora.
2. Con 22:00 a 06:00: 21:59 día, 22:00 noche, 02:00 noche, 05:59 noche, 06:00 día.
3. Sin cruzar la medianoche (00:00 a 06:00): 23:59 día, 00:00 noche, 06:00 día.
4. Programado: pedido a las 14:00 para las 23:00 cobra noche; pedido a las 23:00 para mañana a las
   10:00 cobra día.
5. Configuración: encendida sin algún campo → `422` con su mensaje; inicio igual a fin → `422`;
   apagada con campos vacíos → se guarda; apagar conserva los valores.
6. Despachador no puede cambiar la tarifa nocturna (`403`).
7. Encendida pero incompleta en la base de datos → cobra la de día (RN-04).
8. El envío guarda `tarifa_nocturna` en Panel, WhatsApp y app.
9. Panel: `store` con importe que no coincide → `422` con el precio nuevo.
10. WhatsApp: cotiza 21:58, confirma 22:02 → precio de día; cotiza 21:58, confirma 22:04 → precio
    nuevo y vuelve a pedir confirmación.
11. App: igual que la 10, con el sello.
12. Cargo extra de un envío nocturno usa el kilómetro adicional nocturno aunque el cambio sea de día.
13. Tarifa de regreso de un envío nocturno = porcentaje del importe nocturno.
14. Envío nocturno con promoción: el cliente paga $0 e `importe_envio` guarda el precio nocturno.

## 11. Criterios de aceptación

- Con la tarifa apagada, ningún precio cambia en ningún canal.
- Encendida, un mismo envío cuesta lo mismo en el Panel, en WhatsApp y en la app a la misma hora.
  *(Versión 1.1)* Ahora también con la misma distancia: los tres la mide el servidor.
- El Panel muestra la etiqueta "Nocturna" solo en los envíos cobrados con esa tarifa.
- El cliente ve "Incluye tarifa nocturna" en WhatsApp y en la app cuando aplica.
- Un cliente que confirma dentro de 5 minutos paga lo que vio.
- Las 14 pruebas de §10 pasan.

## 12. Asunciones aprobadas (registro)

1. Solo el dueño la configura, en Configuración, junto a las tarifas de hoy. El despachador la ve
   pero no la cambia.
2. Cada flotilla tiene la suya; viene apagada y, apagada, todo se cobra como hoy.
3. Hora de inicio y de fin; puede cruzar la medianoche.
4. El mismo horario todos los días.
5. Hora del centro de México.
6. Banderazo y kilómetro adicional propios; los kilómetros incluidos son los de día.
7. Redondeo a múltiplos de $5.
8. Decide la hora en que se pide; en un programado, la hora programada.
9. Una vez cotizado, el precio no cambia.
10. Se aplica en Panel, WhatsApp y app de clientes.
11. El cliente ve "Incluye tarifa nocturna" en la cotización.
12. Etiqueta en la lista y el detalle del Panel.
13. La tarifa de regreso usa la tarifa que tuvo el envío.
14. Un envío gratis por promoción sigue gratis de noche.
15. La comisión se calcula como hoy sobre el importe.
16. Cambiar la tarifa solo afecta a envíos nuevos.

**Adiciones técnicas aprobadas:** 1) marca en el envío; 2) no guardar incompleta; 3) el servidor
decide la hora y el precio del Panel; 4) precio respetado 5 minutos; 5) pruebas automáticas.

**Decisión adicional:** el cargo extra por cambio de destino usa el kilómetro adicional del horario
que tuvo el envío.

## 13. Cómo quedó (2026-12-15)

- **Servidor.** `TarifaService::vigentes($momento)` devuelve la llave `nocturna`; `esNocturno()`,
  `kmAdicional()` y `hayQueRecotizar()` aplican RN-01, RN-09 y RN-12. La constante
  `TarifaService::MINUTOS_PRECIO_RESPETADO = 5` la usan WhatsApp y la app.
- **Migración** `2026_12_17_100000_add_tarifa_nocturna_to_pedidos_y_whatsapp_solicitudes` (tenant).
- **Configuración.** `PUT /configuracion` solo toca la tarifa nocturna si la petición trae
  `tarifa_nocturna_activa`; un campo vacío no borra lo guardado.
- **Panel.** `POST /pedidos/cotizar` va en el bucket de lectura del Panel (`tenant-panel-lectura`)
  porque se repite con cada cambio de distancia u horario. Si `POST /pedidos` llega **sin**
  `distancia_km` (una pestaña abierta desde antes del despliegue), se respeta el importe que mandó,
  como antes, y solo se marca el horario. Así no se bloquea a un despachador con la página vieja.
- **WhatsApp.** Además de RN-80, si el cliente cambia la hora de un programado y la nueva cae en el
  otro horario, el precio se borra y el resumen lo vuelve a calcular. Frases `incluye_tarifa_nocturna`
  y `precio_cambio_horario` en `FrasesBot`.
- **App de clientes.** Un sello de antes del despliegue (sin `nocturna` ni `cotizado`) cuenta como de
  día y cotizado al abrirse su vigencia. Pasados los 5 minutos con cambio de horario, la confirmación
  responde `409 SELLO_VENCIDO` con la cotización nueva, igual que un sello vencido.
- **Pruebas** (las 14 de §10): `tests/Feature/Tenant/TarifaNocturnaTest.php`,
  `ConfiguracionTest.php` y `PedidoTest.php` (bloques "spec tenant/045"),
  `tests/Feature/WhatsappAsistenteTest.php` (bloque "spec tenant/045") y
  `tests/Feature/Cliente/ClientePedidosTest.php` (bloque "spec tenant/045").

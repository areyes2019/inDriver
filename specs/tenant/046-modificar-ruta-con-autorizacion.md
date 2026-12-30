# SPEC-046 — Modificar la ruta de un envío con autorización del cliente

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-046 |
| Módulo | Logística / Incidencias |
| Versión | 1.0 |
| Estado | Aprobada el 2026-12-16: 24 asunciones (las 10 y 12 ajustadas por P-01), 10 adiciones técnicas, la decisión sobre editar el envío y las preguntas P-01 (a–g) y P-02. Sin programar |
| Prioridad | Urgente |
| Depende de | SPEC tenant/006 (máquina de estados, modalidades de pago, total y redondeo), 015 (tarifas), 018 (tiempo real), 021 (posición del repartidor), 022 ("ya lo vi" y aviso en rojo), 030 (comisiones), 031 (WhatsApp), 032 (menú lateral), 036 (app única), 041 (Smart Driver y mapa integrado), 043 (seguimiento por enlace), 044 (promociones), 045 (tarifa nocturna) |
| Modifica | SPEC tenant/022 (su cambio de destino queda reemplazado, ver la nota al inicio de la 022), SPEC tenant/006 (la edición del envío ya no cambia direcciones ni precio, RN-63) |
| Reemplaza | SPEC tenant/022: RN-10 a RN-16 y los endpoints `relocation/quote` y `dropoff` |

---

> **Nombres:** las tablas, columnas, clases, rutas y eventos nuevos son propuestas y pueden cambiar al
> programarlos, siguiendo las convenciones del proyecto.

> **Producción:** nada de esta spec se despliega sin autorización expresa del dueño. Sale apagada en
> todas las flotillas (RN-65).

> **Dinero:** Moto Panda solo administra la logística, las tarifas y el **registro** de los acuerdos.
> No recibe, retiene ni distribuye dinero del servicio. Toda liquidación ocurre en efectivo o por
> fuera, entre las partes. Esta spec no agrega pasarelas, datos bancarios, comprobantes, monederos,
> saldos electrónicos ni movimientos de dinero, y no modifica los módulos de comisiones (spec 023/030)
> ni de prepago.

## 1. Historia de usuario

Como despachador quiero cambiar la recogida o la entrega de un envío que ya está en marcha, sin
cancelarlo ni crear otro, y que el cliente autorice el cambio y el precio nuevo por WhatsApp antes de
que entre en vigor.

**Ejemplo.** Tarifa: $45 con 3 km incluidos y $5 por km adicional. Envío de 6 km = $60, "Receptor paga
el envío". Con el paquete ya recogido, el cliente pide otra entrega. Por calle, de la recogida a donde
va el repartidor hay 4 km y de ahí al destino nuevo 5 km: 9 km = $75, adicional +$15. Como el que paga
es el receptor, al solicitante le llega un WhatsApp con tres botones: **Paga el receptor**, **Pago
por acuerdo** y **Rechazar cambio**. Elige "Paga el receptor"; el receptor recibe su WhatsApp, toca
"Acepto pagar" y la app del repartidor muestra "Cambio de ruta autorizado" con el destino nuevo y
"Cobrar al entregar: $75".

(Los números son ilustrativos: siempre se usa la tarifa real de la flotilla.)

## 2. Objetivo

- Cambiar la recogida o la entrega de un envío activo sin cancelarlo, sin reasignarlo y sin gastar
  otro crédito de Moto Panda.
- Que ningún cambio entre en vigor sin el "sí" explícito del cliente, aunque el precio no cambie.
- Que el precio lo calcule siempre el servidor, por calle, sin cobrar vueltas ni desvíos, y que
  **nunca baje**.
- Que nadie pague una diferencia sin haberla aceptado, y que el repartidor no salga perdiendo.
- Que el repartidor, el Panel y la página de seguimiento se enteren solos, sin recargar.

## 3. Alcance

**Incluye**

- Cambiar la **recogida** mientras el repartidor no confirme "Recogí el paquete", y la **entrega** en
  cualquier estado activo menos En regreso.
- Botón **Modificar ruta** en la ficha del envío y en un menú nuevo al tocar la gotita de la moto.
- Pantalla de modificación con mapa, rutas, distancias, precio y motivo obligatorio.
- Autorización por WhatsApp con botones; cuando sube el precio y alguien ya pagó o paga el receptor,
  elección de quién cubre el adicional (**Paga el receptor** o **Pago por acuerdo**).
- Aceptación del receptor por WhatsApp.
- Confirmación del acuerdo de pago por el despachador.
- Sección **Pendientes por cambios de ruta** en el Panel (cobros de acuerdos y ajustes a favor de
  repartidores) y consulta de sus ajustes en la app del repartidor.
- Bloqueo temporal del botón que cerraría el punto que se quiere cambiar.
- Avisos al repartidor (tiempo real, push y revisión al volver), "Actualizar navegación" y "ya lo vi".
- Página de seguimiento y confirmación por WhatsApp al cliente.
- Historial de modificaciones en la ficha del envío.
- Interruptor por flotilla y versión mínima de la app (1.7.0, vc 11).
- Cierre de las puertas viejas de la 022 y de los cambios de dirección y precio por la edición del
  envío.

**No incluye**

- **Paradas intermedias ni destinos adicionales.** El envío sigue con una sola recogida y una sola
  entrega (D-01). Irán en otra spec.
- **Bajar el precio, devoluciones o descuentos** por un cambio de ruta (D-13).
- Modificar envíos En regreso, Entregados, Devueltos, Cancelados o en Incidencia.
- Que el repartidor o el modo automático pidan modificaciones.
- Cobros en línea, transferencias, datos bancarios o comprobantes.
- Cargos por tiempo o minutos de espera.
- Autorizar desde la app de clientes (solo WhatsApp).
- Pantalla para el interruptor: en esta versión se enciende en la base a petición del dueño.

## 4. Decisiones

| ID | Decisión | Origen |
|---|---|---|
| D-01 | Sin paradas intermedias ni destinos adicionales en esta versión | Asunción 2 |
| D-02 | Candado sobre el envío (`lockForUpdate`) más número de versión de la ruta (RN-41) | Adición 1 |
| D-03 | Una sola solicitud pendiente por envío, garantizada por la base de datos; el Panel abre la pendiente y deja retirarla | Adición 2 |
| D-04 | Vencimiento con triple seguro: despertador en cola, revisión cada minuto y revisión de la hora al tocar el botón bloqueado | Adición 3 |
| D-05 | Plantillas de utilidad con pocas variables y botones con el identificador de la solicitud; mensaje con botones gratis si la ventana de 24 h está abierta | Adición 4 |
| D-06 | 5 minutos desde "entregado", tope de 10 desde la creación, cierre inmediato si WhatsApp dice "falló"; todo el proceso (cliente, receptor, acuerdo) cabe en ese plazo | Adición 5, P-01 |
| D-07 | Tres capas para el repartidor (tiempo real, push y revisión al volver). Push en: cambio autorizado, espera instrucciones, ajuste creado y ajuste saldado | Adición 6, P-01d |
| D-08 | Kilómetros por calle con Google solo al apretar "Recalcular ruta"; GPS solo para la posición; nunca línea recta para cobrar | Adición 7, P-01g |
| D-09 | El tramo modificado vuelve a tener 3 rutas del mapa integrado; el tope de 50 al día no cambia | Adición 8 |
| D-10 | App 1.7.0 (vc 11) junto con "Lleva: …"; con versiones viejas el botón sale apagado | Adición 9 |
| D-11 | Cerrar las puertas de reubicación de la 022 y quitar su código, sin borrar columnas ni tablas | Adición 10 |
| D-12 | Editar el envío (`PUT /pedidos/{pedido}`) ya no acepta cambios de dirección ni de precio en ningún estado | Decisión del 2026-12-15 |
| D-13 | La tarifa **nunca disminuye**: la última autorizada es el mínimo garantizado; sin devoluciones ni descuentos en este flujo | P-01f |
| D-14 | Si sube el precio y alguien ya pagó o paga el receptor: el cliente elige **Paga el receptor** (el receptor acepta por WhatsApp) o **Pago por acuerdo** (el despachador confirma), o rechaza | P-01, P-01a, P-01b, P-02 |
| D-15 | "Pago por acuerdo" crea un **cobro pendiente al cliente** y un **ajuste a favor del repartidor** al momento; la flotilla asume el riesgo de cobro | P-01d, P-01e |
| D-16 | Tramos consolidados: en cambios sucesivos se conserva lo ya consolidado y solo se consolida al aplicar | P-01g |

## 5. Qué se puede cambiar en cada estado

| Estado del envío | Recogida | Entrega | Notas |
|---|---|---|---|
| `PENDIENTE`, `PUBLICADO` | Sí | Sí | Sin repartidor; igual se pide autorización |
| `TOMADO`, `ARRIBADO` | Sí | Sí | El paquete todavía no se recoge |
| `EN_CAMINO`, `ARRIBADO_A_ENTREGA` | No (ya se recogió) | Sí | |
| `EN_REGRESO` | No | No | |
| `ENTREGADO`, `DEVUELTO`, `CANCELADO`, `INCIDENCIA` | No | No | Estados finales |

No se agregan estados a la máquina del envío (spec 006). La solicitud tiene su propia máquina (§7.2).

## 6. Reglas de negocio

### 6.1 Quién pide y quién autoriza

- **RN-01:** Solo `despachador` y `admin_cliente` del tenant crean, recalculan o retiran solicitudes y
  confirman acuerdos. El repartidor y el modo automático (spec 034) no.
- **RN-02 — Tres personas distintas** (decisión del 2026-12-16):
  - **Cliente registrado:** el registro de `clientes` ligado al envío (`id_cliente`), si lo hay.
  - **Solicitante:** quien contrata el servicio y **autoriza** los cambios de ruta. En esta spec se le
    llama "el cliente" en los mensajes.
  - **Receptor:** quien recibe el paquete. Ojo: sus datos viven en `pedidos.nombre_solicitante` y
    `pedidos.telefono_solicitante` desde la spec 006 (031 RN-11, 043). Esos campos **no** cambian de
    significado ni se tocan.
- **RN-03 — WhatsApp del solicitante:** con cliente registrado, el teléfono de ese cliente; si no hay
  cliente o no tiene teléfono, `pedidos.telefono_contratante` (§8.2). Nunca se usa el del receptor como
  sustituto. Se comparan siempre normalizados a 10 dígitos (`TelefonoMexicano::diezDigitos()`).
- **RN-04 — Capturarlo cuando falta:**
  - Al crear un envío en el Panel con cliente "Ninguno" se piden **Nombre del solicitante** y
    **WhatsApp del solicitante**, los dos opcionales (`nombre_contratante`, `telefono_contratante`).
  - Si al modificar no hay WhatsApp del solicitante, la pantalla de modificación lo pide (obligatorio
    para solicitar) y lo guarda en el envío para la próxima vez. No crea un cliente registrado.
  - Los envíos de antes, sin estos datos, siguen funcionando igual.

### 6.2 Una solicitud a la vez

- **RN-05:** Solo puede haber **una** solicitud `pendiente` por envío. Lo garantiza la base de datos
  (columna única `id_pedido_pendiente`, §8.1); el Panel solo lo refleja.
- **RN-06:** Si ya hay una pendiente, **Modificar ruta** abre esa solicitud con su paso, su contador,
  quién la pidió y el botón **Retirar solicitud**.
- **RN-07:** No hay límite de modificaciones en total por envío.

### 6.3 Distancia: siempre por calle, con tramos consolidados

- **RN-08:** Todo kilómetro que se cobra se mide **por calle** con `RutaService::distanciaPorCalleKm()`.
  El GPS solo da la **posición actual** del repartidor; nunca se usan los km del GPS
  (`distancia_recorrida_km`), para no cobrar vueltas, equivocaciones ni desvíos.
- **RN-09:** Si Google no devuelve ruta, no se usa línea recta: el Panel muestra "No se pudo calcular la
  ruta, intenta de nuevo en un momento" y no deja solicitar autorización.
- **RN-10:** Se le pregunta a Google solo al apretar **Recalcular ruta**. Mover un punto después de
  recalcular apaga "Solicitar autorización" hasta volver a recalcular.
- **RN-11:** La posición del repartidor es la última de `conductor_estado` (spec 021). Si tiene más de
  **3 minutos**, el Panel avisa "La ubicación del repartidor no es reciente" y no deja solicitar.
- **RN-12 — Antes de recoger** (`PENDIENTE` a `ARRIBADO`): distancia nueva = recogida (nueva o la de
  siempre) → entrega (nueva o la de siempre). Lo que el repartidor maneja para llegar a la recogida
  nunca se cobra. No se consolida nada.
- **RN-13 — Con el paquete encima** (`EN_CAMINO`, `ARRIBADO_A_ENTREGA`), con P = posición actual:
  - **Tramo consolidado nuevo** = consolidado vigente + calle(último punto consolidado → P). Si no hay
    nada consolidado, el último punto es la **recogida** y el consolidado vigente es 0.
  - **Distancia nueva** = tramo consolidado nuevo + calle(P → entrega nueva).

  En el primer cambio queda: calle(recogida → P) + calle(P → entrega nueva). En los siguientes no se
  vuelve a medir desde la recogida ni se cuentan dos veces los km ya consolidados (D-16).
- **RN-14:** El tramo se **consolida solo al aplicar** la modificación: se guardan
  `pedidos.km_consolidados` y `pedidos.punto_consolidado` (P). Una solicitud rechazada, vencida o
  cancelada no consolida nada.
- **RN-15 — Distancia vigente:** la del último cambio aplicado (`pedidos.distancia_ruta_km`). Si nunca se
  ha modificado, se mide por calle la recogida → entrega originales.

### 6.4 Precio: nunca baja

- **RN-16:** Se usa la tarifa **actual** de la flotilla (banderazo, km incluidos, km adicional) con el
  horario de día o noche que tuvo el envío (`pedidos.tarifa_nocturna`, spec 045 RN-09) y el redondeo a
  múltiplos de $5 (`TarifaService::importe()`).
- **RN-17 — Adicional** = máx(0, fórmula(distancia nueva) − fórmula(distancia vigente)). **Precio nuevo** =
  `importe_envio` vigente + adicional. El banderazo no se repite (está en las dos fórmulas) y un precio
  escrito a mano conserva su descuento.
- **RN-18 — Nunca baja (D-13):** la última tarifa autorizada es el **importe mínimo garantizado**. Si la
  fórmula da igual o menos, el precio se queda y el cliente ve **"Sin cambio de tarifa"**, pero igual
  tiene que autorizar el cambio de ruta. No hay devoluciones, ajustes en contra del repartidor ni
  descuentos manuales en este flujo. Vale igual en los cambios sucesivos.
- **RN-19:** El estado del pago no interviene en el cálculo del precio; solo decide **quién** cubre el
  adicional (§6.5).
- **RN-20:** No hay cargos por tiempo ni espera. Solo hay adicional por distancia.
- **RN-21:** Importes en **centavos enteros** al calcular y comparar, `decimal(10,2)` al guardar. El Panel
  nunca manda importes ni distancias: el servidor los recalcula siempre.
- **RN-22 — Promoción (spec 044):** el envío gratis cubre solo el precio original
  (`promocion_usos.importe_normal`, que no cambia). El adicional se cubre como cualquier otro.

### 6.5 Quién cubre el adicional

- **RN-23 — Flujo simple** (botones **Autorizar cambio** / **Rechazar cambio**). Se usa cuando:
  - el adicional es $0 ("Sin cambio de tarifa"), o
  - paga el remitente (`REMITENTE_PAGA_ENVIO`) y todavía no se recoge el paquete: pagará el precio nuevo
    al entregar el paquete al repartidor.
- **RN-24 — Flujo con opciones de pago (D-14).** Se usa cuando hay adicional y además:
  - paga el remitente y **ya pagó** (`REMITENTE_PAGA_ENVIO` en `EN_CAMINO` o `ARRIBADO_A_ENTREGA`), o
  - paga el receptor (`RECEPTOR_PAGA_ENVIO` o `RECEPTOR_PAGA_ENVIO_PRODUCTOS`), en cualquier estado (P-02).

  El cliente elige con botones:
  - **Paga el receptor** (solo si el envío tiene teléfono del receptor, `telefono_solicitante`).
  - **Pago por acuerdo.**
  - **Rechazar cambio.**

  Elegir una forma de pago **es** la autorización del cambio de ruta; falta solo el paso siguiente.
- **RN-25 — Paga el receptor:** al receptor le llega un WhatsApp con **Acepto pagar** / **No acepto**
  y el importe. Nadie paga una diferencia que no aceptó.
  - Si acepta, se aplica el cambio. El repartidor cobra el adicional en efectivo al entregar: si paga
    el remitente, solo el adicional; si paga el receptor, el total nuevo.
  - Si no acepta, la solicitud queda `rechazada` y el cliente recibe "El receptor no aceptó pagar la
    diferencia; tu envío sigue igual".
  - **Mismo número:** si el solicitante y el receptor tienen el mismo teléfono (normalizado), tocar
    "Paga el receptor" ya es la autorización del cambio **y** la aceptación del adicional: no se manda
    un segundo mensaje y se aplica en ese momento.
- **RN-26 — Pago por acuerdo:** el Panel muestra **Confirmar acuerdo** con observaciones opcionales. El
  despachador lo confirma bajo su responsabilidad: significa que hay un acuerdo de pago con el cliente,
  **no** que el dinero ya llegó. Al confirmar se aplica el cambio y se crean los dos registros de
  RN-27. Al cliente se le dice "Gracias. La flotilla confirmará el acuerdo en unos momentos" al tocar
  el botón.
- **RN-27 — Registros del acuerdo (D-15),** vinculados al envío y a la solicitud, con estados
  independientes:
  - **Cobro de acuerdo con el cliente:** el cliente le debe el adicional a la flotilla. Estados
    `Pendiente` → `Cobrado`.
  - **Ajuste a favor del repartidor:** la flotilla le debe al repartidor el adicional, porque él hizo
    los km de más y no cobró esa parte en mano. Se crea **al momento**, sin esperar al cobro: la
    flotilla asume el riesgo. Estados `Pendiente` → `Saldado`. Se crea solo si el envío tiene
    repartidor; un acuerdo antes de que alguien lo tome deja solo el cobro, y el ajuste se crea al
    entregar.
- **RN-28 — Por qué el ajuste es el adicional completo:** en modalidad Comisión la comisión se sigue
  calculando como hoy, sobre `importe_envio` (que ya incluye el adicional) y una sola vez al entregar;
  el repartidor no cobró el adicional, así que se le debe completo. En Prepago no hay comisión y no se
  descuenta otro viaje; el adicional también se le debe completo. No se toca el módulo de comisiones ni
  los saldos de prepago.
- **RN-29:** Un registro por tipo y por solicitud (índice único); reintentos, webhooks repetidos o
  cambios sucesivos no duplican. Cada cambio aplicado con acuerdo crea sus propios dos registros.
- **RN-30:** Lo que cobra el repartidor lo calcula el servidor y la app solo lo muestra
  (`cobro_conductor`, §8.2):
  - **Paga el remitente:** al recoger cobra el precio vigente; al entregar, la suma de adicionales
    aceptados por el receptor.
  - **Paga el receptor:** al entregar cobra el precio vigente **menos** los adicionales por acuerdo, más
    los productos (`importe_cobro`) si aplica.
- **RN-31:** Una modificación **no** consume otro crédito de Moto Panda: el consumo sigue siendo uno por
  envío, al entregar (`ConsumoViajeTenant`).

### 6.6 Pendientes por cambios de ruta

- **RN-32:** Sección nueva del Panel, **Pendientes por cambios de ruta** (menú lateral, spec 032, con
  contador), con dos pestañas: **Cobros de acuerdos con clientes** y **Ajustes a favor de
  repartidores**. Muestra los pendientes primero y deja filtrar por estado.
- **RN-33:** `despachador` y `admin_cliente` marcan **Cobrado** o **Saldado**, con observaciones
  opcionales; queda quién y cuándo. Se puede hacer aunque el envío ya terminó. No hay vuelta atrás
  desde el Panel: un error se corrige en la base a petición del dueño.
- **RN-34:** Los pendientes **no** bloquean finalizar el envío, aceptar otros servicios ni ponerse en
  línea.
- **RN-35:** El repartidor ve sus ajustes en la app (**Mis ajustes por cambios de ruta**: pendientes y
  saldados) y recibe push al crearse y al saldarse cada uno.

### 6.7 Autorización por WhatsApp

- **RN-36:** Con la ventana de 24 horas abierta (`WhatsappConversacion::ventanaCierraEn()`) se manda un
  **mensaje con botones**, sin costo. Si no, la **plantilla** que toque (§9), con costo. Vale para el
  cliente y para el receptor.
- **RN-37:** Cada botón lleva el identificador de la solicitud: `MR:{uuid}:{acción}`. Las acciones son
  `A` autorizar, `R` rechazar, `PR` paga el receptor, `PA` pago por acuerdo, `RA` el receptor acepta y
  `RN` el receptor no acepta. Nunca se identifica la solicitud por el teléfono ni por el texto del
  botón.
- **RN-38:** Una respuesta vale solo si llega por el webhook autenticado de Meta (firma
  `X-Hub-Signature-256`, como hoy), el número es el de la flotilla de la solicitud, el teléfono que
  responde es el del cliente (acciones `A`, `R`, `PR`, `PA`) o el del receptor (`RA`, `RN`), la
  acción corresponde al paso en que está la solicitud, está vigente y `version_ruta` no cambió.
- **RN-39:** Solo cuentan los botones. Con una solicitud pendiente, si el cliente o el receptor escriben
  texto, el bot contesta "Para responder al cambio de ruta, usa los botones del mensaje". La IA del bot
  nunca autoriza, rechaza ni acepta pagos. *(2026-12-30: la respuesta automática de un negocio no recibe
  ese texto; spec 031 v1.21, RN-192.)*
- **RN-40:** Una respuesta tardía, repetida (mismo `wamid`) o de una solicitud vieja no cambia nada.
  Quien la mandó recibe "Esta solicitud ya no está vigente; el envío sigue como estaba". Una solicitud
  ya aplicada nunca se aplica dos veces.

### 6.8 Tiempo y versión

- **RN-41 — Versión de la ruta (D-02):** `pedidos.version_ruta` sube al aplicar una modificación, al
  confirmar "Recogí el paquete" (`ARRIBADO → EN_CAMINO`) y al llegar a un estado final. La solicitud
  guarda la versión con la que se pidió. "Ya llegué" no la sube, para que un cambio de entrega siga
  valiendo con el repartidor ya parado en el destino viejo.
- **RN-42:** Plazo: **5 minutos desde que WhatsApp avisa "entregado"** del primer mensaje al cliente, con
  **tope de 10 minutos** desde la creación (`vence_en`). La respuesta del receptor y la confirmación del
  acuerdo tienen que caber en ese mismo plazo: no lo alargan. Los dos números son ajustables en la
  configuración global (`modificar_ruta_minutos_respuesta` = 5, `modificar_ruta_minutos_tope` = 10).
- **RN-43:** Si WhatsApp avisa "falló" en el mensaje al cliente, la solicitud se cierra al momento
  (`cancelada`, `MENSAJE_FALLIDO`). Si falla el del receptor, la solicitud sigue y el Panel avisa "No
  se pudo entregar el mensaje al receptor"; el despachador puede retirarla.
- **RN-44:** Si llega una respuesta antes que el "entregado" (los avisos llegan desordenados), vale.
- **RN-45:** La hora del servidor manda. El Panel y la app solo **muestran** `vence_en`.
- **RN-46 — Triple seguro (D-04):**
  1. Al crear la solicitud se programa un despertador a los 10 minutos; al llegar "entregado", otro a
     los 5.
  2. Una revisión cada minuto (`Schedule`) cierra las que ya debieron vencer.
  3. Al tocar un botón bloqueado (RN-49), el servidor revisa la hora y, si ya venció, la cierra y deja
     pasar la acción.

  El bloqueo **nunca** dura más que la vigencia.
- **RN-47:** Al vencer en el paso del receptor o del acuerdo, el cliente recibe "No se completó a tiempo;
  tu envío sigue igual" (su ventana está abierta porque tocó un botón). Al vencer esperando al cliente,
  o al retirarla el despachador, no se le manda nada.
- **RN-48:** Mientras espera, el Panel muestra el paso y el estado del mensaje: "Enviando…", "Entregado:
  el cliente tiene 4:32", "Leído", "Esperando al receptor", "Esperando que confirmes el acuerdo".

### 6.9 El repartidor mientras se espera

- **RN-49 — Bloqueo:** solo se bloquea el botón que cerraría el punto que cambia:
  - si cambia la recogida, "Recogí el paquete" (`ARRIBADO → EN_CAMINO`);
  - si cambia la entrega, "Entregué" (`→ ENTREGADO`) y "No pagó, regreso" (`→ EN_REGRESO`).

  "Ya llegué" sigue funcionando. Se valida **en el servidor** (422 `MODIFICACION_PENDIENTE` con
  `vence_en`) y la app lo refleja.
- **RN-50:** El repartidor sigue la ruta original con su navegación y su precio. La app muestra un aviso
  discreto, "Hay un cambio de ruta esperando autorización del cliente", sin la ruta propuesta.
- **RN-51:** Si llega al punto bloqueado, la app muestra un aviso fijo, "Espera instrucciones: el cliente
  está autorizando un cambio de ruta", con el tiempo restante y un botón para llamar al despachador.
  Lleva push. No se cobra la espera.
- **RN-52:** Si se rechaza, vence o se retira: la ruta y el precio quedan igual, se quita el bloqueo y la
  app lo dice con un aviso pequeño, sin push.
- **RN-53:** Con una solicitud pendiente o una modificación aplicada, el envío solo se ofrece a
  repartidores con la app 1.7.0 o mayor (RN-66).

### 6.10 Aplicar

- **RN-54:** Al completarse la autorización (botón `A`, `RA`, o "Confirmar acuerdo"), en **una sola
  transacción** con el envío bloqueado (`lockForUpdate`):
  1. Se revisan otra vez el estado del envío, la vigencia de la solicitud y `version_ruta`.
  2. Se revisa que los puntos que cambian todavía se puedan cambiar (§5).
  3. Se escriben las direcciones nuevas, `importe_envio`, `distancia_ruta_km`, `km_consolidados`,
     `punto_consolidado`, `minutos_estimados` y los acumulados de cobro (`adicional_receptor`,
     `adicional_acuerdo`).
  4. Sube `version_ruta`.
  5. La solicitud pasa a `aplicada` (`autorizada_en`, `aplicada_en`).
  6. Se crean los registros del acuerdo, si aplica (RN-27).
  7. Se registra en la bitácora `pedido_cambios` (tipo `RUTA_MODIFICADA`) y en la auditoría.
  8. Se abre el "ya lo vi" de la 022 (`requiereConfirmacion()`: 60 s y aviso en rojo).
- **RN-55:** **Se cobra el precio autorizado.** Al aplicar no se vuelve a calcular el precio. Si el
  repartidor se movió mientras se esperaba, solo se recalcula el **trazo** para el mapa y la navegación,
  después de la transacción y sin tocar el precio ni lo consolidado.
- **RN-56:** Si al aplicar algo ya no cuadra (envío cancelado, paquete recogido con un cambio de recogida
  pendiente, otra modificación aplicada), no se cambia nada: la solicitud queda `cancelada`
  (`NO_APLICABLE`), el Panel recibe "No se pudo aplicar el cambio autorizado: {motivo}" y el cliente
  "No pudimos aplicar el cambio; tu envío sigue como estaba. Te contactaremos." No se crean registros
  del acuerdo.
- **RN-57:** No se mantiene el candado mientras se habla con Google o WhatsApp. Los avisos (tiempo real,
  push, WhatsApp) salen **después** de confirmar la transacción. Si el envío se cancela mientras se
  espera, la solicitud se cierra (`cancelada`, `ENVIO_CANCELADO`).

### 6.11 Después de aplicar

- **RN-58 — Pantalla del repartidor:** **Cambio de ruta autorizado**, fija hasta que la confirma. Muestra:
  - la dirección nueva y la anterior tachada;
  - la distancia pendiente y el tiempo estimado;
  - el precio anterior, el nuevo y la diferencia;
  - **lo que le toca cobrar** (RN-30) y, si hubo acuerdo, el ajuste a su favor.

  Botones **Actualizar navegación** y **Entendido**. Confirmar llama a `POST .../notificado` (022), que
  llena `notificado_conductor_en` y `confirmada_en`. A los 60 s sin confirmar, el Panel pone el envío en
  rojo (022, RN-03).
- **RN-59 — Navegación:**
  - Con el **mapa integrado** (spec 041), "Actualizar navegación" detiene la guía y pide la ruta al
    destino nuevo. El tope de 3 rutas de ese tramo se cuenta desde la modificación aplicada; el de 50 al
    día sigue igual (D-09).
  - Con **Maps o Waze**, abre la app elegida con el destino nuevo. Nunca se cambia en silencio una
    navegación externa.
  - Con **"Conozco el camino"** solo se actualiza la tarjeta.
  - Nada se abre solo: siempre lo decide el repartidor con un toque.
- **RN-60 — Confirmación al cliente:** "Listo, tu envío {número} va ahora a {dirección}. {Total: $X MXN |
  Sin cambio de tarifa}." Si pagará el receptor, el receptor también recibe "Gracias. Al recibir el
  envío pagarás ${adicional} adicionales al repartidor".
- **RN-61:** El enlace de seguimiento (spec 043) no cambia. Solo se actualizan destino, ruta y tiempo
  estimado **después** de aplicar; mientras está pendiente no muestra nada nuevo.

### 6.12 Historial, encendido y puertas cerradas

- **RN-62 — Historial:** toda solicitud queda guardada (aplicada, rechazada, vencida o cancelada) y
  nunca se borra. La ficha del envío tiene la sección **Historial de modificaciones**:
  - fecha y hora, quién la pidió y el motivo;
  - direcciones antes y después;
  - distancias: vigente, consolidada y nueva;
  - precio anterior, nuevo y adicional;
  - quién cubrió el adicional;
  - respuestas del cliente y del receptor, con su estado de mensaje;
  - acuerdo (quién lo confirmó, cuándo, observaciones);
  - aplicación y confirmación del repartidor;
  - estado de los registros del acuerdo.
- **RN-63 — Editar el envío (D-12):** `PUT /pedidos/{pedido}` responde 422 `USA_MODIFICAR_RUTA` si trae
  dirección o coordenadas de recogida o entrega, `importe_envio` o `tarifa_nocturna` distintos a los
  guardados, en **cualquier** estado. Lo demás (agenda, contactos, referencias, qué se envía) se edita
  como hoy.
- **RN-64 — Puertas viejas (D-11):** se quitan `POST /pedidos/{pedido}/reubicacion/cotizar` y
  `PATCH /pedidos/{pedido}/destino` de la 022, con `cotizarReubicacion`, `aplicarReubicacion` y sus
  pruebas. No se borran `conteo_reubicaciones`, `cargo_extra`, `pago_extra` ni la tabla de
  cotizaciones.
- **RN-65 — Interruptor:** `modificar_ruta_activa` en `configuraciones_tenant`, **apagado** por omisión.
  Apagado, el botón no aparece y el servidor responde 403. La sección de pendientes sigue visible si
  tiene registros.
- **RN-66 — Versión de la app:** el servidor guarda la versión de cada repartidor
  (`conductores.version_app`). Si el envío tiene repartidor con versión menor a 11 (1.7.0), el botón sale
  apagado con el texto "El repartidor tiene una versión de la app que no soporta cambios de ruta. Pídele
  que actualice." Sin repartidor sí se puede.

## 7. La solicitud

### 7.1 Pantalla de modificación

| Dato | De dónde sale |
|---|---|
| Folio, repartidor, estado, quién paga | El envío |
| Ubicación actual del repartidor | `conductor_estado` (RN-11) |
| Direcciones vigentes y nuevas | El envío y lo que captura el despachador |
| Puntos completados y pendientes | El estado (§5) |
| Ruta vigente (gris discontinua) y propuesta (morada) | Google, al recalcular |
| Distancia vigente, consolidada, pendiente nueva, total nueva | RN-12 a RN-15 |
| Tiempo estimado | Google |
| Precio vigente, adicional, precio nuevo o "Sin cambio de tarifa" | RN-16 a RN-18 |
| Flujo que se usará y opciones que verá el cliente | RN-23, RN-24 |
| WhatsApp del solicitante (si falta, obligatorio) y teléfono del receptor (solo lectura) | RN-03, RN-04 |
| Motivo | Obligatorio, de 5 a 200 caracteres |

Botones: **Cancelar**, **Recalcular ruta** y **Solicitar autorización al cliente**. Este último solo
crea la solicitud y manda el WhatsApp: no cambia el envío.

> *(2026-12-17, por la spec 006, NE-12 y NE-08)* Los campos de dirección son el `UiAddressAutocomplete`
> compartido con la ventana "Nuevo envío": sus búsquedas van en sesiones de Places (una sesión por
> dirección elegida, que caduca a los 3 minutos sin teclear), y escribir sobre una dirección ya
> ubicada borra su ubicación hasta elegir otra sugerencia o mover el marcador.

### 7.2 Estados de la solicitud

| Estado | Paso (`paso`) | Significa |
|---|---|---|
| `pendiente` | `CLIENTE` | Esperando la respuesta del cliente |
| `pendiente` | `RECEPTOR` | El cliente eligió "Paga el receptor"; esperando al receptor |
| `pendiente` | `ACUERDO` | El cliente eligió "Pago por acuerdo"; esperando "Confirmar acuerdo" |
| `autorizada` | — | Todo listo; aplicándose (instante) |
| `aplicada` | — | Cambio en vigor (final) |
| `rechazada` | — | Rechazó el cliente o el receptor (`rechazada_por`) (final) |
| `expirada` | — | Pasó el plazo (final) |
| `cancelada` | — | `RETIRADA`, `ENVIO_CANCELADO`, `MENSAJE_FALLIDO` o `NO_APLICABLE` (final) |

## 8. Modelo de datos

Todo en la base de cada flotilla (spec 005): el aislamiento por tenant ya lo da la conexión.
Migraciones **solo de agregar**.

### 8.1 Tabla nueva `pedido_modificaciones`

| Columna | Tipo | Nota |
|---|---|---|
| `id_modificacion` | PK | |
| `uuid` | char(36), único | Va en los botones |
| `id_pedido` | FK, índice | |
| `id_pedido_pendiente` | unsigned, nullable, **único** | = `id_pedido` mientras está `pendiente`; `null` al cerrarse (RN-05) |
| `id_conductor` | nullable | |
| `id_usuario` | FK `usuarios` | Quién la pidió |
| `estado`, `paso` | string | §7.2 |
| `motivo` | string(200) | |
| `motivo_cierre`, `rechazada_por` | string, nullable | |
| `cambia_recogida`, `cambia_entrega` | boolean | Deciden el bloqueo (RN-49) |
| `recogida_anterior`, `recogida_nueva`, `entrega_anterior`, `entrega_nueva` | json, nullable | `{direccion, lat, lng}` |
| `posicion_conductor` | json, nullable | `{lat, lng, registrada_en}` usada al calcular |
| `trazo_propuesto` | json, nullable | Para el mapa |
| `distancia_vigente_km`, `km_consolidados_nuevos`, `distancia_pendiente_km`, `distancia_nueva_km` | decimal(8,2) | |
| `importe_anterior`, `adicional`, `importe_nuevo` | decimal(10,2) | |
| `tarifas` | json | Copia de lo usado |
| `minutos_estimados` | unsigned, nullable | |
| `modalidad_pago`, `flujo` | string | `SIMPLE` u `OPCIONES` (RN-23, RN-24) |
| `cubre_adicional` | string, nullable | `PRECIO` (flujo simple), `RECEPTOR` o `ACUERDO` |
| `version_ruta` | unsigned | La del envío al crear |
| `telefono_cliente`, `telefono_receptor` | string(15), nullable | Copia de los teléfonos usados (solicitante y receptor) al crear |
| `via_cliente`, `via_receptor` | string, nullable | `BOTONES` o `PLANTILLA` |
| `wamid_cliente`, `wamid_receptor`, `wamid_respuesta_cliente`, `wamid_respuesta_receptor` | string, nullable | |
| `estado_mensaje_cliente`, `estado_mensaje_receptor` | string, nullable | `sent`, `delivered`, `read`, `failed` |
| `id_usuario_acuerdo`, `acuerdo_en`, `observaciones_acuerdo` | nullable | RN-26 |
| `entregado_en`, `vence_en`, `respondida_en`, `receptor_respondio_en`, `autorizada_en`, `aplicada_en`, `confirmada_en`, `cerrada_en` | timestamp, nullable | |
| `created_at`, `updated_at` | | |

### 8.2 `pedidos` (columnas nuevas)

| Columna | Tipo | Para qué |
|---|---|---|
| `version_ruta` | unsigned int, default 0 | RN-41 |
| `distancia_ruta_km` | decimal(8,2), nullable | RN-15 |
| `km_consolidados` | decimal(8,2), default 0 | RN-13, RN-14 |
| `punto_consolidado` | json, nullable | RN-13 |
| `minutos_estimados` | unsigned, nullable | |
| `nombre_contratante` | string(120), nullable | Solicitante sin cliente registrado (RN-04) |
| `telefono_contratante` | string(15), nullable | WhatsApp del solicitante sin cliente registrado (RN-03, RN-04) |
| `adicional_receptor` | decimal(10,2), default 0 | Adicionales que el receptor aceptó pagar con el remitente ya pagado (RN-30) |
| `adicional_acuerdo` | decimal(10,2), default 0 | Adicionales cubiertos por acuerdo, que el repartidor no cobra (RN-30) |

`cobro_conductor` (`{en_recogida, en_entrega}`) no es columna: lo arma el servidor en las respuestas
de la app con RN-30.

### 8.3 Tabla nueva `cambio_ruta_pendientes`

| Columna | Tipo | Nota |
|---|---|---|
| `id_pendiente` | PK | |
| `tipo` | string | `COBRO_CLIENTE` o `AJUSTE_REPARTIDOR` |
| `id_pedido`, `id_modificacion` | FK, índice | Único (`id_modificacion`, `tipo`) — RN-29 |
| `id_conductor` | nullable | En el ajuste |
| `telefono_cliente`, `nombre_cliente` | nullable | En el cobro |
| `importe` | decimal(10,2) | |
| `tarifa_anterior`, `tarifa_nueva` | decimal(10,2) | |
| `paga`, `recibe` | string | `CLIENTE` → `FLOTILLA`, o `FLOTILLA` → `REPARTIDOR` |
| `motivo` | string | P. ej. "Pago por acuerdo del cambio de ruta MP-0142" |
| `estado` | string | `PENDIENTE`, `RESUELTO` (se muestra como Cobrado o Saldado) |
| `id_usuario_resuelve`, `resuelto_en`, `observaciones` | nullable | RN-33 |
| `created_at`, `updated_at` | | |

### 8.4 `conductores` (columnas nuevas)

- `version_app` (unsigned smallint, nullable) y `version_app_en` (timestamp, nullable). Las llena el
  middleware `conductor.version` (`VersionMinimaConductor`) con `X-App-Version` cuando cambia.

### 8.5 Configuración

- `configuraciones_tenant`: `modificar_ruta_activa` (`Si`/`No`, default `No`).
- `configuraciones_globales`: `modificar_ruta_minutos_respuesta` (5), `modificar_ruta_minutos_tope`
  (10).
- `ModificacionRutaService::VERSION_MINIMA_APP = 11`.

## 9. WhatsApp

Cuatro plantillas de utilidad (`es_MX`), dadas de alta con `whatsapp:crear-plantillas` al desplegar.
Sin emoji en el encabezado. Cuando la ventana está abierta se manda el mismo texto como mensaje con
botones (`WhatsappClient::enviarBotones()`, hasta 3 botones), con los mismos identificadores.

**1. `cambio_ruta_autorizar_v1`** (al cliente, flujo simple) — botones **Autorizar cambio** /
**Rechazar cambio**:

> *Solicitud de cambio de ruta*
>
> 🐼 Tu envío {{1}} tiene un cambio: {{2}}.
>
> Nueva distancia: {{3}}.
> *Tarifa: {{4}}.*
>
> ¿Autorizas el cambio? Tienes 5 minutos para responder.

**2. `cambio_ruta_opciones_v1`** (al cliente, flujo con opciones y con teléfono del receptor) — botones
**Paga el receptor** / **Pago por acuerdo** / **Rechazar cambio**:

> *Solicitud de cambio de ruta*
>
> 🐼 Tu envío {{1}} tiene un cambio: {{2}}.
>
> Nueva distancia: {{3}}.
> *Tarifa: {{4}}.*
>
> Para aplicarlo, elige quién cubre la diferencia: el receptor al recibir, o un pago acordado con la
> flotilla. Tienes 5 minutos para responder.

**3. `cambio_ruta_opciones_sin_receptor_v1`** (igual, sin teléfono del receptor) — botones **Pago por
acuerdo** / **Rechazar cambio**. Mismo texto, terminando en "…cubre la diferencia con un pago
acordado con la flotilla".

**4. `cambio_ruta_receptor_v1`** (al receptor) — botones **Acepto pagar** / **No acepto**:

> *Envío para ti con cambio de ruta*
>
> 🐼 El envío {{1}} para ti cambió: {{2}}.
>
> Para aplicarlo, al recibirlo pagarás {{3}} adicionales al repartidor, en efectivo.
>
> ¿Aceptas? Tienes unos minutos para responder.

| Variable | Ejemplo |
|---|---|
| {{1}} | `MP-0142` |
| {{2}} | `entrega en Av. Tecnológico 100, Col. Alameda` |
| {{3}} (plantillas 1 a 3) | `9 km (antes 6 km)` |
| {{4}} | `$75 MXN (antes $60, +$15)` o `$60 MXN, sin cambio de tarifa` |
| {{3}} (plantilla 4) | `$15 MXN` |

**Antes de la aprobación de Meta:** solo funciona con quien tenga la ventana abierta; si no, el Panel
avisa "La plantilla todavía no está aprobada por WhatsApp" y no crea la solicitud (o no ofrece "Paga
el receptor" si la que falta es la del receptor).

## 10. Tiempo real y avisos

- **Un evento nuevo** `ModificacionRutaActualizada` (`pedido.modificacion`) en el canal de la flotilla
  (spec 018), con `id_pedido`, `uuid`, `estado`, `paso`, estados de mensaje, `vence_en`, `version_ruta`
  y, al aplicarse, los datos nuevos y `cobro_conductor`. La app filtra por su `id_conductor` (018,
  RN-09).
- **Un evento nuevo** `PendienteCambioRutaActualizado` (`cambio-ruta.pendiente`) para la sección del
  Panel y "Mis ajustes" de la app.
- **Reutilizado:** `EnvioActualizado` para la página de seguimiento.
- **Push** (`EnviarPushSiEsCritico`, canal "Avisos del viaje"): cambio autorizado, espera
  instrucciones, ajuste creado y ajuste saldado (D-07).
- **Revisión al volver:** `GET /conductor/sync` y `GET /conductor/pedidos/activo` traen la solicitud
  pendiente y la última aplicada sin confirmar. La app los consulta al reconectar, al reabrirse y al
  volver al frente. Nunca se depende solo del socket.
- El sondeo de respaldo del Panel (spec 027) también trae el estado de la solicitud.

## 11. Backend (Laravel)

| Pieza | Qué hace |
|---|---|
| `Services/ModificacionRutaService.php` (nuevo) | Calcular (RN-08 a RN-22), crear, retirar, responder, confirmar acuerdo, vencer y aplicar (RN-54 a RN-57). Usa `RutaService`, `TarifaService`, `ZonaServicio::cubrePunto()` y `CambioEnvioService` |
| `Models/Tenant/PedidoModificacion.php`, `CambioRutaPendiente.php` (nuevos) | Modelos |
| `Http/Controllers/Tenant/ModificacionRutaController.php` (nuevo) | `POST /pedidos/{pedido}/modificaciones/calcular`, `POST /pedidos/{pedido}/modificaciones`, `POST /modificaciones/{uuid}/confirmar-acuerdo`, `DELETE /modificaciones/{uuid}`, `GET /pedidos/{pedido}/modificaciones` |
| `Http/Controllers/Tenant/CambioRutaPendienteController.php` (nuevo) | `GET /cambio-ruta/pendientes`, `PATCH /cambio-ruta/pendientes/{id}/resolver` |
| `Http/Controllers/Tenant/Conductor/` | `GET /conductor/ajustes-cambio-ruta` |
| `Jobs/VencerModificacionRuta.php` (nuevo) + `routes/console.php` | RN-46 |
| `Services/Whatsapp/ReceptorWebhook.php` | Botones `MR:` antes que el bot; estados del mensaje al cliente y al receptor |
| `Jobs/ProcesarMensajeWhatsapp.php` | RN-39 y los botones `MR:` antes que el bot |
| `Services/Whatsapp/PlantillasWhatsapp.php` | Las cuatro plantillas |
| `Http/Controllers/Tenant/Conductor/PedidoController.php` | Bloqueo RN-49; `notificado()` llena `confirmada_en`; `cobro_conductor` en las respuestas |
| `Services/PedidoEstadoService.php` | `version_ruta` (RN-41); cerrar la pendiente al cancelar; ajuste pendiente de un acuerdo previo al entregar (RN-27) |
| `Http/Controllers/Tenant/PedidoController.php` | RN-63 en `update()`; `nombre_contratante` y `telefono_contratante` en `store()`/`update()` (RN-04); quitar la reubicación vieja |
| `Services/CambioEnvioService.php` | Quitar cotizar y aplicar reubicación (RN-64) |
| `Services/NavegacionService.php` | Tope por tramo desde la última modificación (D-09) |
| `Services/OfertaPedidoService.php` | RN-53 en `conductoresElegibles()` |
| `Http/Middleware/VersionMinimaConductor.php` | Guardar `version_app` |
| `Services/Seguimiento/SeguimientoEnlaceService.php` | Recalcular la ruta y avisar a la página al aplicar |
| `Listeners/EnviarPushSiEsCritico.php` | Los cuatro push |
| Migraciones tenant | §8 |

Errores: `MODIFICACION_DESACTIVADA` 403, `MODIFICACION_PENDIENTE` 409/422, `ESTADO_NO_MODIFICABLE`
422, `PUNTO_COMPLETADO` 422, `FUERA_DE_ZONA` 422, `SIN_RUTA` 422, `UBICACION_NO_RECIENTE` 422,
`SIN_WHATSAPP` 422, `APP_DESACTUALIZADA` 422, `PLANTILLA_NO_APROBADA` 422, `USA_MODIFICAR_RUTA`
422, `PASO_INCORRECTO` 409, envío de otra flotilla 404.

## 12. Panel (`frontend/`)

| Pieza | Qué hace |
|---|---|
| `components/panel/ModificarRutaPanel.vue` (nuevo) | El único componente de modificación: mapa, marcadores arrastrables, `UiAddressAutocomplete`, comparación, motivo, teléfono del receptor, contador, retirar, **Confirmar acuerdo** |
| `components/panel/DetalleEnvioPanel.vue` | Botón **Modificar ruta** (icono de ruta) y **Historial de modificaciones** |
| `components/panel/MapaConductores.vue` + `services/maps/GoogleProvider.ts` | **Menú nuevo** al tocar la gotita (hoy no tiene): "Modificar ruta" y, con varios envíos, elegir cuál |
| `views/tenant/PendientesCambioRutaView.vue` (nuevo) + menú lateral | RN-32, RN-33 |
| `stores/panel.ts` + `services/realtime.ts` | `pedido.modificacion` y `cambio-ruta.pendiente` |
| `lib/estadosPedido.ts` | `sePuedeModificarRuta()` (§5) |
| `components/panel/NuevaEntregaPanel.vue` | Con cliente "Ninguno": Nombre y WhatsApp del solicitante, opcionales (RN-04) |

Los dos puntos de entrada abren el mismo `ModificarRutaPanel.vue` con el mismo servicio.

## 13. App del repartidor (`panda_expess`, 1.7.0 vc 11)

| Pieza | Qué hace |
|---|---|
| `composables/useRealtime.js` | `pedido.modificacion` y `cambio-ruta.pendiente`, filtrados por `id_conductor` |
| `composables/useDriverSession.js`, `useTripManagement.js` | Revisión al volver (§10) |
| `components/driver/AvisoModificacionPendiente.vue` (nuevo) | RN-50 y RN-51 |
| `components/driver/CambioRutaAutorizado.vue` (nuevo) | RN-58 |
| `components/driver/ActiveTripCard.vue` | Bloqueo (RN-49) y lo que se cobra (`cobro_conductor`) |
| `views/MisAjustes.vue` (nuevo) | RN-35 |
| `composables/useNavegacionIntegrada.js`, `services/navigation/NavApps.js` | RN-59 |
| `services/push.js` | Abrir la pantalla correcta al tocar el push |
| `android/app/build.gradle` | 1.7.0, vc 11, junto con "Lleva: …" (`d1c567b`) |

## 14. Pruebas automáticas

Backend (Pest), como mínimo:

1. Cambio de recogida en `TOMADO`: precio por calle recogida nueva → entrega.
2. Cambio de recogida en `EN_CAMINO`: 422 `PUNTO_COMPLETADO`.
3. Primer cambio de entrega con paquete: calle(recogida → P) + calle(P → nueva).
4. Segundo cambio: consolidado anterior + calle(punto consolidado → P) + calle(P → nueva); sin contar
   doble.
5. Solicitud rechazada o vencida: no consolida.
6. Fórmula menor o igual: precio igual, "Sin cambio de tarifa", igual pide autorización.
7. Precio escrito a mano: el adicional se suma y conserva el descuento.
8. Promoción: `importe_normal` no cambia; el adicional se cubre aparte.
9. Flujo simple vs. con opciones según modalidad y estado (RN-23, RN-24), incluido "Receptor paga".
10. Paga el receptor: acepta → aplica y `cobro_conductor` correcto; no acepta → `rechazada`.
11. Sin teléfono del receptor: no se ofrece "Paga el receptor". Mismo número que el solicitante: se aplica sin segundo mensaje. Sin cliente registrado: usa `telefono_contratante`; nunca el del receptor.
12. Pago por acuerdo: confirmar crea un cobro y un ajuste; repetir no duplica.
13. Acuerdo sin repartidor: solo cobro; el ajuste se crea al entregar.
14. Comisión al entregar sobre el precio nuevo, una sola vez; no hay otro `ConsumoViajeTenant`.
15. Vence a los 5 minutos de "entregado", a los 10 sin "entregado", y en los pasos del receptor y del
    acuerdo sin alargar el plazo. "Falló" al cliente cierra al momento.
16. Respuesta tardía, repetida, de otro teléfono, de otra flotilla o del paso equivocado: no cambia
    nada.
17. Dos solicitudes simultáneas: solo una pendiente.
18. "Entregué" con un cambio de entrega pendiente: 422; ya vencido sin despertador: pasa.
19. "Recogí" con un cambio de recogida pendiente: 422.
20. Envío cancelado durante la espera: solicitud `cancelada`; autorizar después no aplica.
21. Envío de otra flotilla: 404. Interruptor apagado: 403. App vc 10: `APP_DESACTUALIZADA`.
22. Google sin ruta: `SIN_RUTA`, sin línea recta. Posición vieja: `UBICACION_NO_RECIENTE`.
23. Reverb caído: la solicitud se crea y se aplica igual.
24. `PUT /pedidos/{pedido}` con otra dirección o precio: `USA_MODIFICAR_RUTA`.
25. Rutas de reubicación de la 022: 404.
26. Tope de 3 rutas por tramo reiniciado al aplicar; el de 50 sigue.
27. Resolver pendientes después de `ENTREGADO`; los pendientes no bloquean aceptar ni entregar.

App (JS): bloqueo, pantalla de autorizado, `cobro_conductor`, revisión al volver, filtro por
conductor, Mis ajustes. Panel (Vitest): `sePuedeModificarRuta()`, botón apagado por versión o sin
WhatsApp, flujo que se mostrará.

## 15. Criterios de aceptación

- [ ] **Modificar ruta** abre la misma pantalla desde la ficha y desde la gotita.
- [ ] Se ven la ruta vigente (gris discontinua) y la propuesta (morada), distancias, precio y motivo
      obligatorio.
- [ ] El precio nunca baja; con fórmula menor dice "Sin cambio de tarifa" y aun así pide autorización.
- [ ] El cliente autoriza o rechaza por WhatsApp; con adicional y receptor pagador o remitente ya
      pagado, elige "Paga el receptor" o "Pago por acuerdo".
- [ ] El receptor nunca paga una diferencia que no aceptó.
- [ ] Ninguna modificación se aplica sin completar la autorización dentro del plazo.
- [ ] El repartidor no puede cerrar el punto viejo mientras se espera, y queda libre al vencer,
      rechazar o retirar.
- [ ] El repartidor ve "Cambio de ruta autorizado" sin recargar, también en segundo plano y tras
      reconectarse, con lo que le toca cobrar.
- [ ] "Actualizar navegación" funciona con el mapa integrado y con Maps o Waze.
- [ ] Un pago por acuerdo deja un cobro y un ajuste en "Pendientes por cambios de ruta"; el repartidor
      ve su ajuste en la app y recibe push.
- [ ] La página de seguimiento muestra el destino nuevo con el mismo enlace.
- [ ] El historial muestra todas las solicitudes, también las rechazadas y vencidas.
- [ ] No se consume otro crédito ni hay cargos por espera; se cobra el precio autorizado.
- [ ] Con el interruptor apagado todo funciona como hoy.

## 16. Plan por etapas

Cada etapa espera su "ejecuta"; cada despliegue, el suyo aparte.

| Etapa | Qué | Despliegue |
|---|---|---|
| 1 | Backend: migraciones, servicio, máquina de estados, bloqueo, vencimiento, webhook, pendientes, cierre de puertas viejas, pruebas | Con todo apagado; `verify.sh` |
| 2 | Panel: botón en la ficha, menú de la gotita, pantalla, historial, Pendientes por cambios de ruta | Con el backend |
| 3 | WhatsApp: las cuatro plantillas en Meta y prueba con ventana abierta | Esperar aprobación |
| 4 | App 1.7.0 vc 11: avisos, bloqueo, pantalla, cobro, navegación, Mis ajustes, push, revisión al volver | Prueba por USB, luego Alpha |
| 5 | Prueba completa en la flotilla de prueba (moto-celaya) con el interruptor encendido solo ahí | Encender por flotilla a petición |

**Regreso atrás:** apagar `modificar_ruta_activa` deja todo como hoy. Las migraciones solo agregan, así
que regresar al commit anterior no rompe datos. La app 1.7.0 funciona igual con el interruptor
apagado.

## 17. Riesgos

| Riesgo | Cómo se cubre |
|---|---|
| Meta tarda o rechaza alguna plantilla | Ventana abierta mientras tanto; textos con pocas variables |
| 5 minutos no alcanzan para cliente + receptor o acuerdo | Plazo ajustable en configuración global (RN-42) |
| Posición vieja del repartidor | RN-11 (3 minutos) |
| Autorización y "Entregué" al mismo tiempo | Candado + `version_ruta` |
| Repartidor atorado por un despertador perdido | Triple seguro (RN-46) |
| Repartidores con app vieja | Botón apagado y oferta solo a vc 11+ |
| Cobros de acuerdos que nunca se pagan | Es riesgo asumido por la flotilla (D-15); la sección de pendientes los deja a la vista |
| Costo de Google | Solo al recalcular; cae en lo gratis con el volumen actual |

## 18. Asunciones aprobadas (registro)

Aprobadas el 2026-12-15; las marcadas con * se ajustaron en la P-01 (2026-12-16).

1. Spec nueva 046; reemplaza el cambio de destino de la 022.
2. Sin paradas intermedias ni destinos adicionales en esta versión.
3. Autoriza quien pidió el envío.
4. Sin WhatsApp válido del cliente no se puede modificar.
5. Solo despachador y administrador de la flotilla piden modificaciones.
6. Sin repartidor también se pide autorización.
7. La recogida se cambia hasta "Recogí"; la llegada a la recogida no se cobra.
8. Por calle, no por GPS; con paquete: recogida → repartidor + repartidor → destino nuevo (con tramos
   consolidados en cambios sucesivos, P-01g).
9. Tarifa actual con el horario del envío; redondeo a $5.
10. \* El adicional se suma al precio real del envío; **nunca resta** (P-01f).
11. La promoción cubre solo el precio original.
12. \* La diferencia se cobra en efectivo a quien la aceptó; con receptor pagador o remitente ya
    pagado, se elige "Paga el receptor" o "Pago por acuerdo" (P-01, P-02).
13. La comisión del repartidor se calcula como hoy sobre el precio nuevo.
14. Una pendiente por envío; sin límite total.
15. 5 minutos desde "entregado" y tope de 10.
16. Solo cuentan los botones.
17. Mensaje con botones gratis en ventana; si no, plantilla.
18. Solo se bloquea el botón que cerraría el punto que cambia.
19. Pantalla "Cambio de ruta autorizado" con el "ya lo vi" de la 022.
20. El seguimiento cambia solo al aplicar.
21. WhatsApp de confirmación al cliente.
22. Interruptor por flotilla, apagado, y versión mínima de la app.
23. El modo automático no interviene.
24. En regreso no se modifica.

## 19. Cómo quedó (Etapa 1, backend, 2026-12-16)

Programado y probado en local; sin desplegar ni subir.

- **Servicio:** `Services/ModificacionRuta/` con `CalculadoraModificacion` (RN-08 a RN-18),
  `MensajesModificacion` (botones o plantilla, §9) y `ModificacionRutaService` (máquina de estados,
  vencimiento, aplicar, pendientes y lo que ve la app). Errores con `ModificacionRechazada` (`codigo`,
  `message` y datos extra, como `vence_en`).
- **Bitácora:** al aplicar se registra en `pedido_cambios` con tipo `REUBICADO` y actor `ADMIN` (el enum
  existente, sin migración); el historial completo vive en `pedido_modificaciones` y en `auditoria`.
- **Triple seguro (RN-46):** job `VencerModificacionRuta` con retraso, comando `modificaciones:vencer`
  cada minuto y la revisión de la hora en cada botón y en cada cambio de estado del repartidor.
- **Bloqueo (RN-49):** se revisa dos veces en `cambiarEstado` del repartidor: antes de la transacción
  (vence la solicitud si ya toca, porque eso puede mandar WhatsApp) y dentro, sin efectos.
- **App:** `PedidoResource` del repartidor trae `cobro_conductor`, `version_ruta` y `modificacion_ruta`
  (`pendiente` y `por_confirmar`), también en `/conductor/sync`. `importe_envio` es lo que cobra: con
  envío gratis, solo lo que sumó el cambio; nunca lo que va por acuerdo.
- **Panel:** `PedidoResource` trae `nombre_contratante`, `telefono_contratante`, `version_ruta` y
  `modificacion_pendiente`. `PUT /pedidos/{pedido}` responde `USA_MODIFICAR_RUTA` con direcciones,
  coordenadas o precio distintos (RN-63); `telefono_contratante` se guarda en 10 dígitos.
- **Plantillas:** `php artisan whatsapp:crear-plantillas {slug}` ya manda las cuatro con sus botones;
  hay que correrlo por flotilla después de desplegar y esperar la aprobación de Meta.
- **Pruebas:** `tests/Feature/Tenant/ModificacionRutaTest.php` (29 casos), más el tope por tramo en
  `NavegacionTest`, la plantilla con botones en `WhatsappAvisosTest` y la tarifa del horario en
  `TarifaNocturnaTest`. Se quitaron las pruebas de la reubicación vieja (RN-64) y se probó que sus
  rutas ya no existen.

## 20. Cómo quedó (Etapa 2, Panel, 2026-12-16)

- **Interruptor:** `/me` y el inicio de sesión del Panel traen `modificar_ruta` (`ConfiguracionTenant::modificarRutaActiva()`).
  Con el interruptor apagado no aparece ningún botón, menú ni sección de esta spec.
- **Dónde se abre:** botón "Modificar ruta" / "Ver cambio de ruta" en el detalle del viaje, y menú en la gotita
  del repartidor en el mapa (una línea por cada viaje suyo que se pueda modificar). El espectador no lo ve.
  Estados: `sePuedeModificarRuta` y `sePuedeCambiarRecogida` en `frontend/src/lib/estadosPedido.ts` (RN-05/RN-06).
- **Pantalla (`ModificarRutaPanel.vue`):** mapa con recogida (verde) y entrega (roja) que se pueden arrastrar,
  ruta vigente en gris punteado y la propuesta en morado (`trazo_propuesto` del servidor); direcciones con
  autocompletar; motivo de 5 a 200 caracteres (también validado en el servidor); WhatsApp del solicitante solo
  si falta. "Recalcular ruta" manda solo los puntos que cambiaron; "Solicitar autorización" queda apagado hasta
  recalcular. Mientras espera: paso, cuenta regresiva, estado del mensaje (enviado/entregado/leído),
  "Confirmar acuerdo" con observaciones y "Retirar solicitud". Sigue los cambios en vivo con `pedido.modificacion`.
- **Arrastrar un marcador** cambia solo las coordenadas; el texto de la dirección no se actualiza (no se usa
  geocodificación inversa para no depender de otra API de Google).
- **Historial** plegable en el detalle del viaje (GET `/pedidos/{id}/modificaciones`), y caja "Cambio de ruta en
  espera" mientras hay una pendiente. Sin cliente registrado, el detalle muestra al solicitante.
- **Nueva entrega:** con cliente "Ninguno" aparecen "Nombre del solicitante" y "WhatsApp del solicitante" (opcionales).
- **Sección "Pendientes por cambios de ruta"** (`/{slug}/panel/cambios-de-ruta`, despachador y administrador):
  dos pestañas (cobros de acuerdos / ajustes a favor de repartidores), filtro Pendientes/Resueltos/Todos y botón
  para marcar como cobrado o saldado con observaciones. El contador del menú llega por el canal del Panel:
  `cambio-ruta.pendiente` ahora también sale en `tenant.{slug}.panel` con `por_resolver`.
- **Pruebas:** 3 casos nuevos en `ModificacionRutaTest` (motivo mínimo, contador en el canal del Panel,
  `modificar_ruta` en `/me`) y `estadosPedido.test.ts` en el frontend.

## 21. Cómo quedó (Etapa 4, app 1.7.0 vc 11, 2026-12-16)

- **Lógica sin pantalla** en `panda_expess/src/utils/cambioRuta.js` (probada con `node --test`):
  bloqueos (RN-49), aviso de espera (RN-50/RN-51), efecto de cada evento (RN-52), pantalla del cambio
  aplicado (RN-58), lo que se cobra (RN-30) y si el envío cambió (revisión de respaldo, §10).
- **Bloqueo:** la tarjeta y los botones deslizables detienen "Iniciar viaje a la entrega" (cambia la
  recogida) o "Entrega concluida" y "El comprador no pagó" (cambia la entrega) con el texto "Esperando
  autorización del cliente…"; el servidor lo revisa igual. Una solicitud vencida deja de bloquear en
  pantalla aunque el servidor no la haya cerrado.
- **Avisos:** discreto en la parte siempre visible del panel; "Espera instrucciones" fijo arriba, con la
  cuenta regresiva y "Llamar a la flotilla". No tapa la pantalla: el repartidor puede seguir llamando al
  receptor. El teléfono es el de la ficha de la flotilla (`tenants.telefono`), que el servidor manda en
  `modificacion_ruta.pendiente.telefono_flotilla`; sin teléfono no sale el botón.
- **Cambio aplicado:** pantalla fija con dirección nueva y anterior tachada, distancia y minutos,
  precios, lo que cobra y "La flotilla te debe" si hubo acuerdo. "Entendido" y "Actualizar navegación"
  llaman a `POST .../notificado`. "Actualizar navegación" solo aparece si cambió el punto al que va
  ahora (un cambio de entrega antes de recoger no pide otra ruta a la recogida). Con el mapa integrado
  cierra la guía y pide la ruta nueva; con Maps o Waze les manda el destino nuevo; con "Conozco el
  camino" solo cambia la tarjeta y el pin.
- **Cobro en la tarjeta:** con "Ya pagado", si el receptor aceptó pagar la diferencia, la entrega dice
  "Cobrar adicional al receptor $X" (`cobro_conductor.en_entrega`). Lo demás sigue igual: `importe_envio`
  ya viene sin lo que va por acuerdo.
- **Tiempo real y revisión al volver:** `pedido.modificacion` adelanta el bloqueo y relee el envío;
  `cambio-ruta.pendiente` avisa del ajuste y recarga "Mis ajustes". Al volver al frente, al tocar un push
  y en el sondeo de cada 10 s se relee el envío aunque ya haya uno en pantalla (también si cambió
  `version_ruta` o `modificacion_ruta`).
- **Mis ajustes:** Perfil → "Mis ajustes por cambios de ruta" (`/ajustes`): total pendiente y la lista,
  pendientes primero. Solo consulta.
- **Push:** el del cambio de ruta abre el viaje; el de los ajustes, "Mis ajustes". El servidor los manda
  en el canal "Avisos del viaje" (`avisos-viaje`).
- **Versión:** `android/app/build.gradle` 1.7.0 vc 11, con "Lleva: …" (`d1c567b`).
- **Pruebas:** `utils/__tests__/cambioRuta.test.js` y `avisosPush.test.js` en la app (236 en total);
  en el backend, el teléfono de la flotilla y el canal del push en `ModificacionRutaTest`.

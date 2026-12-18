# SPEC-031 — Pedidos por WhatsApp

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-031 |
| Módulo | Pedidos / Canal WhatsApp |
| Versión | 1.8 |
| Estado | Aprobada el 2026-11-05; reescrita el 2026-12-14 (D23, conversación más humana; RN-64, qué se envía; D24, preguntas frecuentes en spec 042); 1.2 del 2026-12-14: D25, el aviso de repartidor asignado lleva el enlace de seguimiento de la spec 043; 1.3 del 2026-12-15: D26, pedidos programados por WhatsApp para hoy o mañana (RN-65 a RN-71); 1.4 del 2026-12-15: D27, códigos de promoción de envío gratis (spec 044); 1.5, reescrita el 2026-12-15: D28, el bot no insiste cuando el cliente se despide (RN-62, RN-63, RN-77); 1.6 del 2026-12-15: D29, tarifa nocturna (spec 045, RN-78 a RN-80); 1.7 del 2026-12-17: D30, aviso por WhatsApp a quien recibe (RN-81 a RN-89); 1.8 del 2026-12-17: D31, bandeja nueva "WhatsApp IA" con pestañas, no leídos y archivos (spec 047, RN-90 a RN-99) |
| Rama | `pedidos-whatsapp` |
| Depende de | SPEC-006 (pedidos y máquina de estados), SPEC-020 (ofertas), SPEC-022 (cambios sobre envío), SPEC-025 (TEST/LIVE), SPEC-030 (comisiones) |

---

> **Estados:** esta spec propone cambios a la máquina de estados de `tenant/006-crud-pedidos.md`, que sigue siendo la fuente única. La etapa 3 los lleva allá antes de programarlos.

> **Nombres:** las clases, tablas y estados nuevos son propuestas y pueden cambiar al programarlos.

## 1. Objetivo

Que el cliente de una flotilla pida un envío escribiendo al número de WhatsApp de esa flotilla. La IA interpreta el mensaje, Laravel valida y calcula la tarifa, el cliente confirma y el pedido entra al flujo actual de creación, despacho y app.

## 2. Alcance

**Incluye:**

- Un número de WhatsApp Business por flotilla.
- Mensajes de texto, ubicación compartida y botones.
- Registro automático de clientes nuevos.
- Pedidos "lo antes posible".
- *Versión 1.3 (D26):* pedidos programados para hoy o mañana, dentro de las 24 horas siguientes (RN-65 a RN-71).
- Las tres `modalidad_pago`, con cobro de producto contra entrega.
- Lo que el repartidor debe entregar y cobrar, visible en la app.
- El regreso del paquete cuando el comprador no paga.
- Avisos de estado al cliente.
- Bandeja de conversaciones en el Panel, con respuesta básica del despachador.
- *Versión 1.4 (D27):* códigos de promoción de envío gratis (RN-72 a RN-76; detalle en spec 044).

**No incluye:**

- Notas de voz.
- Pedidos agendados por WhatsApp. *Versión 1.3:* ya se incluyen los de hoy y mañana (D26); siguen fuera los de más de 24 horas, porque sus avisos necesitarían plantillas.
- Una app aparte para despachadores.
- Cambios en `gps-service/` o en el motor de ofertas.
- Cobros en línea. El sistema registra importes, no mueve dinero.

## 3. Decisiones acordadas

| # | Decisión |
|---|---|
| D1 | El cliente ve un resumen con el precio y confirma antes de crear el pedido |
| D2 | Un cliente desconocido se registra solo y se atiende de inmediato |
| D3 | Con la flotilla en TEST, el bot no crea pedidos y avisa que el servicio no está disponible |
| D4 | Los números se conectan a mano al principio; la conexión automática de Meta llega en la etapa 8 |
| D5 | La IA es Claude, con su SDK oficial de PHP. El paquete queda aprobado para instalarse en la etapa 5 |
| D6 | Los despachadores pueden responder desde el Panel en la primera versión |
| D7 | Primera versión solo "lo antes posible" |
| D8 | El bot determina quién paga el envío y si hay un cobro de producto |
| D9 | En contra entrega, el repartidor adelanta el importe del producto al recoger |
| D10 | Si el comprador no paga, el vendedor devuelve el adelanto, paga el envío y una tarifa de regreso, y recupera su paquete |
| D11 | La tarifa de regreso es el 30% del envío |
| D12 | La tarifa de regreso es para el repartidor. La comisión de la flotilla sigue calculándose solo sobre el envío |
| D13 | El texto de los mensajes se borra a los 90 días. El pedido se conserva |
| D14 | Si el vendedor no paga lo que debe por un regreso, se marca como inactivo hasta que pague |
| D15 | Un regreso genera comisión sobre el envío y consume 1 viaje de la flotilla |
| D16 | Conversación mixta en tono amable y familiar: cuando el cliente quiere enviar algo, el bot pide los datos principales en una lista corta, y después pregunta de uno en uno solo lo que falte. Un saludo solo se contesta como saludo (D23). Se eligió sobre "una pregunta a la vez" porque Meta cobra los mensajes del negocio desde octubre de 2026 (2026-11-09) |
| D17 | Las preguntas del pedido, el resumen, el precio, el folio y los avisos salen de frases fijas con varias versiones al azar. La IA solo redacta la reacción corta de D23 |
| D18 | El pedido a medias se guarda en una hoja (`whatsapp_solicitudes`); la IA recibe la hoja y el mensaje nuevo, no todo el chat |
| D19 | Los pedidos de WhatsApp avisan con texto normal dentro de las 24 horas. Los del Panel avisan solo "repartidor asignado" y "entregado", con plantilla de utilidad, si el cliente aceptó avisos (2026-11-09) |
| D20 | Las plantillas las da de alta un comando, con el texto exacto que usa el código |
| D21 | El permiso para avisos se guarda en el cliente, con fecha y quién lo marcó |
| D22 | La bandeja de conversaciones del Panel se actualiza por el canal en tiempo real que ya usa el Panel |
| D23 | Punto medio para que el bot suene humano (2026-12-14): la IA escribe una reacción corta a lo que dijo el cliente (un saludo, un "espérame", un "¿cómo estás?") y el bot la pone antes de su frase fija. La reacción viene en la misma llamada de la extracción, sin costo ni demora extra. Se eligió sobre "la IA redacta todo" porque la IA nunca toca dinero ni promesas, y sobre "solo más frases fijas" porque no se adapta a lo que dice el cliente |
| D24 | Preguntas frecuentes (2026-12-14): la IA elige en la misma llamada cuál pregunta del archivo hizo el cliente y el bot contesta el texto fijo de esa respuesta; después retoma el pedido. Detalle en spec tenant/042 |
| D25 | Seguimiento por enlace (2026-12-14, versión 1.2): el aviso de "repartidor asignado" de un pedido de WhatsApp sale como mensaje con el botón **Ver mi envío**, el enlace escrito y el enlace "Avísale a quien recibe". Ya no es texto simple y nunca lleva el teléfono del repartidor. Detalle en spec tenant/043 |
| D26 | Pedidos programados (2026-12-15, versión 1.3): si el cliente dice para cuándo quiere el envío ("hoy a las 11", "mañana a las 4 de la tarde"), la IA lo extrae en la misma llamada y el pedido se crea programado, con las reglas de la app de clientes (spec 035, RN-28). Si no dice nada, el pedido es "lo antes posible": el bot no agrega la pregunta "¿para cuándo?". El límite es hoy o mañana y dentro de las 24 horas siguientes, porque los avisos de estado van como texto normal y solo salen con la ventana de 24 horas abierta (D19). Más allá harían falta plantillas aprobadas por Meta. *Nota (spec 042 v1.5, 2026-12-16):* la respuesta frecuente `agendar` ya invita a programar para hoy o mañana (antes decía "solo lo antes posible") |
| D27 | Promociones (2026-12-15, versión 1.4): el cliente escribe un código de envío gratis ("PANDA04") y sus envíos siguientes salen en $0 hasta gastar los de la promoción. El servidor reconoce el código por texto exacto antes de la IA; la IA nunca decide si hay código ni toca el precio. `importe_envio` sigue guardando la tarifa normal; lo gratis vive en la promoción. Detalle en spec tenant/044 |
| D28 | Despedida (2026-12-15): cuando el cliente se despide o deja el envío para después ("cuando lo ocupe lo pido", "suerte"), el bot solo se despide, sin volver a la pregunta del pedido. Antes la charla siempre terminaba con la pregunta pendiente (RN-62) y el bot sonaba insistente: "Aquí estamos cuando lo necesites… ¿Qué vamos a enviar?". La IA lo distingue con una intención propia en la misma llamada, sin costo extra (RN-77) |
| D29 | Tarifa nocturna (2026-12-15, versión 1.6): si la flotilla la tiene encendida, el bot cotiza con ella según la hora del envío y lo dice en el resumen. Un precio cotizado se respeta 5 minutos aunque cambie el horario; después, si cambió, se vuelve a cotizar. Detalle en spec tenant/045 |
| D30 | Aviso a quien recibe (2026-12-17, versión 1.7): cuando el envío pasa a "en camino", la flotilla le escribe a quien recibe con una plantilla de utilidad de Meta: quién le manda el paquete, el repartidor y el folio, y cómo darse de baja. Vale para envíos del Panel, de WhatsApp y de la app. Solo con el interruptor de la flotilla encendido, que llega apagado. Se aparta de la spec 043 (D-07), que había elegido no escribirle a nadie que no le escribió: ahora la flotilla lo decide, sabiendo que Meta cobra cada aviso y que quien recibe no dio permiso (por eso siempre puede escribir BAJA). Se eligió "en camino" sobre "repartidor asignado" porque antes de que el repartidor traiga el paquete no hay nada que esperar |
| D31 | Bandeja nueva (2026-12-17, versión 1.8, spec 047): la bandeja pasa a un panel "WhatsApp IA" que se abre desde el ícono de WhatsApp de la barra superior, en cualquier pantalla, con minimizar y agrandar, pestañas Activos / En espera / Cerradas y mensajes no leídos por conversación. Desde ahí se mandan imágenes y documentos (clip, pegar con Ctrl+V y arrastrar), y las imágenes que manda el cliente se ven. La pantalla "Conversaciones" se borra. Enter envía y el cursor regresa al campo, como en WhatsApp Web |

## 4. Reglas del dinero

### Campos

| Situación | `modalidad_pago` | `importe_envio` | `importe_cobro` |
|---|---|---|---|
| Quien recibe paga el envío | `RECEPTOR_PAGA_ENVIO` | Tarifa | 0 |
| Quien envía paga el envío | `REMITENTE_PAGA_ENVIO` | Tarifa | 0 |
| Contra entrega | `RECEPTOR_PAGA_ENVIO_PRODUCTOS` | Tarifa | Precio del producto |

### Reglas

- **RN-01.** `importe_envio` lo calcula siempre el servidor con la misma fórmula y el mismo redondeo que el Panel: `banderazo + max(0, km − km_incluidos) × km_adicional`, redondeado a múltiplo de $5 (baja si pasa menos de $1.50 del múltiplo inferior, sube desde $1.50) con mínimo de $5 (spec 006, "Redondeo del total a múltiplos de $5"), con la distancia por calles. Nunca lo fija la IA.
- **RN-02.** Si no se obtiene una ruta real, no se cotiza. La línea recta de `RutaService` no sirve para cobrar.
- **RN-03.** `importe_cobro` sale del mensaje del cliente, y el cliente lo confirma en el resumen.
- **RN-04.** Si no queda claro quién paga o cuánto, el bot pregunta. No supone.
- **RN-05.** `pago_extra` no se usa aquí: es para cambios de destino (SPEC-022).
- **RN-06.** El caso "quien envía paga el envío y al destinatario se le cobra un producto" no se admite en esta versión. El bot lo pasa a un despachador.
- *Versión 1.4 (D27):* con una promoción de envío gratis, `importe_envio` sigue siendo la tarifa (RN-01) y el envío no se le cobra a quien lo pague en cualquiera de las tres modalidades. En un regreso, el vendedor devuelve el adelanto y paga la tarifa de regreso (sobre la tarifa normal), pero no el envío (D10 cambia solo para estos pedidos). Ver spec 044, RN-23.

### Lo que debe mostrar la app

| Momento | Quien recibe paga | Quien envía paga | Contra entrega ($300 + $50) |
|---|---|---|---|
| Oferta | Envío $50, cobra al receptor | Envío $50, ya pagado | Envío $50, "Debes entregar $300 al recoger" |
| Recogida | Sin dinero | Sin dinero | "Entrega $300 al vendedor" |
| Entrega | "Cobrar $50" | "Nada que cobrar" | "Cobrar $350" |

La regla vive en `src/utils/dineroViaje.js` de `panda_expess`. `PedidoOfertaResource` envía `importe_cobro` para avisar antes de aceptar. "Pago estimado" sigue mostrando `importe_envio`, porque es lo que gana el viaje, no lo que se cobra.

### Comprador que no paga

Solo aplica a `RECEPTOR_PAGA_ENVIO_PRODUCTOS`. Con producto de $300 y envío de $50:

| Concepto | Importe |
|---|---|
| Devuelve el adelanto | $300 |
| Envío | $50 |
| Tarifa de regreso (30% del envío) | $15 |
| **El vendedor paga al repartidor** | **$365** |

- **RN-07.** La tarifa se guarda en el pedido al iniciar el regreso. Un cambio posterior del porcentaje no la altera.
- **RN-08.** Al cerrar el regreso se genera la comisión sobre `importe_envio`, igual que en SPEC-030, y se consume 1 viaje del tenant, porque el viaje sí se realizó.
- **RN-09.** El resumen de cada pedido contra entrega avisa de esta regla antes de confirmar.
- **RN-10.** El sistema registra lo que debe pagar el vendedor, pero no obliga a pagarlo. Si no paga, el cliente se marca como `Inactivo` hasta que pague (RN-15).

### Cambio a los estados

| Desde | Hacia | Quién | Cuándo |
|---|---|---|---|
| `ARRIBADO_A_ENTREGA` | `EN_REGRESO` | Conductor | El comprador no pagó |
| `EN_REGRESO` | `DEVUELTO` (final) | Conductor | Entregó el paquete al vendedor y recibió el pago |

`INCIDENCIA` se conserva para emergencias, también durante el regreso: cierra sin comisión ni consumo de viaje. Si el vendedor no paga, el despachador la usa y marca al cliente como `Inactivo` desde Clientes (D14). Ninguno de los dos pasos es automático.

En el mapa, el regreso dibuja la línea del comprador al vendedor. El servicio GPS no cambia: sigue rastreando hasta el estado final. En regreso no se puede reprogramar ni cambiar el destino. En TEST, el simulador no mueve al conductor durante el regreso.

Durante el regreso, la app ofrece llamar al vendedor con `telefono_vendedor`, que solo se envía en `EN_REGRESO`. Si el pedido no tiene un cliente con teléfono, no hay botones de contacto.

La tarifa de regreso se cobra en efectivo al vendedor. En Prepago aparece en el monedero del conductor; en Comisión no entra a su cuenta con la flotilla (D12).

## 5. Flujo

```text
Cliente en WhatsApp
      │
Meta Cloud API
      │
Webhook: firma válida → phone_number_id → tenant activo
      guarda el mensaje (id único) → responde 200
      │
Job en la cola "whatsapp", con tenancy iniciada
      │
IA: extrae campos y una reacción corta (D23)
      │
Laravel valida cliente, coordenadas, cobertura, tarifa y ambiente
      │
  ┌───┴──────────────┐
Falta algo          Completo → resumen con botones
  │                       │
Pregunta o pasa      El cliente confirma
a una persona             │
                     CreacionPedidoService
                          │
                     Flujo actual: ofertas → app → repartidor
```

## 6. Reglas de negocio del canal

### Clientes

- **RN-11.** Quien escribe es el cliente y queda en `id_cliente`. Quien recibe va en `nombre_solicitante` y `telefono_solicitante`, porque esos campos guardan al destinatario desde SPEC-006.
- **RN-12.** La conversación se identifica con el `user_id` de Meta (BSUID), no con el teléfono. Meta puede omitir el teléfono si el usuario adoptó un nombre de usuario.
- **RN-13.** Si el teléfono llega, se normaliza a E.164 y se busca al cliente. Si no llega, el bot lo pide antes de registrarlo.
- **RN-14.** El nombre del cliente nuevo se le pregunta. No se copia del perfil.
- **RN-15.** Un cliente `Inactivo` no crea pedidos y el bot le ofrece hablar con la flotilla.

### Validaciones antes del resumen

- **RN-16.** Recogida y entrega deben tener coordenadas. Se prefiere la ubicación compartida o una dirección guardada, y nunca se adivina.
- **RN-17.** Ambos puntos deben caer en la cobertura (`ZonaServicio::cubrePunto`). Sin polígonos, todo punto se considera cubierto.
- **RN-18.** Con la flotilla en TEST o con el tenant no activo, no se crea el pedido.

### Confirmación y duplicados

- **RN-19.** El resumen usa botones "Confirmar", "Corregir" y "Cancelar". Meta admite un máximo de 3.
- **RN-20.** El pedido se crea solo al pasar la solicitud a confirmada, con bloqueo y una relación única solicitud-pedido. Dos confirmaciones crean un solo pedido.
- **RN-21.** Cada mensaje de Meta se guarda con su id único. Un reintento no se procesa dos veces.

### IA

- **RN-22.** La IA hace una sola llamada con salida por esquema y sin herramientas. No fija precios ni crea pedidos. La reacción corta de D23 viene en esa misma llamada.
- **RN-23.** El texto del cliente es dato no confiable. Lo que devuelva la IA se vuelve a validar en Laravel.
- **RN-24.** Una negativa, una respuesta cortada, un fallo o un caso ambiguo se responde con una pregunta o pasa a una persona. La conversación nunca queda en silencio.
- **RN-25.** El bot atiende solo pedidos de esa flotilla.

### Política de Meta

- **RN-26.** Siempre debe existir una vía clara para hablar con una persona. Meta la exige al automatizar respuestas.
- **RN-27.** Fuera de las 24 horas solo se envían plantillas aprobadas, de utilidad y sin promociones. Desde D19, un aviso de un pedido de WhatsApp con la ventana cerrada no se manda.
- **RN-28.** Los avisos de estado requieren permiso del cliente (D21) y respetan la baja (RN-51).
- **RN-29.** El bot nunca pide números completos de tarjeta, de cuenta bancaria o de identificación.

### Retención y consumo

La meta de capacidad es de 1,000 conversaciones al día por flotilla (40 por repartidor × 25 repartidores). Es una meta, no un volumen actual. Con unos 10 mensajes por conversación equivale a unos 300 MB al mes, según una estimación por medir con datos reales.

- **RN-30.** Un proceso diario borra el texto de los mensajes con más de 90 días. El pedido, la solicitud y la auditoría se conservan.
- **RN-31.** Los avisos de enviado, entregado y leído actualizan el estado del mensaje. No crean filas nuevas.
- **RN-32.** Los botones y las ubicaciones compartidas no llaman a la IA.
- **RN-33.** El modelo se elige con un conjunto de mensajes reales, empezando por Haiku 5.5. Se sube de modelo solo si no alcanza la precisión acordada.
- **RN-34.** Si el cliente manda varios mensajes antes de que el bot conteste, recibe una sola respuesta. Desde la etapa 6 el bot ya no junta varias preguntas en un mensaje (D16).

### Conversación (etapa 6)

- **RN-35.** Si el primer mensaje es solo un saludo o charla, el bot contesta el saludo con naturalidad y pregunta en qué puede ayudar; no manda la lista. Cuando el cliente dice que quiere enviar algo sin dar datos, el bot contesta con una lista corta de lo que necesita. Después pregunta lo que falta de uno en uno, en este orden: qué se envía (RN-64), nombre de quien recibe, dirección de entrega, teléfono de quien recibe, dirección de recogida, quién paga el envío, si hay que cobrar un producto y, en ese caso, cuánto. Lo que el cliente ya dijo se salta, aunque lo diga todo en un mensaje.
- **RN-36.** El primer mensaje de la conversación saluda según la hora de operación (`app.timezone_operacion`): buenos días, buenas tardes o buenas noches. Si el cliente ya saludó, el bot le devuelve el saludo con la reacción de D23 en lugar de un saludo fijo, sin saludar dos veces.
- **RN-37.** Siempre se pregunta si hay que cobrar un producto. No se supone que no.
- **RN-38.** Cada dato se anota en la hoja del pedido. Una dirección se guarda ya ubicada y no se vuelve a geocodificar mientras no cambie.
- **RN-39.** A quien escribe por primera vez se le registra como cliente con el teléfono de su WhatsApp, y antes del resumen se le pregunta su nombre (RN-13, RN-14).
- **RN-40.** Si el cliente tiene direcciones guardadas, al preguntar la recogida el bot ofrece la más reciente.
- **RN-41.** Cuando el bot pregunta una dirección, una ubicación compartida la responde. No pasa por la IA (RN-32).
- **RN-42.** El resumen completo, con precio y botones, aparece una sola vez, al final. Empieza con qué se envía.
- **RN-61.** La reacción de D23 es opcional y corta: a lo más 120 caracteres y una sola oración o dos. El servidor la descarta si trae cifras, el signo `$`, un enlace, o si promete tiempos, precios o disponibilidad; entonces el bot usa solo su frase fija. Nunca reemplaza una pregunta del pedido, el resumen ni los botones.
- **RN-62.** Cuando el mensaje no trae datos (un "ok", "espérame", "¿cómo estás?"), el bot reacciona a eso y vuelve a la pregunta pendiente con otras palabras. Nunca manda dos veces seguidas el mismo texto: elige una versión que no venga en sus dos últimos mensajes, para no alternar entre dos, y si la frase tiene una sola versión, la antecede con "Sin prisa 🙂", "Aquí sigo." o "Cuando puedas.". Si el cliente se despide, no se retoma la pregunta: aplica RN-77.
- **RN-63.** La IA distingue la intención `saludo_o_charla` de `despedida` (RN-77) y de `otra`. Un saludo, una charla o una despedida no cuentan como "no te entendí" (RN-24). Desde spec 042 también distingue `pregunta_no_frecuente` y devuelve el `id` de la pregunta frecuente que hizo el cliente.
- **RN-64.** Qué se envía es obligatorio (2026-12-14): el bot no muestra el resumen sin ese dato. Es la primera pregunta de RN-35 ("¿Qué vamos a enviar?") y se salta si el cliente ya lo dijo. La IA lo extrae en la misma llamada, como texto breve con las palabras del cliente; el servidor lo recorta a 150 caracteres y lo guarda en la hoja y luego en `pedidos.descripcion_paquete` (spec 006).
- **RN-77.** Despedida (D28). La IA marca la intención `despedida` cuando el cliente cierra la plática o deja el envío para después: "cuando lo ocupe lo pido", "luego te escribo", "suerte", "bye", "gracias, es todo". Un "ok" o un "gracias" a media plática sigue siendo `saludo_o_charla` (RN-62). Ante una despedida:
  - El bot contesta solo la reacción de D23, sin pregunta del pedido y sin recordar los botones del resumen. Si no hay reacción, usa la frase fija `despedida` ("¡Con gusto! Aquí estamos cuando lo necesites 🏍️" y otras versiones).
  - Sin pedido a medias, la hoja no se guarda. Con un pedido a medias o con el resumen en pantalla, la hoja se conserva: si el cliente vuelve antes de 2 horas sigue donde iba, y si no, se descarta sola (RN-45).
  - Si el mensaje trae datos, se anotan y el bot contesta sin pregunta. Si con ellos la hoja queda completa, manda el resumen. Los avisos de un dato (dirección no encontrada, fuera de cobertura) sí se mandan.
  - Si trae una pregunta frecuente, se contesta sin la pregunta de cierre (spec 042, RN-04).
- **RN-43.** "Corregir" pregunta qué se cambia; el cliente lo escribe con sus palabras y la IA actualiza la hoja. "Cancelar" descarta la hoja, y el siguiente mensaje empieza de cero.
- **RN-44.** Al confirmar se crea el pedido "lo antes posible" con `CreacionPedidoService`, y el bot contesta con el folio. Con la flotilla en TEST, el bot avisa que el servicio no está disponible y no lo crea (D3).
  - *Versión 1.3 (D26):* si la hoja trae hora, el pedido se crea programado (RN-68) y la respuesta con el folio dice para cuándo quedó.
- **RN-45.** Una hoja sin actividad durante 2 horas se descarta.
- **RN-46.** Después de crear el pedido, el bot no avisa los cambios de estado. Eso es la etapa 7.

### Programados (versión 1.3, D26)

- **RN-65.** La IA extrae para cuándo es el envío en la misma llamada de la extracción (RN-22), como fecha y hora en la hora de operación (`app.timezone_operacion`). Recibe la fecha, el día de la semana y la hora actuales de operación para entender "hoy", "mañana", "a las 11" o "en dos horas". Si el cliente no dice nada de hora, el campo queda vacío y el pedido es "lo antes posible".
- **RN-66.** Si el cliente da una hora vaga ("en la tarde", "al rato", "temprano"), la IA lo marca como vago y el bot pregunta la hora exacta, como cualquier dato que falta (RN-35). La hora se pregunta solo en ese caso; nunca en todos los pedidos.
- **RN-67.** Laravel valida la hora antes del resumen y otra vez al confirmar (RN-23):
  - al menos 30 minutos después de ahora;
  - hoy o mañana, y `hora_desde` + la ventana a no más de 24 horas de ahora (D26);
  - dentro de `horario_atencion` de la flotilla; sin horario configurado, la flotilla atiende las 24 horas (spec 035, RN-29).
  Si no cumple, el bot dice por qué con palabras sencillas ("Esa hora ya pasó", "Necesito al menos media hora", "A esa hora no estamos dando servicio; atendemos de 9:00 a 20:00") y pregunta otra hora. Si al confirmar ya no cumple (el cliente tardó en confirmar), no se crea el pedido y se pregunta otra hora.
- **RN-68.** El pedido programado se crea con `fecha_servicio` = el día elegido, `lo_antes_posible = false`, `hora_desde` = la hora elegida y `hora_hasta` = `hora_desde` + `ventana_programado_min` de la flotilla (60 por defecto, spec 035). Se publica 15 minutos antes de `hora_desde` con el comando de los agendados (spec 024); no hay publicación propia del canal.
- **RN-69.** El resumen (RN-42) muestra la hora después de qué se envía: "Programado para hoy a las 11:00" o "para mañana a las 16:00". El precio se calcula igual que en un pedido "lo antes posible".
- **RN-70.** "Corregir" también cambia o quita la hora ("mejor que sea ya" vuelve el pedido a "lo antes posible"). Después de confirmar, cambiar la hora o cancelar lo hace el despachador desde el Panel (spec 022), como en cualquier otro pedido.
- **RN-71.** La hoja guarda la fecha y la hora elegidas en `whatsapp_solicitudes` (`fecha_servicio`, `hora_desde`, nulas para "lo antes posible"). Una hoja sin actividad se sigue descartando a las 2 horas (RN-45), aunque la hora elegida sea posterior.

**Cómo quedó la versión 1.3** (2026-12-15):

- La IA devuelve `cuando` (`ya`, `programado`, `vago` o `no_dicho`), `fecha` (AAAA-MM-DD) y `hora` (HH:MM). Recibe `<ahora>` en el mensaje, no en las instrucciones, para que estas no cambien cada minuto. Una fecha u hora mal formada se trata como vaga.
- Además de `fecha_servicio` y `hora_desde`, la hoja tiene `pide_hora`: cuando la hora es vaga o no se puede, el bot pregunta la hora antes que cualquier otro dato.
- Una hora de 1 a 7 sin "de la mañana" se entiende de la tarde.
- La ventana usa `HorarioAtencion::ventanaMinutos()` y se corta en 23:59, como en la app de clientes. Los 30 minutos mínimos son los de `CotizacionApp::MINUTOS_MINIMOS_PROGRAMADO`.
- Pruebas: `tests/Feature/WhatsappAsistenteTest.php` (bloque "pedidos programados").

### Avisos (etapa 7a)

- **RN-47.** Un pedido creado por WhatsApp avisa a quien lo pidió cuando: se asigna repartidor (con su nombre), va en camino a entregar, se entrega, se cancela o cierra por incidencia, y, en contra entrega, cuando va de regreso y cuando se devuelve. "Llegó a recoger" y "llegó a entregar" no se avisan.
  - *Versión 1.2 (D25):* el aviso de repartidor asignado lleva el enlace de seguimiento, con las reglas de la spec 043 (RN-17, RN-18). Los demás avisos no cambian.
- **RN-48.** Esos avisos van como texto normal y solo si la ventana de 24 horas está abierta (D19).
- **RN-49.** Un pedido del Panel avisa "repartidor asignado" y "entregado" con plantilla de utilidad, solo si tiene un cliente con teléfono que aceptó avisos. Los demás momentos no se avisan.
- **RN-50.** El permiso se guarda en el cliente con la fecha y quién lo marcó (D21). En el Panel lo marca un usuario en la ficha del cliente; por WhatsApp queda marcado al confirmar el primer pedido, porque el resumen dice "Te aviso por aquí cómo va tu envío. Si no quieres avisos, escribe BAJA".
- **RN-51.** Escribir "BAJA" apaga los avisos de ese cliente, y el bot lo confirma. "ALTA" los vuelve a activar. El bot sigue contestando cuando el cliente escribe. Ninguna de las dos pasa por la IA.
- **RN-52.** Un aviso se manda desde la cola `whatsapp`, nunca dentro del cambio de estado: si Meta falla, el despacho no se entera.
- **RN-53.** `php artisan whatsapp:crear-plantillas {slug} --waba={id}` da de alta las plantillas en la cuenta de WhatsApp del número de la flotilla y muestra si Meta ya las aprobó (D20). El identificador de la cuenta se guarda y las siguientes veces basta el slug. Un aviso con una plantilla sin aprobar no se manda y queda en la bitácora.

**Cómo quedó la etapa 7a** (2026-11-09):

- El aviso sale del `PedidoObserver` en cada cambio de estado y corre en el job `AvisarEstadoPedido`. Cada momento se registra en `whatsapp_avisos` como enviado, omitido o fallido, y no se repite.
- Un envío en TEST no avisa a nadie.
- El texto de las plantillas vive en `PlantillasWhatsapp` (`pedido_asignado_v1`, `pedido_entregado_v1`). Cambiar un texto obliga a cambiar el nombre, porque Meta vuelve a revisarla.
- Un aviso queda en la conversación del cliente, si existe, pero no cuenta como respuesta a lo que escribió ni como última pregunta para la IA.
- En la ficha del cliente, la casilla solo se envía si alguien la cambia, para que editar otro dato no registre un permiso que nadie decidió.
- "STOP" también funciona como "BAJA".

### Aviso a quien recibe (versión 1.7, D30)

- **RN-81.** Cuando un envío pasa a `EN_CAMINO`, se avisa a quien recibe (`telefono_solicitante`; el nombre interno engaña, spec 046) con la plantilla de utilidad `recibe_en_camino_v1`. Vale para cualquier origen: Panel, WhatsApp y app de clientes. Es el único momento que se le avisa.
- **RN-82.** Solo si la flotilla tiene encendido el interruptor **"Avisar por WhatsApp a quien recibe"** (Configuración, pestaña **WhatsApp**; lo cambia el administrador de la flotilla con `PUT /configuracion/avisar-quien-recibe`, que queda en la auditoría). Llega apagado en todas las flotillas.
- **RN-83.** No se manda, y queda en la bitácora como omitido con su motivo, cuando: la flotilla no tiene número de WhatsApp conectado; el teléfono de quien recibe no da 10 dígitos (`TelefonoMexicano::diezDigitos`); es el mismo teléfono que el del cliente, el del solicitante ocasional (`telefono_contratante`) o el de quien pidió por WhatsApp o la app, porque esa persona ya recibe sus avisos; o ese teléfono está dado de baja (RN-85).
- **RN-84.** La plantilla dice quién manda el paquete, la flotilla, el repartidor y el folio, y termina con "Si no quieres estos avisos, responde BAJA". Variables, en orden: nombre de quien recibe, quién envía, nombre de la flotilla, nombre del repartidor, folio. Quién envía es el nombre del cliente; si no hay cliente, el del solicitante ocasional; si tampoco, el nombre de la flotilla. Si falta el nombre de quien recibe, va "👋", porque Meta no acepta variables vacías. Ejemplo: *"Hola Ana, Café Luna te manda un paquete con Moto Panda. Juan ya va en camino a entregártelo. Folio 1520. Si no quieres estos avisos, responde BAJA."* No lleva el enlace de seguimiento de la spec 043.
- **RN-85.** Un "BAJA" (o "STOP") de un teléfono lo agrega a la lista de bajas de avisos a quien recibe de esa flotilla, además de lo que ya hace RN-51 si ese teléfono es un cliente. "ALTA" lo quita de la lista. El bot confirma con las frases de siempre.
- **RN-86.** El aviso se registra en `whatsapp_avisos` con el momento `receptor_en_camino`, distinto de los momentos de quien manda, para que no se estorben y no se repita aunque el envío vuelva a pasar por "en camino" (por ejemplo, tras cambiar de repartidor). La tabla no cambia.
- **RN-87.** Sale de la cola `whatsapp` como los demás avisos (RN-52). Si Meta lo rechaza (por ejemplo, el número no usa WhatsApp), queda como fallido en la bitácora y el envío sigue igual.
- **RN-88.** El aviso queda en la conversación de ese teléfono si ya existe. Si no existe, no se crea: WhatsApp identifica a cada persona con un número propio que no siempre es el teléfono (por ejemplo `521…` contra `52…`), y crearla con el teléfono podría duplicar la conversación cuando conteste. Si contesta, su conversación se crea sola, como la de cualquiera que escribe. Como los demás avisos, no cuenta como respuesta ni como última pregunta para la IA. Si quien recibe contesta, lo atiende el bot como a cualquier persona que escribe.
- **RN-89.** Costo: Meta cobra cada plantilla de utilidad que sale fuera de una conversación abierta. Se manda siempre como plantilla, aunque quien recibe tenga abierta la ventana de 24 horas, para que el texto sea siempre el aprobado.
- Componentes: `PlantillasWhatsapp` (plantilla `recibe_en_camino_v1`, que también da de alta `whatsapp:crear-plantillas`), `AvisarEstadoPedido` (momento nuevo), tabla nueva `whatsapp_bajas_receptor` en la base del tenant (teléfono de 10 dígitos único, fecha), el campo del interruptor en la configuración de la flotilla con su casilla en `ConfiguracionView.vue`, y el manejo de BAJA/ALTA en `ConversacionWhatsappService`.

### Bandeja (etapa 7b)

- **RN-54.** La bandeja la ven el administrador de la flotilla y los despachadores. Está en dos lugares con el mismo contenido: la pantalla "Conversaciones" y, dentro del Panel, el panel de chat que se abre con la pestaña de WhatsApp de la derecha, debajo de la de la flotilla (spec 032, paso 3). Así el despachador tiene el chat a la vista sin dejar el mapa. *(1.8: un solo lugar, el panel "WhatsApp IA"; ver RN-90.)*
- **RN-55.** La lista se ordena por el último mensaje y se actualiza sola (D22). Las conversaciones donde el cliente pidió una persona aparecen marcadas, y tanto el menú como la pestaña de WhatsApp muestran cuántas esperan. *(1.8: lo muestran el ícono de WhatsApp de la barra superior y el encabezado del panel.)*
- **RN-56.** Al abrir una conversación se ve todo el historial: textos, ubicaciones como enlace al mapa, botones pulsados y avisos, con el folio del pedido si lo tiene. Un texto de más de 90 días aparece como "(texto borrado)".
- **RN-57.** Desde la bandeja se contesta con texto *(1.8: y con archivos, RN-95)*, solo dentro de las 24 horas. Fuera de la ventana, el campo se bloquea y explica por qué.
- **RN-58.** Cuando una persona contesta, el bot se pausa 2 horas en esa conversación. "Devolver al bot" lo reactiva antes. *(Nota del 2026-12-18: en la bandeja "WhatsApp IA" el botón se llama "Volver al bot" y está a la vista justo debajo del encabezado de la conversación mientras el bot está en pausa; spec 047, D-43.)*
- **RN-59.** "Quiero hablar con alguien" marca la conversación, pausa el bot y deja el teléfono de la flotilla, por si nadie ve la bandeja.
- **RN-60.** No hay sonido ni notificaciones push; solo el contador del menú y de la pestaña de WhatsApp. *(1.8: el del ícono de la barra superior y el del panel.)*

**Cómo quedó la etapa 7b** (2026-11-10):

- La bandeja vive en `/{slug}/panel/conversaciones` y la atiende `WhatsappBandejaController`. Muestra las 50 conversaciones con movimiento más reciente y, de cada una, los últimos 200 mensajes.
- La bandeja es un componente, `BandejaWhatsapp.vue`, que usan la pantalla de Conversaciones (lista y chat lado a lado) y el panel de chat del Panel (`ChatWhatsappPanel.vue`, 26rem a la derecha). En el panel va en una sola columna: la lista y, al tocar una conversación, el chat con "← Volver". El panel monta la bandeja la primera vez que se abre, para no pedir la lista a quien nunca lo abre.
- El contador de las que esperan vive en un store (`bandejaWhatsapp`), con una sola suscripción para el menú y la pestaña.
- El aviso en tiempo real va por un canal nuevo, `tenant.{slug}.panel`, que solo autoriza a AdminCliente y Despachador. No usa el de conductores porque ese lo escucha la app de cada repartidor. El aviso solo trae el id de la conversación y el contador; el Panel vuelve a pedir el texto.
- Con el bot en pausa, "BAJA" y "ALTA" siguen contestándose (RN-51); lo demás queda en la bandeja sin respuesta.
- "Quiero hablar con alguien" también pausa el bot 2 horas. Contestar desde la bandeja quita la marca; "Devolver al bot" quita la marca y la pausa.
- Cada mensaje escrito desde el Panel guarda quién lo escribió.

### Bandeja "WhatsApp IA" (versión 1.8, D31)

El detalle de la pantalla está en la spec 047 (D-37 a D-48). Las reglas del canal:

- **RN-90.** La bandeja vive en un solo lugar: el panel "WhatsApp IA", que abre el ícono de WhatsApp de la barra superior en cualquier pantalla del tenant. En el Panel ocupa la columna derecha y arranca abierto; en las demás pantallas flota a la derecha y arranca cerrado. La pantalla `/{slug}/panel/conversaciones` se borra. Un Despachador no operativo atiende WhatsApp desde ese ícono.
- **RN-91.** Pestañas: **Activos** (ventana de 24 horas abierta), **En espera** (el cliente pidió una persona, RN-59) y **Cerradas** (ventana vencida). Una conversación en espera con la ventana abierta sale en "En espera", no en "Activos".
- **RN-92.** No leídos: los mensajes del cliente posteriores al último que estuvo a la vista en una conversación abierta en el Panel. Lo que lee un usuario cuenta para todos los de la flotilla. Se guarda en `whatsapp_conversaciones.id_ultimo_mensaje_leido`.
- **RN-93.** En lugar de "En línea" (Meta no lo informa), el encabezado de la conversación dice "Ventana abierta · vence HH:MM" o "Ventana cerrada".
- **RN-94.** Enter envía y el cursor regresa de inmediato al campo, que no se bloquea mientras sale el mensaje anterior. Shift+Enter hace salto de línea.
- **RN-95.** Se mandan imágenes (JPG, PNG, hasta 5 MB) y documentos (PDF, Word, Excel, PowerPoint, TXT, hasta 20 MB; decisión del 2026-12-18, el tope de Meta es 100 MB), con el clip, pegando con Ctrl+V o arrastrando. Antes de mandar se ve una vista previa con ✕; el texto escrito va como pie. El archivo se sube a Meta y sale como mensaje de imagen o de documento.
- **RN-96.** Las imágenes y documentos que manda el cliente se descargan de Meta en la cola `whatsapp`, se guardan en el almacenamiento privado de la flotilla y se ven en el chat (imágenes en miniatura que se agrandan al tocarlas; documentos con nombre y botón de descarga).
- **RN-97.** Los archivos se entregan solo a usuarios con sesión de esa flotilla, nunca por una URL pública.
- **RN-98.** Los archivos se borran a los 90 días, como los textos (RN-56), con el mismo comando `whatsapp:purgar-mensajes`. El mensaje queda como "(archivo borrado)".
- **RN-99.** El espectador de ADMIN_CENTRAL lee la bandeja, pero no escribe, no adjunta, no pega y no devuelve al bot.

Sigue valiendo todo lo de la etapa 7b: la pausa de 2 horas al contestar, "Devolver al bot", el aviso de ventana cerrada, las palomitas, los folios y el canal `tenant.{slug}.panel`.

### Promociones (versión 1.4, D27)

- **RN-72.** Solo con la flotilla habilitada por Moto Panda (spec 044, D-07). Sin eso, el bot no busca códigos.
- **RN-73.** Después de BAJA/ALTA (RN-51) y antes de la IA, el servidor busca en el texto un código de promoción normalizado (mayúsculas, sin espacios ni signos). Si lo encuentra, lo activa para el teléfono y contesta con frase fija; el código se quita del texto que va a la IA. Si el mensaje dice "código", "cupón" o "promo" y no coincide ninguno, pide que lo vuelva a escribir (spec 044, RN-11 a RN-13).
- **RN-74.** El resumen muestra el envío tachado, $0 y cuántos envíos gratis le quedan; si paga quien recibe, dice que va gratis para él (spec 044, §7).
- **RN-75.** `confirmar()` aparta el envío gratis en la misma transacción que crea el pedido. Si ya no queda, no crea el pedido y vuelve al resumen con el precio normal (spec 044, RN-20).
- **RN-76.** Las frases de promoción van en `FrasesBot`, con varias versiones al azar (D17).

### Tarifa nocturna (versión 1.6, D29)

- **RN-78.** `cotizar()` pasa a `CotizacionPedidoService` el momento del envío: ahora para "lo antes posible" y `fecha_servicio` + `hora_desde` para un programado. Guarda en la hoja `importe_envio`, `cotizado_en` y `tarifa_nocturna`. Cuando se borra el importe (cambia una dirección o la hora), se borran también los otros dos (spec 045, RN-01 a RN-03).
- **RN-79.** Si la cotización es nocturna, el resumen agrega la línea "Incluye tarifa nocturna" junto al precio, también con promoción de envío gratis. La frase va en `FrasesBot` (spec 045, RN-15).
- **RN-80.** `confirmar()`, antes de crear el pedido: si pasaron más de 5 minutos desde `cotizado_en` y el horario (día o noche) que toca ahora es distinto a `tarifa_nocturna`, vuelve a cotizar, no crea el pedido y regresa al resumen con el precio nuevo para que el cliente confirme otra vez. Con 5 minutos o menos, se respeta el precio aunque ya sea otro horario (spec 045, RN-12 y RN-13). El pedido se crea con `tarifa_nocturna` de la hoja.

## 7. Datos de Meta verificados

Consultado el 2026-11-05.

| Tema | Lo que dice Meta | Fuente |
|---|---|---|
| Verificación del webhook | GET con `hub.mode`, `hub.verify_token` y `hub.challenge`; se responde el `challenge` | [Webhooks](https://developers.facebook.com/docs/graph-api/webhooks/getting-started) |
| Firma | `X-Hub-Signature-256`, SHA256 con el App Secret, prefijo `sha256=`. No aclara el cuerpo crudo: se valida contra él y se comprueba con un envío real | [Webhooks](https://developers.facebook.com/docs/graph-api/webhooks/getting-started) |
| Reintentos | Hasta 7 días según la página de WhatsApp y 36 horas según la general. Puede haber duplicados | [WhatsApp](https://developers.facebook.com/docs/whatsapp/cloud-api/guides/set-up-webhooks) |
| Lotes | Un POST puede traer varias entradas, cambios y mensajes | [Webhooks](https://developers.facebook.com/docs/graph-api/webhooks/getting-started) |
| Enrutamiento | `entry[].changes[].value.metadata.phone_number_id`; una sola URL para todas las cuentas | [Referencia](https://developers.facebook.com/docs/whatsapp/cloud-api/webhooks/components), [Embedded Signup](https://developers.facebook.com/docs/whatsapp/embedded-signup) |
| Identidad | `contacts[].user_id` siempre llega; el teléfono puede faltar. Se puede responder al BSUID | [Referencia](https://developers.facebook.com/docs/whatsapp/cloud-api/webhooks/components), [BSUID](https://developers.facebook.com/documentation/business-messaging/whatsapp/business-scoped-user-ids) |
| Botones | Máximo 3; título de hasta 20 caracteres | [Botones](https://developers.facebook.com/docs/whatsapp/cloud-api/messages/interactive-reply-buttons-messages) |
| Ventana | 24 horas desde el último mensaje del cliente; después, solo plantillas | [Precios](https://developers.facebook.com/docs/whatsapp/pricing) |
| Costos | 1,000 mensajes de servicio gratis al mes por número; se cobra desde el 1,001. Las tarifas exactas están en sus tablas, sin revisar | [Precios](https://developers.facebook.com/docs/whatsapp/pricing) |
| Automatización | Se permite con vías de escalamiento. La política leída no menciona IA ni exige avisar que es un bot | [Política](https://whatsappbusiness.com/policy/) |
| Plantillas | Las de pedido son de utilidad; deben estar aprobadas; la revisión tarda hasta 24 horas | [Categorías](https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/template-categorization) |

**Sin confirmar:**

- El cambio del 23 de octubre de 2026 en la página de BSUID, y si ya funciona enviar a un BSUID. Se comprueba en la etapa 4 con el número de prueba.
- El formato real de los móviles mexicanos en `wa_id` (`52` o `521`). Se comprueba con mensajes reales.
- Las restricciones a chatbots de propósito general que reportan fuentes de terceros. No aparecen en la política oficial leída; RN-25 mantiene el bot dentro de lo que sigue permitido en ambos casos.
- La tarifa exacta por mensaje en México.

**Verificado el 2026-11-09** en la [página de precios](https://developers.facebook.com/documentation/business-messaging/whatsapp/pricing): desde el 1 de octubre de 2026, los mensajes del negocio dentro de las 24 horas se cobran por mensaje entregado. Cada número tiene 1,000 gratis al mes. Sin método de pago, Meta deja de entregarlos al agotar ese cupo, así que hay que darlo de alta antes de atender clientes reales.

## 8. Etapas

Cada etapa se detiene hasta el visto bueno del usuario, que la prueba en el sistema.

| Etapa | Contenido | Qué debe verse |
|---|---|---|
| 0 | Rama, spec, revisión de Meta | Nada cambia en el sistema |
| 1 | `CreacionPedidoService`, `TarifaService`, zona horaria | El Panel funciona y cobra igual |
| 2 | `importe_cobro` en la oferta; textos de dinero en la app | La app muestra lo de la sección 4 |
| 3 | Regreso del paquete | "En regreso" en Panel y app, con el total a cobrarle al vendedor |
| 4 | Webhook, firma, enrutamiento, guardado | El bot responde "Recibido"; sin IA ni pedidos |
| 5 | IA y validaciones, sin crear pedidos | El bot dice lo que entendió y el precio; el Panel no recibe nada |
| 6 | Conversación, confirmación y creación | Al confirmar, el pedido llega al Panel y a la app |
| 7a | Avisos, BAJA y plantillas | El cliente recibe avisos de su pedido; "BAJA" los apaga |
| 7b | Bandeja de conversaciones | Menú de conversaciones en el Panel; el despachador contesta |
| 8 | Conexión de números por flotilla | Una segunda flotilla se conecta sin cruce de datos |

**Corrección de la etapa 1:** `fecha_servicio`, `hora_desde` y `hora_hasta` se capturan en hora local, pero se leían como UTC. Un agendado de 17:00 a 18:00 en Celaya se publicaba a las 10:45 hora local. Ahora se interpretan con `app.timezone_operacion` (`America/Mexico_City`, una sola zona para todas las flotillas) mediante `App\Support\HoraOperacion`. `app.timezone` sigue en UTC, porque es como están guardadas las demás fechas.

La etapa 6 se prueba con una flotilla de prueba en LIVE y el número de prueba, porque en TEST el bot no crea pedidos (D3).

**Cómo quedó la etapa 5** (2026-11-09):

- La IA lee los mensajes de las últimas 2 horas (máximo 12), incluidas las respuestas del bot, para entender respuestas cortas como "a Juan".
- Solo se atienden mensajes de texto. Una ubicación, una foto o un audio reciben una respuesta fija sin pasar por la IA (RN-32); usar la ubicación compartida como recogida o entrega queda para la etapa 6.
- Las direcciones se ubican con la Geocoding API de Google, con la misma llave de Maps, y solo se aceptan resultados de domicilio (`ROOFTOP` o `RANGE_INTERPOLATED`). La API debe estar habilitada en esa llave.
- Si el cliente manda varios mensajes antes de que el bot conteste, recibe una sola respuesta con todo (RN-34).
- Cada respuesta termina avisando que es una prueba y que no se crea el pedido.

**Cómo quedó la etapa 6** (2026-11-09):

- `ConversacionWhatsappService` reemplaza al asistente de la etapa 5. Las frases están en `FrasesBot`.
- El saludo sale cuando el bot no ha escrito en 12 horas.
- El cliente se reconoce por los últimos 10 dígitos de su teléfono, sin importar espacios o guiones del Panel. Un cliente nuevo queda con la referencia "Registrado por WhatsApp".
- Al confirmar, la recogida se guarda entre las direcciones del cliente (alias "WhatsApp"), salvo que ya exista una a menos de unos 20 m.
- La purga de los 90 días también borra las ubicaciones compartidas.

## 9. Componentes

### Nuevos

| Componente | Función |
|---|---|
| `whatsapp_numeros` (base central) | `phone_number_id`, `id_tenant`, estado y token cifrado. Sin contenido de mensajes |
| `whatsapp_conversaciones`, `whatsapp_mensajes`, `whatsapp_solicitudes` (base del tenant) | Conversación, mensajes con id único, y borrador ligado al pedido. La hoja guarda también `descripcion_paquete` (RN-64) |
| `WhatsappWebhookController` | Verificación y recepción |
| `ProcesarMensajeWhatsapp` | Job en la cola `whatsapp` |
| `ConversacionWhatsappService` | Estados de la conversación |
| `ExtractorPedidoIA` | Extracción de campos y la reacción corta (D23) |
| `CreacionPedidoService` | Flujo de creación compartido con el Panel |
| `TarifaService` | Fórmula única de tarifa |
| `GeocodificadorService` | Dirección a coordenadas en el servidor |
| `WhatsappClient` | Envío de mensajes a Meta |
| Servicio de avisos al cliente | Escucha los eventos actuales del pedido |

### A modificar

`PedidoController.php`, `RutaService.php`, `PedidoEstadoService.php` y `006-crud-pedidos.md` (etapa 3), `PedidoOfertaResource.php`, `routes/api.php`, `routes/console.php`, `config/services.php`, `.env.example`, `composer.json`, `router/index.ts`, `TenantLayout.vue`, y en `panda_expess`: `AvailableOrderCard.vue`, `ActiveTripCard.vue` y la pantalla de viaje de `Dashboard.vue`.

### Operación del canal (etapa 4)

- La URL del webhook es `/api/v1/webhooks/whatsapp`, para todas las flotillas.
- Un número se conecta con `php artisan whatsapp:conectar-numero {slug} {phone_number_id}`. El token se pregunta en pantalla, para que no quede en el historial.
- Un número no se puede reasignar a otra flotilla con ese comando.
- Sin `WHATSAPP_APP_SECRET`, el webhook rechaza todo.
- La cola `whatsapp` tiene su propio worker en `routes/console.php`.

## 10. Criterios de aceptación

1. Crear un pedido desde el Panel da el mismo resultado antes y después de la etapa 1.
2. La tarifa del servidor coincide con la fórmula del Panel, y sin ruta real no se cotiza.
3. La app muestra lo que la sección 4 indica en las tres formas de pago.
4. Un comprador que no paga termina en `DEVUELTO`, con $365 a cobrar en el ejemplo, comisión sobre $50 y 1 viaje consumido.
5. Un webhook con firma inválida se rechaza.
6. Un mismo mensaje reenviado por Meta se procesa una vez.
7. Dos flotillas de prueba no ven los datos de la otra.
8. Un usuario sin teléfono en el webhook se atiende con su BSUID.
9. Con la flotilla en TEST no se crea ningún pedido.
10. Dos confirmaciones crean un solo pedido, y el pedido sigue el mismo despacho que uno del Panel.
11. Un fallo de la IA o de Meta no deja la conversación sin respuesta ni retrasa las ofertas a conductores.
12. A los 90 días, el texto de un mensaje queda borrado y su pedido sigue intacto.
13. Un "hola, ¿cómo estás?" recibe un saludo de vuelta y la pregunta de en qué se le ayuda, no la lista de datos.
14. Tres mensajes seguidos sin datos ("ok", "espérame", "ya") reciben tres respuestas distintas, y ninguna repite textual la anterior.
15. Una reacción de la IA con un precio, una cifra o una promesa no llega al cliente: sale solo la frase fija.
16. "Quiero mandar un pastel a Juan" no vuelve a preguntar qué se envía; un pedido sin ese dato nunca llega al resumen, y el pedido creado lo trae en `descripcion_paquete`.
17. *(1.3)* "Mándalo hoy a las 11" a las 9:00 crea un pedido con `hora_desde` 11:00, `hora_hasta` 12:00 (ventana de 60) y sin ofertas; a las 10:45 se publica a la flotilla.
18. *(1.3)* Un pedido sin hora sigue saliendo "lo antes posible", y el bot nunca pregunta "¿para cuándo?" si el cliente no habló de hora.
19. *(1.3)* Una hora que ya pasó, a menos de 30 minutos, fuera del horario de atención o a más de 24 horas no llega al resumen: el bot explica por qué y pide otra.
20. *(1.3)* "En la tarde" hace que el bot pregunte la hora exacta.
21. *(1.3)* El resumen y la respuesta con el folio dicen para cuándo quedó el envío.
22. *(1.4)* "Tengo el código panda 04" activa la promoción; el resumen dice `~$45~ $0`; el pedido se crea con `importe_envio = 45` y un envío gratis apartado. El resto de criterios en spec 044, §12.
23. *(1.7)* Con el interruptor encendido, un envío del Panel, de WhatsApp o de la app que pasa a "en camino" manda `recibe_en_camino_v1` al teléfono de quien recibe con su nombre, quién envía, la flotilla, el repartidor y el folio.
24. *(1.7)* Con el interruptor apagado no se manda nada; ninguna flotilla lo tiene encendido después de desplegar.
25. *(1.7)* Si quien recibe tiene el mismo teléfono que quien pidió, el aviso no sale y la bitácora dice por qué.
26. *(1.7)* Un teléfono que escribió BAJA no vuelve a recibir el aviso en ningún envío de esa flotilla; después de "ALTA" sí.
27. *(1.7)* Un envío que vuelve a "en camino" no repite el aviso, y los avisos de quien manda siguen saliendo igual que antes.
28. *(1.7)* Con la plantilla sin aprobar, el aviso no sale y queda en la bitácora.
29. *(1.8)* El ícono de WhatsApp de la barra abre el panel "WhatsApp IA" en cualquier pantalla; `/panel/conversaciones` ya no existe.
30. *(1.8)* Las pestañas separan bien Activos, En espera y Cerradas; cada conversación muestra sus no leídos, que se borran para todos al abrirla.
31. *(1.8)* Escribir, dar Enter y seguir escribiendo sin tocar el mouse.
32. *(1.8)* Una imagen pegada con Ctrl+V, elegida con el clip o arrastrada llega al cliente con su pie; un archivo de más del tope se avisa sin perder el texto.
33. *(1.8)* Una imagen que manda el cliente se ve en el chat; su URL no abre sin sesión de la flotilla.
34. *(1.8)* A los 90 días el archivo se borra y el mensaje dice "(archivo borrado)".

## 11. Pendientes del usuario

1. Crear la app y el número de prueba en Meta, y la clave de la API de Claude. Se necesitan desde las etapas 4 y 5.

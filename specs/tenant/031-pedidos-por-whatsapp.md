# SPEC-031 — Pedidos por WhatsApp

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-031 |
| Módulo | Pedidos / Canal WhatsApp |
| Versión | 1.21 |
| Estado | Aprobada el 2026-11-05; reescrita el 2026-12-14 (D23, conversación más humana; RN-64, qué se envía; D24, preguntas frecuentes en spec 042); 1.2 del 2026-12-14: D25, el aviso de repartidor asignado lleva el enlace de seguimiento de la spec 043; 1.3 del 2026-12-15: D26, pedidos programados por WhatsApp para hoy o mañana (RN-65 a RN-71); 1.4 del 2026-12-15: D27, códigos de promoción de envío gratis (spec 044); 1.5, reescrita el 2026-12-15: D28, el bot no insiste cuando el cliente se despide (RN-62, RN-63, RN-77); 1.6 del 2026-12-15: D29, tarifa nocturna (spec 045, RN-78 a RN-80); 1.7 del 2026-12-17: D30, aviso por WhatsApp a quien recibe (RN-81 a RN-89); 1.8 del 2026-12-17: D31, bandeja nueva "WhatsApp IA" con pestañas, no leídos y archivos (spec 047, RN-90 a RN-99); 1.9 del 2026-12-18: D32, inicio con saludo que rota y botones Enviar/Recibir, preguntas de una en una sin lista, mensajes después de confirmar pegados al envío (RN-100 a RN-112) enlaces de Google Maps como dirección (RN-113 a RN-116) direcciones con calles de cruce y referencias (RN-117 a RN-122) indicaciones y notas que llegan al repartidor (RN-123 a RN-128) negocios por su nombre (RN-129 a RN-133) y tono: tutear siempre, reacción que no promete ni usa nombres, un aviso por mensaje (RN-134 a RN-136); pausa del bot sin dejar mensajes sin respuesta, aviso cuando no hay repartidores y aviso temporal del número nuevo de Moto Panda en moto-celaya (RN-137 a RN-140); 1.10 del 2026-12-19: D33, los audios del cliente se pasan a texto con Gemini y, si no se puede, los atiende una persona (RN-141 a RN-150); 1.11 del 2026-12-19: D34, preguntas claras según quién envía y quién recibe: primero la otra persona y luego el cliente, "¿tú lo entregas?" al enviar y el teléfono del cliente sale de su WhatsApp (RN-151 a RN-158); 1.12 del 2026-12-19: D35, el resumen ya no trae el enlace "Ver en el mapa" (RN-159); 1.13 del 2026-12-20: D36, programados de 15 en 15 con 15 minutos de anticipación, como en el Panel y la app (RN-160 a RN-162); 1.14 del 2026-12-20 (implementada, sin desplegar): D37, tercer botón "🍔 Enviar comida" para restaurantes, descrito en la spec 048 (RN-163 a RN-166); 1.15 del 2026-12-20 (sin implementar): D38, agente de ventas para prospectos (bienvenida comercial, precios, cotización, envío de prueba simulado, registro corto), descrito en la spec 049 (RN-167 a RN-171); 1.16 del 2026-12-21 (motor desplegado apagado, Panel sin implementar): D39, agente de logística para el texto libre con interruptor por flotilla y el bot de siempre de respaldo, descrito en la spec 050 (RN-172 a RN-175); 1.17 del 2026-12-21 (desplegada 603043c): D40, teléfonos de prueba del agente de logística (RN-176); 1.18 del 2026-12-21 (sin implementar): D41, el agente de logística le pasa al bot de siempre los envíos de comida escritos como texto (RN-177); 1.19 del 2026-12-22 (sin implementar): D42, sin saldo el pedido pasa a una persona y plantilla de Autenticación para el código de la prueba gratis, spec 051 (RN-178, RN-179); 1.20 del 2026-12-23: D43, plantilla de marketing para invitar a clientes que ya escribieron y la respuesta a BAJA también cubre promociones (RN-180, RN-181); 1.21 del 2026-12-30 (implementada, sin desplegar): D44, las respuestas automáticas de los negocios reciben solo una despedida y no abren un pedido (RN-182 a RN-194) |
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
- *Versión 1.9 (D32):* el cliente elige si quiere **enviar** o **recibir** algo, el bot pregunta de una en una, y lo que escribe después de confirmar se pega a su envío (RN-100 a RN-112).
- *Versión 1.10 (D33):* notas de voz y audios de hasta 2 minutos, pasados a texto (RN-141 a RN-150).

**No incluye:**

- Notas de voz. *Versión 1.10:* ya se incluyen (D33), con el interruptor de la flotilla prendido.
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
| D32 | Inicio en dos sentidos (2026-12-18, versión 1.9). Sale del análisis del primer pedido real (moto-panda, PED-000047): el bot le volvió a pedir la lista de datos después de confirmar, le contestó "¿Qué vamos a enviar?" a un "Gracias" después de la entrega, y no tenía a dónde llevar "que me marque". Se acordó: (1) al entrar, solo un saludo amigable, con 3 versiones que rotan por visita para que no suene a máquina; (2) después, "¿Qué necesitas hoy?" con los botones **Enviar algo** y **Recibir algo**; (3) luego, de una en una, nombre, teléfono y dirección de **quien recibe** (enviar) o de **quien entrega** (recibir), y al final quién paga y si se cobra algo, como hoy. Se elimina la lista de 5 datos (frase `bienvenida`). Lo que el cliente escribe con un envío activo es para ese envío, no un pedido nuevo; un "gracias" después de confirmar o de un aviso es despedida; "llámenme" sí se promete, porque hay personas que llaman. También en 1.9: un enlace de Google Maps responde la dirección que se pregunta (en PED-000047 el cliente mandó `maps.app.goo.gl/…` de la tienda y el bot lo buscó como texto). Y una dirección con "entre calles" y "al lado de" se separa en lo que ubica y lo que orienta al repartidor; el cruce comprueba el punto (en PED-000047 "Av tecnológico #52 entre calle clavel y margarita…" quedó primero en C. Clavel 52 y luego a unos 1.2 km de la tienda del enlace). Las indicaciones de cada punto (dónde es y qué hacer ahí) y las notas después de confirmar llegan al repartidor y al Panel; en PED-000047 "a nombre de Francisco, ya pagado" no llegó a ningún lado. El cliente puede nombrar un negocio (Costco, Soriana, Farmacias Guadalajara, una refaccionaria) en lugar de la dirección; las compras por encargo quedan fuera y pasan a una persona. El bot tutea siempre; la reacción de la IA se escribe antes de que el servidor revise los datos, así que no puede decir que algo quedó anotado ni usar nombres (en PED-000047 dijo "ya la tengo" junto a "no me sale exacta" y llamó "Francisco" al cliente por el nombre de quien recibe). Ese mismo día, en la conversación de prueba del dueño, un despachador contestó "Por el momento no hay repartidores", el bot quedó en pausa 2 horas y dos mensajes del cliente se quedaron sin respuesta aun después de "Volver al bot"; y el cliente de PED-000047 escribió primero al número que ahora es de moto-celaya |
| D33 | Audios del cliente (2026-12-19, versión 1.10). Los clientes mandaban notas de voz y el bot solo contestaba "solo leo texto"; muchos no volvían a escribir. Decisiones del dueño, una por una: (1) el audio se **pasa a texto** y, si no se puede, lo atiende **una persona**; (2) lo pasa a texto **Gemini**, en el proyecto de Google Cloud que ya paga Maps y Places (se descartaron OpenAI por abrir otra cuenta, Speech-to-Text por caro y Whisper en el servidor por lo chico del droplet); (3) el bot **responde directo**, sin repetir "escuché…": el resumen con precio ya atrapa errores; (4) **límite de 2 minutos**; (5) lo que no se pudo pasar a texto va a una persona, salvo en modo automático, donde se pide otro intento; (6) el audio y su texto se borran a los **90 días**, como las fotos; (7) **interruptor por flotilla, apagado al subir**: se prueba primero en moto-celaya y luego en moto-panda. La IA del bot sigue siendo la de D5: Gemini solo transcribe |
| D34 | Preguntas claras según quién envía y quién recibe (2026-12-19, versión 1.11). El dueño pidió un envío al bot y la pregunta "¿A nombre de quién va el paquete?" le resultó confusa: no se sabe si pregunta por quien manda o por quien recibe. Lo mismo pasa con "¿a nombre de quién anoto el pedido?". Se acordó: (1) primero se pregunta todo de **la otra persona** (quien recibe al enviar, quien manda al recibir) y después **del cliente**, con una frase de paso ("Ahora vamos contigo 🙂"); (2) al enviar, la dirección de quien recibe va antes que su teléfono, como se piensa; (3) al enviar se pregunta **"¿Tú le das el paquete al repartidor o alguien más?"** con dos botones, porque a veces lo entrega otra persona; (4) el teléfono del cliente **no se pregunta**: se toma el de su WhatsApp y se le avisa; (5) las preguntas usan el nombre que ya se dio ("¿Dónde vive Juan?") y se borran las frases "a nombre de quién" |
| D36 | Programados de 15 en 15 (2026-12-20, versión 1.13), parte del cambio de todo el sistema de spec 006 versión 2026-12-20: solo hoy o mañana, horas en :00/:15/:30/:45, **15 minutos** de anticipación en lugar de 30 y dentro del horario de atención. Como el cliente escribe la hora libre, el bot la **redondea hacia adelante** al siguiente cuarto de hora y el resumen muestra la que quedó; nunca hacia atrás, para que el repartidor no llegue antes de lo pedido. Se conserva el tope de 24 horas de D26. |
| D37 | Envío de comida para restaurantes (2026-12-20, versión 1.14, implementada). Tercer botón **🍔 Enviar comida** con flujo propio, nombre del negocio en el cliente, las cuatro combinaciones de dinero (la de "el restaurante paga el envío y se cobra la comida" con el envío descontado del adelanto), preparación con publicación inmediata o agendada, interruptor por flotilla. Todo en la spec 048, decisiones D-01 a D-08. |
| D38 | Agente de ventas para prospectos (2026-12-20, versión 1.15, sin implementar). Con el interruptor `agente_ventas_whatsapp` encendido, quien todavía no es cliente recibe una bienvenida comercial con **¿Cómo funciona?**, **Conocer precios** y **Envío de prueba**; puede cotizar sin pedir y hacer un envío de prueba con los mismos pasos de hoy, marcado como simulación y sin ningún efecto real. Todo en la spec 049, decisiones D-01 a D-09. |
| D39 | Agente de logística (2026-12-21, versión 1.16). Con el interruptor `agente_logistica` encendido, el texto libre de un cliente registrado lo atiende un agente con herramientas en lugar de la IA de una sola llamada y los pasos fijos; si no puede contestar, contesta el bot de siempre con el mismo mensaje. El envío se sigue creando solo con el botón Confirmar. Todo en la spec 050 (C-01, T-01..T-13, E3-01..E3-03). |
| D41 | La comida la atiende el bot (2026-12-21, versión 1.18). En la primera prueba del dueño, el agente armó como envío normal un pedido de comida de un negocio escrito como texto, sin las reglas de la spec 048. El dueño eligió que el agente reconozca la comida y le pase ese mismo mensaje al bot de siempre, en lugar de buscar palabras en el servidor o de enseñarle al agente el flujo de comida. |
| D43 | Invitación por WhatsApp (2026-12-23, versión 1.20): plantilla de marketing con marca Vlyyt para invitar a pedir envíos, solo a quien ya le escribió a la flotilla (decisión del dueño). Como trae "Responde BAJA", la respuesta a BAJA deja de hablar solo de avisos de envíos. |
| D44 | Respuestas automáticas (2026-12-30, versión 1.21): cuando contesta el mensaje automático de un negocio (fuera de horario, ausencia o bienvenida), el bot solo se despide, una vez cada 24 horas, y no abre un pedido. Antes lo tomaba por un cliente nuevo, por ejemplo al contestar un aviso. Ante la duda se trata como persona: es preferible contestar de más que ignorar a un cliente |
| D40 | Teléfonos de prueba del agente (2026-12-21, versión 1.17). El dueño probó el agente con el interruptor prendido en moto-panda y pidió poder dejarlo prendido solo para sus teléfonos: con una lista de teléfonos de prueba, el agente atiende únicamente a esos y los demás siguen con el bot de siempre. |
| D35 | Sin enlace del mapa (2026-12-19, versión 1.12): el dueño pidió quitar del resumen la línea "🗺️ Ver en el mapa" con la ruta de Google Maps. El resumen se queda con las direcciones en texto, con su colonia. Se acepta que el cliente ya no pueda revisar en el mapa el punto que encontró el bot. |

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

- **RN-35.** Si el primer mensaje es solo un saludo o charla, el bot contesta el saludo con naturalidad y pregunta en qué puede ayudar; no manda la lista. Cuando el cliente dice que quiere enviar algo sin dar datos, el bot contesta con una lista corta de lo que necesita. Después pregunta lo que falta de uno en uno, en este orden: qué se envía (RN-64), nombre de quien recibe, dirección de entrega, teléfono de quien recibe, dirección de recogida, quién paga el envío, si hay que cobrar un producto y, en ese caso, cuánto. Lo que el cliente ya dijo se salta, aunque lo diga todo en un mensaje. *(1.9: ya no hay lista corta; el inicio y el orden los dan RN-100 a RN-105.)*
- **RN-36.** El primer mensaje de la conversación saluda según la hora de operación (`app.timezone_operacion`): buenos días, buenas tardes o buenas noches. Si el cliente ya saludó, el bot le devuelve el saludo con la reacción de D23 en lugar de un saludo fijo, sin saludar dos veces. *(1.9: el saludo de entrada sale de las 3 versiones de RN-101.)*
- **RN-37.** Siempre se pregunta si hay que cobrar un producto. No se supone que no.
- **RN-38.** Cada dato se anota en la hoja del pedido. Una dirección se guarda ya ubicada y no se vuelve a geocodificar mientras no cambie. *(1.9: solo se geocodifica la parte que ubica; RN-117.)*
- **RN-39.** A quien escribe por primera vez se le registra como cliente con el teléfono de su WhatsApp, y antes del resumen se le pregunta su nombre (RN-13, RN-14). *(1.11: el nombre se pregunta al pasar a los datos del cliente, RN-151 y RN-152; el teléfono nunca se pregunta, RN-156.)*
- **RN-40.** Si el cliente tiene direcciones guardadas, al preguntar la recogida el bot ofrece la más reciente.
- **RN-41.** Cuando el bot pregunta una dirección, una ubicación compartida la responde. No pasa por la IA (RN-32). *(1.9: un enlace de Google Maps también la responde; RN-113.)*
- **RN-42.** El resumen completo, con precio y botones, aparece una sola vez, al final. Empieza con qué se envía.
- **RN-61.** La reacción de D23 es opcional y corta: a lo más 120 caracteres y una sola oración o dos. El servidor la descarta si trae cifras, el signo `$`, un enlace, o si promete tiempos, precios o disponibilidad; entonces el bot usa solo su frase fija. Nunca reemplaza una pregunta del pedido, el resumen ni los botones. *(1.9: el filtro se amplía con RN-135.)*
- **RN-62.** Cuando el mensaje no trae datos (un "ok", "espérame", "¿cómo estás?"), el bot reacciona a eso y vuelve a la pregunta pendiente con otras palabras. Nunca manda dos veces seguidas el mismo texto: elige una versión que no venga en sus dos últimos mensajes, para no alternar entre dos, y si la frase tiene una sola versión, la antecede con "Sin prisa 🙂", "Aquí sigo." o "Cuando puedas.". Si el cliente se despide, no se retoma la pregunta: aplica RN-77. *(1.9: toda frase fija tiene por lo menos 2 versiones y tutea; RN-134.)*
- **RN-63.** La IA distingue la intención `saludo_o_charla` de `despedida` (RN-77) y de `otra`. Un saludo, una charla o una despedida no cuentan como "no te entendí" (RN-24). Desde spec 042 también distingue `pregunta_no_frecuente` y devuelve el `id` de la pregunta frecuente que hizo el cliente.
- **RN-64.** Qué se envía es obligatorio (2026-12-14): el bot no muestra el resumen sin ese dato. Es la primera pregunta de RN-35 ("¿Qué vamos a enviar?") y se salta si el cliente ya lo dijo. La IA lo extrae en la misma llamada, como texto breve con las palabras del cliente; el servidor lo recorta a 150 caracteres y lo guarda en la hoja y luego en `pedidos.descripcion_paquete` (spec 006).
- **RN-77.** Despedida (D28). La IA marca la intención `despedida` cuando el cliente cierra la plática o deja el envío para después: "cuando lo ocupe lo pido", "luego te escribo", "suerte", "bye", "gracias, es todo". Un "ok" o un "gracias" a media plática sigue siendo `saludo_o_charla` (RN-62). Ante una despedida:
  - El bot contesta solo la reacción de D23, sin pregunta del pedido y sin recordar los botones del resumen. Si no hay reacción, usa la frase fija `despedida` ("¡Con gusto! Aquí estamos cuando lo necesites 🏍️" y otras versiones).
  - Sin pedido a medias, la hoja no se guarda. Con un pedido a medias o con el resumen en pantalla, la hoja se conserva: si el cliente vuelve antes de 2 horas sigue donde iba, y si no, se descarta sola (RN-45).
  - Si el mensaje trae datos, se anotan y el bot contesta sin pregunta. Si con ellos la hoja queda completa, manda el resumen. Los avisos de un dato (dirección no encontrada, fuera de cobertura) sí se mandan.
  - Si trae una pregunta frecuente, se contesta sin la pregunta de cierre (spec 042, RN-04).
  - *Versión 1.9:* también es despedida un "gracias", "ok" o 👍 que llega después de confirmar o de un aviso del envío (RN-109).
- **RN-43.** "Corregir" pregunta qué se cambia; el cliente lo escribe con sus palabras y la IA actualiza la hoja. "Cancelar" descarta la hoja, y el siguiente mensaje empieza de cero.
- **RN-44.** Al confirmar se crea el pedido "lo antes posible" con `CreacionPedidoService`, y el bot contesta con el folio. Con la flotilla en TEST, el bot avisa que el servicio no está disponible y no lo crea (D3).
  - *Versión 1.3 (D26):* si la hoja trae hora, el pedido se crea programado (RN-68) y la respuesta con el folio dice para cuándo quedó.
- **RN-45.** Una hoja sin actividad durante 2 horas se descarta.
- **RN-46.** Después de crear el pedido, el bot no avisa los cambios de estado. Eso es la etapa 7.
  - *Versión 1.9:* lo que el cliente escribe después de confirmar lo atienden RN-107 a RN-110.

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
- **RN-58.** Cuando una persona contesta, el bot se pausa 2 horas en esa conversación. "Devolver al bot" lo reactiva antes. *(Nota del 2026-12-18: en la bandeja "WhatsApp IA" el botón se llama "Volver al bot" y está a la vista justo debajo del encabezado de la conversación mientras el bot está en pausa; spec 047, D-43.)* *(1.9: RN-137 y RN-138.)*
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

### Inicio en dos sentidos y después de confirmar (versión 1.9, D32)

**Inicio**

- **RN-100.** Una **visita** empieza cuando el cliente escribe y no tiene hoja abierta (RN-45) ni envío activo (RN-107). La conversación lleva la cuenta de visitas en `whatsapp_conversaciones.visitas`.
- **RN-101.** El primer mensaje de una visita es solo un saludo amigable y familiar, sin preguntas de datos y sin lista. Hay 3 versiones en `FrasesBot` (`saludo_visita`) y se usan en orden por visita: 1.ª, 2.ª, 3.ª y vuelve a empezar, para que dos visitas seguidas nunca repitan saludo. No es al azar, porque al azar podría repetirse. Lleva el saludo de la hora (RN-36) y, si el cliente ya está registrado, su nombre. La reacción de D23 puede acompañarlo, con los límites de RN-61.
- **RN-102.** Enseguida, en un segundo mensaje, el bot pregunta "¿Qué necesitas hoy?" con dos botones: **📦 Enviar algo** y **🛵 Recibir algo** (máximo 20 caracteres por botón, sección 7). Escribir "enviar", "mandar", "recibir", "que me traigan" o algo igual vale como tocar el botón.
- **RN-103.** Si el primer mensaje ya deja claro el sentido ("quiero que recojan una pintura en…", "mando un pastel a Juan"), la IA lo marca y el bot no muestra los botones. Si no está claro, los muestra. Los datos de ese primer mensaje se anotan igual.
- **RN-104.** El sentido se guarda en `whatsapp_solicitudes.sentido` (`ENVIAR` o `RECIBIR`). Sin sentido, el bot no hace preguntas de datos. La IA recibe el sentido en su llamada (RN-22 sigue: una sola llamada) para no confundir de quién es cada nombre, teléfono y dirección.

**Preguntas de una en una**

- **RN-105.** Reemplaza el orden de RN-35. Una pregunta por mensaje; lo que el cliente ya dijo se salta.
  - **Enviar:** qué se envía (RN-64) → nombre de quien recibe → su teléfono → su dirección (entrega) → dónde se recoge (con la dirección guardada, RN-40) → quién paga → si se cobra algo además del envío (RN-37) y cuánto → nombre del cliente si es nuevo (RN-39) → resumen. *(1.11: el orden es el de RN-151.)*
  - **Recibir:** qué le traemos → nombre de quien entrega (persona o negocio) → su teléfono → su dirección (recogida) → a dónde se lo llevamos (con la dirección guardada) → "¿Algo que deba saber el repartidor al recoger? (a nombre de quién está, si ya está pagado)" (RN-124; se salta si ya lo dijo) → quién paga → si se cobra algo además del envío y cuánto → nombre del cliente si es nuevo → resumen. *(1.11: el orden es el de RN-152.)*
  - En Recibir, quien recibe es el cliente: su nombre y el teléfono de su WhatsApp van como destinatario sin preguntarlos. Si el cliente no sabe el teléfono de quien entrega, lo dice y el bot sigue sin él (confirmado por el dueño el 2026-12-18).
  - Quien entrega se guarda en la hoja (`contacto_recogida_nombre`, `contacto_recogida_telefono`) y pasa a los campos del mismo nombre del pedido.
- **RN-106.** El resumen dice el sentido con sus palabras. Enviar: "👤 Recibe: nombre, teléfono". Recibir: "👤 Entrega: nombre, teléfono" y "📍 Te lo llevamos a: …". Lo demás no cambia (RN-42, RN-74, RN-79). *(1.11: ver RN-157.)*

**Después de confirmar**

- **RN-107.** **Envío activo:** un pedido de la conversación que no está entregado, cancelado ni devuelto, o que se entregó hace menos de 2 horas. Mientras exista, un mensaje del cliente no abre una hoja nueva.
- **RN-108.** Con envío activo, un texto que no es un envío nuevo ("que me marque", "es el portón negro", "¿ya viene?") es para ese envío: se guarda como nota del pedido (`pedido_notas`, RN-126), la conversación se marca en la bandeja (RN-91) y, si el envío tiene repartidor, le llega en la app con aviso (RN-127). El bot contesta con frase fija que ya se le pasó al repartidor del folio ("Listo, se lo paso al repartidor de tu envío PED-000047"). "¿Dónde va mi envío?" sigue con su respuesta (spec 043).
- **RN-109.** Un "gracias", "ok" o 👍 después de confirmar o de un aviso del envío es despedida (RN-77): respuesta corta, sin pregunta.
- **RN-110.** Si el cliente pide otro envío con uno activo, el bot pregunta: "¿Es un envío nuevo o es sobre tu envío PED-…?" con dos botones. "Nuevo" abre una hoja (RN-102) y "Es sobre el envío" aplica RN-108.
- **RN-111.** **"Llámenme".** La IA distingue la intención `pide_llamada` ("márcame", "que me llame", "llámenme"). El bot contesta que sí le llamamos ("Claro, en un momento te llamamos 📞"), porque hay personas que llaman. La conversación queda marcada en la bandeja con "Pide llamada" y, con envío activo, la petición va también como nota del pedido (RN-108). No pausa el bot. *(Al programarlo, 2026-12-18: la marca se quita cuando una persona contesta desde la bandeja o toca "Volver al bot".)*
- **RN-112.** Ninguna otra respuesta del bot promete una acción que nadie va a hacer. Lo que se promete debe quedar en la bandeja o en el pedido.

**Enlaces de Google Maps**

- **RN-113.** Un enlace de Google Maps en el mensaje (`maps.app.goo.gl/…`, `goo.gl/maps/…`, `google.com/maps/place/…`, `google.com/maps?q=lat,lng`, `maps.google.com/…`) responde la dirección que el bot está preguntando, como una ubicación compartida (RN-41). Si el texto que lo acompaña dice para qué punto es ("aquí lo recogen"), manda el texto. El servidor lo resuelve antes de la IA y el enlace se quita del texto que va a la IA.
- **RN-114.** Para resolverlo, el servidor sigue las redirecciones del enlace corto sin usar la API de Google, solo hacia dominios de Google Maps, con a lo más 3 saltos y 5 segundos. Del enlace final toma el punto en este orden: (1) el pin del lugar `!3d…!4d…`; (2) las coordenadas de `q=` o `ll=`; (3) el nombre del lugar de `/maps/place/…`, geocodificado (RN-38) con sesgo a las coordenadas del enlace; (4) las coordenadas de la vista `@lat,lng`.
- **RN-115.** La hoja guarda el nombre del lugar junto con su dirección ("Sayer Recubrimientos, Valle Hermoso, Celaya") y el bot lo dice al anotarlo para que el cliente lo revise. Siguen aplicando cobertura y cotización como con cualquier dirección.
- **RN-116.** Si el enlace no abre, es de otro dominio o no trae un punto, el bot no pide "calle, número y colonia": explica cómo compartir la ubicación desde WhatsApp (📎 → Ubicación) o escribir la dirección. Waze y Apple Maps quedan fuera de esta versión.

**Calles de cruce y referencias**

- **RN-117.** La IA devuelve cada dirección en partes, en la misma llamada: `direccion` (calle, número, colonia y ciudad si las dijo), `entre_calles`, `referencias` (al lado de, frente a, color del portón…) y `lugar` (nombre de un negocio, si lo nombró). Solo `direccion` se geocodifica.
- **RN-118.** Si hay calles de cruce, el servidor geocodifica también el cruce ("Calle X & Calle Y" con la ciudad). Si el punto de la dirección queda a más de 400 metros del cruce, la dirección se toma como dudosa.
- **RN-119.** Con `lugar`, o con una dirección dudosa o imprecisa, el servidor busca en Google Places con sesgo a la zona de cobertura (y al cruce, si lo hay). Places solo se usa en estos casos, porque cada búsqueda cuesta. Decide así: la dirección si cuadra con el cruce; si no, el lugar si cuadra con el cruce; si no cuadra nada, pregunta (RN-120). *(Ampliada por RN-129: si el cliente nombra un negocio, Places se usa siempre.)*
- **RN-120.** Cuando no cuadra, el bot pregunta con las opciones concretas que encontró y su colonia ("Encontré Av. Tecnológico 52 en Ciudad Industrial, pero Clavel y Margarita quedan en Valle Hermoso. ¿Cuál es?"), con botones si son dos o tres. Nunca vuelve a pedir solo "calle, número y colonia". La respuesta se toma como la del cliente y no se vuelve a revisar.
- **RN-121.** Las calles de cruce y las referencias se guardan en la hoja (`entrega_referencias`, `recogida_referencias`) y pasan al pedido como indicaciones del punto (RN-123).
- **RN-122.** El resumen muestra cada punto con su colonia y trae el enlace "Ver en el mapa" con la recogida y la entrega (`https://www.google.com/maps/dir/?api=1&origin=lat,lng&destination=lat,lng`, sin costo de API). Lo arma el servidor; RN-61 sigue prohibiendo enlaces en la reacción de la IA. *(1.12: el enlace se quita, RN-159.)*

**Indicaciones y notas para el repartidor**

- **RN-123.** Cada punto lleva sus **indicaciones** en las palabras del cliente: dónde es (calles de cruce, referencias de RN-117) y qué hacer ahí ("preguntar por el pedido a nombre de Francisco, ya está pagado", "tocar fuerte"). La IA las saca en la misma llamada. Van en `pedidos.referencias_recogida` y `pedidos.referencias_entrega`, los mismos campos de la app de clientes (spec 035), que suben de 255 a 500 caracteres; en pantalla se llaman "Indicaciones".
- **RN-124.** En **Recibir**, antes de quién paga, el bot pregunta una vez "¿Algo que deba saber el repartidor al recoger?" (a nombre de quién está, si ya está pagado). "No" o "nada" sigue sin indicaciones. Se salta si el cliente ya lo dijo. En **Enviar** no se pregunta: se toma lo que el cliente diga.
- **RN-125.** El resumen muestra las indicaciones de cada punto que las tenga ("📝 Al recoger: a nombre de Francisco, ya pagado; al lado de carnitas Uruapan"), para que el cliente las revise o corrija.
- **RN-126.** Las notas después de confirmar (RN-108, RN-111) van a una tabla nueva `pedido_notas` (pedido, texto, origen `CLIENTE` o `DESPACHADOR`, fecha y hora). No se sobrescriben: se ven todas en orden. *(2026-12-18: se agrega el origen `REPARTIDOR` para las respuestas a los mensajes de despacho; spec 047 v1.1, sección 14, y spec 020 versión 2026-12-18 b.)*
- **RN-127.** El repartidor ve las indicaciones, quién entrega (nombre y teléfono, con botón para llamar) y las notas en el viaje activo. Una nota nueva con el viaje asignado le llega como aviso push (FCM). En la oferta solo ve que el envío trae indicaciones, sin su texto, porque la oferta no lleva datos del cliente (spec 020).
- **RN-128.** El despachador ve indicaciones, quién entrega y notas en la ficha del viaje (spec 047) y captura indicaciones en la ventana "Nuevo envío" (spec 006).

**Negocios por su nombre**

- **RN-129.** El cliente puede dar un negocio en lugar de una dirección, para recoger o para entregar ("en el Soriana de Tecnológico", "llévalo al Costco", "Refaccionaria El Chino"). La IA lo devuelve en `lugar` con la pista de zona si la dio ("por Tecnológico"), y el servidor lo busca siempre con Places Text Search, con sesgo a la zona de cobertura y a la pista. Se piden solo nombre, dirección, coordenadas, estado y horario, para que cada búsqueda cueste lo menos posible.
- **RN-130.** **Sucursales.** Si hay varias que coinciden y el cliente no dio pista, el bot ofrece las más cercanas a la otra dirección del envío: con 2 o 3, botones; con más, mensaje de lista de WhatsApp (hasta 10). *(Al programarlo, 2026-12-18: se ofrecen como mucho las 5 más cercanas, para que la lista se lea de un vistazo.)* Con una pista que deja una sola, la toma sin preguntar. Si todavía no hay otra dirección, ofrece las más cercanas al centro de la cobertura.
- **RN-131.** El bot dice el negocio que eligió con su colonia, y la dirección del pedido lleva el nombre del negocio ("Costco Celaya, Av. Tecnológico…") para el repartidor. Si no aparece en Google Maps, pide la dirección o un enlace de Maps (RN-113), sin repetir solo "calle, número y colonia".
- **RN-132.** Si Places dice que el negocio cerró definitivamente, el bot lo dice y pide otro. Si está cerrado ahora, lo avisa con la hora a la que abre ("Ojo, ese Costco abre mañana a las 9:00") y deja seguir o programar (RN-65).
- **RN-133.** **Compras por encargo fuera de esta versión** (decisión del 2026-12-18). Si el cliente pide que el repartidor **compre** algo ("quiero un pollo rostizado del Costco", "cómprame una refacción"), la IA marca la intención `compra_por_encargo` y el bot lo pasa a una persona como RN-59, con frase fija que explica que alguien le confirma si se puede. Recoger algo ya pagado o apartado sí sigue el flujo normal.

**Tono**

- **RN-134.** El bot **tutea siempre** (decisión del dueño, 2026-12-18): "te ayudo", nunca "le ayudamos". Vale para las frases fijas de `FrasesBot`, que tienen por lo menos 2 versiones cada una, y para la reacción de la IA.
- **RN-135.** La reacción de D23 es solo un acuse corto y cálido. Las instrucciones de la IA y el filtro del servidor (además de RN-61) la descartan si: usa "usted" o sus formas; trae un nombre propio (al cliente solo lo nombra el servidor, con el nombre de su registro); dice que un dato ya quedó ("ya la tengo", "ya lo anoté", "listo, quedó"); comenta sobre terceros; el mensaje lleva un aviso de dato no encontrado o dudoso; o repite palabras clave de la frase fija que le sigue ("con gusto", "perfecto"). Descartada, sale solo la frase fija.
- **RN-136.** **Un aviso por mensaje.** Si fallan dos datos a la vez (por ejemplo, las dos direcciones), el bot manda solo el aviso del primero según el orden de RN-105; el otro sale en el turno siguiente. Nunca van un aviso y una pregunta de otro dato en el mismo mensaje.

**Pausa, disponibilidad y número nuevo**

- **RN-137.** "Volver al bot" contesta enseguida los mensajes del cliente que llegaron durante la pausa y que ninguna persona respondió, como si acabaran de llegar (una sola respuesta para todos). Si la persona ya había contestado después del último mensaje del cliente, no manda nada.
- **RN-138.** Durante la pausa, cada mensaje del cliente programa una revisión a los 10 minutos (job retrasado en la cola `whatsapp`). Si para entonces ninguna persona contestó después de ese mensaje, la pausa termina, el bot contesta como en RN-137 y la conversación sigue marcada en la bandeja para que la vean. Si una persona contesta antes, la revisión no hace nada.
- **RN-139.** **Sin repartidores.** Al empezar una visita (RN-100) y antes del resumen, el bot revisa si hay repartidores disponibles con los mismos criterios con que se ofertan los envíos (en línea, con saldo o comisión válida y sin viaje activo; spec 019 y 020). *(Al programarlo, 2026-12-18: se usa el mismo criterio base que la oferta, `DISPONIBLE` y sin viaje activo.)* Si no hay ninguno, lo dice desde el inicio con frase fija ("Ahorita no tengo motos disponibles 😕. Puedo dejar tu envío programado para más tarde, o tomarlo y salir en cuanto se libere una") y el cliente decide; con "programar" sigue RN-65. Si para el resumen ya no hay, lo avisa antes de confirmar. Los envíos que se toman igual siguen el flujo de siempre (cola y asignación manual).
- **RN-140.** **Aviso temporal de número nuevo** (por el intercambio de números del 2026-12-18). En moto-celaya, a quien escribe por primera vez el bot le manda antes del saludo: "¿Buscabas a Moto Panda? Ahora estamos en el 461 299 7765 👉 motopanda.mx/whatsapp", y luego sigue la conversación normal de moto-celaya. Se configura por flotilla (interruptor, texto y fecha de fin, propuesta 2027-01-31) y solo sale una vez por teléfono. *(Decisión del dueño del 2026-12-18, al cerrar el lote: el aviso se enciende en **moto-panda**. Como el texto es configurable por flotilla, se ajusta al encenderlo para que tenga sentido en ese número.)*

### Audios (versión 1.10, D33)

- **RN-141.** Un audio del cliente (nota de voz o archivo de audio) se guarda con el id del archivo en Meta y se baja en la cola `whatsapp`, como las fotos (RN-96), para escucharlo en el Panel.
- **RN-142.** Con el interruptor prendido (RN-149), antes de que el bot conteste, el audio se manda a **Gemini** (`GEMINI_MODELO_AUDIO`, de inicio `gemini-3.5-flash-lite`) para pasarlo a texto palabra por palabra. Solo se transcribe: entender el pedido le sigue tocando a la IA de D5. Mientras tanto el cliente ve "escribiendo…".
- **RN-143.** El texto que sale del audio se guarda en el mensaje y el bot lo lee como si el cliente lo hubiera escrito: mismas reglas de direcciones, resumen con precio y confirmación (D33-3). No se repite al cliente lo que se entendió.
- **RN-144.** Un audio de **más de 2 minutos** no se manda a Gemini. La duración sale del propio archivo OGG (Meta no la manda); un audio en otro formato que pese más de 2 MB se trata como largo.
- **RN-145.** Un audio largo, uno que Gemini no pudo pasar a texto (error, más de 20 segundos o sin clave) o uno sin voz (RN-146) lo atiende **una persona**, como cuando el cliente la pide (RN-59): "No alcancé a escuchar bien tu audio. Va, en un momento te escribe una persona de la flotilla por aquí", más el teléfono si es urgente. En **modo automático** no se promete a nadie (nadie mira el chat) y el bot contesta "No alcancé a escuchar bien tu audio, ¿me lo escribes o me mandas uno más corto?". Si el audio llegó junto con un texto o una ubicación, el bot contesta eso y no pasa a persona. Un texto del audio que la IA no entiende se trata igual que un texto escrito.
- **RN-146.** Si en el audio no se escucha a nadie hablar, Gemini contesta `SIN_VOZ` y el audio queda como vacío.
- **RN-147.** En la bandeja del Panel el audio se escucha ahí mismo y debajo va "Dijo: …". Si no se pasó a texto se explica por qué (dura más de 2 minutos, no se escuchó a nadie, no se pudo). La lista de conversaciones lo muestra con 🎤. Con una persona atendiendo (RN-58) el audio también se pasa a texto, para que lo lea, pero el bot no contesta.
- **RN-148.** El audio y su texto se borran a los 90 días con `whatsapp:purgar-mensajes` (RN-30, RN-98). En el chat queda "(audio borrado)".
- **RN-149.** **Interruptor por flotilla** "Entender los audios de los clientes" (`audios_whatsapp`, `Si`/`No`, sin fijar `No`), en Configuración → WhatsApp, solo AdminCliente, con auditoría. Apagado, el audio no se manda a Gemini y el bot contesta la frase de siempre ("Por ahora solo leo mensajes de texto y ubicaciones…").
- **RN-150.** Cada audio guarda cuántos segundos duró (`audio_segundos`), para medir el costo por flotilla. Gemini cobra 32 tokens por segundo de audio; con `gemini-3.5-flash-lite` (0.30 USD por millón de tokens de audio en el plan de pago, consultado el 2026-12-19) un minuto cuesta menos de un milésimo de dólar. En el plan de pago Google no usa los audios para entrenar.

### Preguntas claras según quién envía (versión 1.11, D34)

**Orden**

- **RN-151.** Reemplaza el orden **Enviar** de RN-105. Una pregunta por mensaje; lo que el cliente ya dijo se salta.
  - Primero quien recibe: qué se envía (RN-64) → nombre de quien recibe → su dirección (entrega) → su teléfono.
  - Luego el cliente: quién le da el paquete al repartidor (RN-153; si es otra persona, su nombre y su teléfono) → nombre del cliente si es nuevo → dónde se recoge.
  - Al final, como hoy: quién paga → si se cobra algo además del envío (RN-37) y cuánto → resumen.
  - La dirección guardada (RN-40) se ofrece en la recogida solo si el cliente lo entrega él mismo. Si lo entrega otra persona se pregunta "¿Dónde pasamos con {nombre}?".
- **RN-152.** Reemplaza el orden **Recibir** de RN-105.
  - Primero quien manda: qué le traemos → nombre de quien lo manda (persona o negocio) → su teléfono (puede no saberlo) → su dirección (recogida) → qué debe saber el repartidor al recoger (RN-124).
  - Luego el cliente: nombre del cliente si es nuevo → a dónde se lo llevamos (con la dirección guardada).
  - Al final, como hoy: quién paga → si se cobra algo además del envío y cuánto → resumen.
  - Cambia respecto a 1.9: las indicaciones de recogida pasan antes de la dirección del cliente, para terminar con quien manda antes de pasar al cliente.

**Quién entrega al enviar**

- **RN-153.** En **Enviar**, el bot pregunta "¿Tú le das el paquete al repartidor o alguien más?" con dos botones: **🙋 Yo lo entrego** y **👤 Otra persona** (hasta 20 caracteres, sección 7). Escribir "yo", "yo mismo" o "lo tiene mi hermana Rosa" vale como tocar el botón. La respuesta se guarda en la hoja en `whatsapp_solicitudes.quien_entrega` (`CLIENTE` u `OTRA`; nombre propuesto).
  - **Yo lo entrego:** no se pregunta nada más; la recogida es con el cliente.
  - **Otra persona:** se pregunta su nombre y su teléfono. Si el cliente no sabe el teléfono, el bot sigue sin él (como en Recibir). Se guardan en `contacto_recogida_nombre` y `contacto_recogida_telefono`, que ya pasan al pedido y ve el repartidor en la recogida: no hace falta APK nueva.
  - Si el cliente ya lo dijo antes ("lo recogen con mi hermana Rosa en…"), no se pregunta.

**Cómo se pregunta**

- **RN-154.** La primera pregunta sobre el cliente lleva antes una **frase de paso**, una sola vez por hoja, con versiones que se turnan (RN-62): "Ahora vamos contigo 🙂", "Ya casi, solo me faltan tus datos", "Listo con {nombre}; ahora tú". Es frase fija del servidor, no reacción de la IA (RN-135 sigue).
- **RN-155.** Las preguntas usan el nombre que ya se dio ("¿Dónde vive Juan?"); "quien recibe" o "quien te lo manda" solo cuando no hay nombre. Se borran "¿A nombre de quién va el paquete?" (`destinatario_nombre`) y "Una última cosa: ¿a nombre de quién anoto el pedido?" (`cliente_nombre`). Las frases nuevas o cambiadas en `FrasesBot`:

| Clave | Versiones |
|---|---|
| `destinatario_nombre` | "¿Quién va a recibir tu paquete?" · "¿Para quién es el paquete?" · "¿Cómo se llama la persona que lo recibe?" |
| `entrega` | "¿Y a dónde se lo llevamos a {nombre}? Calle, número y colonia." · "¿Dónde vive {nombre}? Dime calle, número y colonia." · "¿Y la dirección de {nombre}? Con calle, número y colonia." |
| `destinatario_telefono` | "¿Me pasas el número de {nombre}? Así el repartidor le avisa cuando llegue." · "¿A qué número le marcamos a {nombre} si hace falta?" |
| `quien_entrega` (nueva) | "¿Tú le das el paquete al repartidor o alguien más?" · "¿El paquete lo entregas tú o alguien más?" |
| `entregador_nombre` (nueva) | "¿Cómo se llama quien lo va a entregar?" · "¿Quién le da el paquete al repartidor?" |
| `entregador_telefono` (nueva) | "¿Tienes el número de {nombre}? Si no lo sabes, dime "no sé"." |
| `recogida_otra` (nueva) | "¿Dónde pasamos con {nombre}? Calle, número y colonia." |
| `remitente_nombre` | "¿Quién te lo manda? Puede ser una persona o un negocio." · "¿Con quién pasamos por él? Dime el nombre de la persona o del negocio." |
| `remitente_telefono` | "¿Tienes el número de {nombre}? Si no, no pasa nada." · "¿Me pasas el teléfono de {nombre}, por si el repartidor necesita llamarle? Si no lo tienes, no pasa nada." |
| `paso_al_cliente` (nueva) | las de RN-154 |
| `cliente_nombre` | "¿Cómo te llamas?" · "¿Y tú cómo te llamas, para anotarte?" |

**Teléfono del cliente y resumen**

- **RN-156.** El teléfono del cliente **no se pregunta** (decisión del dueño): se usa el de su WhatsApp. El resumen lo dice en una línea: "📞 El repartidor te marca a este número de WhatsApp." Si el cliente pide que le marquen a otro número, va como indicación para el repartidor (RN-123). La pregunta `cliente_telefono` queda solo para una conversación sin teléfono (no pasa con Meta).
- **RN-157.** Resumen de **Enviar**: "👤 Recibe: nombre, teléfono"; si lo entrega otra persona, además "🙋 Entrega: nombre, teléfono"; y la línea del teléfono de RN-156. **Recibir** suma solo la línea de RN-156. Lo demás no cambia (RN-106).
- **RN-158.** La IA recibe en su llamada (RN-22: una sola) la pregunta en curso y el sentido. Con sentido `ENVIAR`, "lo entrega mi hermana Rosa" o "lo tiene Rosa" es quien entrega, no quien recibe. Un "yo" a la pregunta de RN-153 es `CLIENTE`. Los nombres no se pasan de un papel a otro.

**Componentes (1.11)**

- Migración de tenant: `whatsapp_solicitudes.quien_entrega` (nullable) y `paso_al_cliente_dicho` (boolean, para RN-154).
- `ExtraccionPedido`: campo `entrega_el_cliente` (`si`/`no`/`no_dicho`); al preguntar quién entrega, un nombre suelto es de quien entrega aunque la IA lo ponga como quien recibe.
- `FrasesBot`: frases de RN-155.
- `ConversacionWhatsappService`: `pasosParaEnviar` y `pasosParaRecibir` con el orden nuevo, botones de RN-153 y frase de paso.
- `ExtractorPedidoIA`: instrucción de RN-158.
- Resumen: líneas de RN-157.
- Pruebas: `WhatsappAsistenteTest` (orden y frases).

### Resumen sin enlace del mapa (versión 1.12, D35)

- **RN-159.** El resumen ya no trae la línea "🗺️ Ver en el mapa" ni la línea en blanco antes de ella. Queda de RN-122 solo la colonia de cada punto. Se borra `enlaceDelMapa` de `ConversacionWhatsappService`; la prueba de `WhatsappAsistenteTest` revisa que el enlace no aparezca.

### Programados de 15 en 15 (versión 1.13, D36)

- **RN-160.** Una hora exacta del cliente se lleva al siguiente cuarto de hora con `Programacion::redondearHaciaAdelante` antes de validarla: "a las 2:10" queda 14:15, "a las 2:16" queda 14:30 y "en 15 minutos" dicho a las 13:07 (13:22) queda 13:30. Una hora en punto o en cuarto no cambia. Si al redondear pasa de las 23:45, queda a las 00:00 del día siguiente. El resumen (RN-69) muestra la hora redondeada, y así el cliente la puede corregir.
- **RN-161.** RN-67 cambia de 30 a **15 minutos** (`Programacion::ANTICIPACION_MINUTOS`), contados contra la hora ya redondeada. La frase `hora_muy_pronto` dice "Para programarlo necesito al menos 15 minutos." Las demás validaciones de RN-67 (hoy o mañana, 24 horas, horario de atención) no cambian, y la hora fuera de horario se revisa también ya redondeada.
- **RN-162.** La hora final del pedido sale de `Programacion::horaHasta` (la ventana de la flotilla, cortada en 23:59), la misma del Panel y la app (RN-68 sin cambio de comportamiento). La respuesta `agendar` de preguntas frecuentes dice 15 minutos (spec 042 v1.6).

### Envío de comida (versión 1.14, D37)

Propuesta el 2026-12-20, sin implementar. El detalle vive en la **spec 048** (envío de comida por WhatsApp); aquí solo cambia lo que toca a todo el bot.

- **RN-163.** Con el interruptor `envio_comida_whatsapp` de la flotilla encendido, la pregunta de RN-102 lleva un tercer botón, **🍔 Enviar comida** (`sentido_comida`), y la hoja admite `sentido = 'COMIDA'` (amplía RN-104). Apagado, todo sigue con dos botones (spec 048, RN-01 a RN-03).
- **RN-164.** Con sentido `COMIDA` el orden de preguntas es el de la spec 048 §6 y no el de RN-105 / RN-151; "qué se envía" (RN-64) lo pone el servidor ("🍕 Pedido de comida · {negocio}") y no se pregunta.
- **RN-165.** RN-06 no aplica con sentido `COMIDA`: la combinación "quien entrega paga el envío y se cobra un producto" se admite con la forma de pago nueva `REMITENTE_PAGA_ENVIO_PRODUCTOS` (spec 048 §7), salvo que en la flotilla no haya ningún repartidor con la app nueva: entonces el bot pasa la conversación a un despachador, que acuerda otra forma de pago con el restaurante (spec 048 v1.1, RN-30 y D-09, 2026-12-21). En Enviar y Recibir, RN-06 sigue igual.
- **RN-166.** Con sentido `COMIDA` la hora en que estará lista se redondea **hacia atrás** al cuarto de hora (spec 048, RN-20), a diferencia de RN-160, y la confirmación usa las frases de la spec 048 (RN-38). La IA recibe en su llamada (RN-22, una sola) las instrucciones y los campos de la spec 048 §12.


### Agente de ventas (versión 1.15, D38)

Detalle en la spec tenant/049. Con el interruptor `agente_ventas_whatsapp` apagado, nada de esto aplica.

- **RN-167.** La hoja tiene `modo`: `REAL` (todo lo de esta spec), `SIMULACION` (envío de prueba) o `COTIZACION` (solo dos direcciones y precio). Solo una hoja `REAL` crea pedidos; la confirmación de una `SIMULACION` no hace ninguno de los efectos de RN-39, RN-40 ni de la creación, oferta, avisos y promociones, y `CreacionPedidoService` rechaza una hoja que no sea `REAL` (spec 049, RN-31 y RN-32).
- **RN-168.** RN-100 a RN-103 cambian solo para un prospecto (teléfono sin cliente): la primera visita lleva la bienvenida comercial con tres botones en lugar del saludo y Enviar/Recibir, salvo que el mensaje ya pida un envío real (spec 049, RN-06 y RN-07). Para un cliente siguen igual.
- **RN-169.** RN-39 no aplica en una hoja `SIMULACION` ni `COTIZACION`: el nombre se guarda en la hoja y en la ficha de la conversación; el cliente se crea solo con el registro corto de la spec 049 (RN-36 a RN-38) o con un envío real.
- **RN-170.** Las hojas `SIMULACION` y `COTIZACION` se descartan a los 7 días y no a las 2 horas (`HORAS_DE_VIDA`), y el bot ofrece retomarlas (spec 049, RN-42 a RN-46).
- **RN-171.** La IA (RN-22, una sola llamada) recibe las intenciones `iniciar_prueba`, `cotizar`, `registrarse` y `envio_real`, el campo `tipo_cliente` y el `<modo>` de la hoja (spec 049 §15).
### Agente de logística (versión 1.16, D39)

Detalle en la spec tenant/050 (§5.6, §6 y §7). Con el interruptor `agente_logistica` apagado, que es como viene, nada de esto aplica y el bot es idéntico.

- **RN-172.** Todo lo que hoy pasa antes de la IA en la conversación sigue igual y en el mismo orden: BAJA/ALTA (RN-51), pausa por persona (RN-58), cliente inactivo (RN-15), botones (RN-32), promociones (spec 044), enlaces de Maps (RN-113) y audios (RN-143). Después, con el interruptor encendido, el texto libre de un cliente registrado va al agente; se quedan con el bot las hojas de comida, prueba o cotización, el registro (`paso_comercial`), quien no está registrado, las ubicaciones compartidas y los enlaces de Maps (spec 050 §7.3).
- **RN-173.** Si el agente no contesta (falla de la IA, tope del día, pausa, respuesta que no pasa los filtros o cualquier error), el mismo mensaje sigue por el flujo de esta spec: nunca silencio (RN-24) ni doble respuesta.
- **RN-174.** RN-22 (una sola llamada a la IA) y D18 (sin historial) no aplican a los mensajes que atiende el agente: usa varias llamadas con herramientas y ve hasta 20 mensajes de las últimas 24 horas (spec 050, C-04). El resumen y sus botones siguen siendo los de esta spec, y el envío se crea solo con Confirmar (RN-38).
- **RN-175.** Con el agente encendido, dos mensajes seguidos de la misma conversación se atienden uno tras otro (spec 050, T-12).

**Versión 1.17 (D40).**

- **RN-176.** Si la flotilla tiene **teléfonos de prueba** (`agente_telefonos_prueba`, hasta 10 números de 10 dígitos), RN-172 aplica solo a las conversaciones de esos teléfonos (se comparan los 10 dígitos, venga el número con 52 o 521); todas las demás siguen con el flujo de esta spec aunque el interruptor esté encendido. Con la lista vacía, RN-172 aplica a todos los clientes registrados. Con el interruptor apagado no aplica a nadie.

**Versión 1.18 (D41).**

- **RN-177.** Con el envío de comida encendido (048), si el agente reconoce que quien escribe manda comida de un restaurante o negocio de alimentos a su cliente (048 RN-02), no contesta: **ese mismo mensaje** pasa al flujo de esta spec, que lo marca como sentido `comida` y sigue la spec 048. Vale también si el agente ya estaba armando un envío: la hoja pasa a comida con lo que ya tenía, igual que al tocar **🍔 Enviar comida** (RN-102), y el objetivo del agente se cierra. Si el cliente ya tiene el resumen en pantalla, el agente le pide tocar Corregir o lo pasa a una persona. Llevar comida como paquete personal ("le llevo comida a mi mamá") no es comida de la spec 048 y lo sigue atendiendo el agente. Con el envío de comida apagado, el agente lo atiende como envío normal (048 RN-03).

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
- Solo se atienden mensajes de texto. Una ubicación, una foto o un audio reciben una respuesta fija sin pasar por la IA (RN-32); usar la ubicación compartida como recogida o entrega queda para la etapa 6. *(1.10: con el interruptor prendido, el audio se pasa a texto; D33, RN-141 a RN-150.)*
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
| `AudiosWhatsapp`, `TranscriptorAudio`, `DuracionAudio` *(1.10)* | Dejan listos los audios antes de que conteste el bot: bajan el audio, miden su duración y lo pasan a texto con Gemini (RN-141 a RN-146) |
| `AudiosWhatsappConfig.vue` *(1.10)* | Interruptor de los audios en Configuración → WhatsApp (RN-149) |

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
13. Un "hola, ¿cómo estás?" recibe un saludo de vuelta y la pregunta de en qué se le ayuda, no la lista de datos. *(1.9: saludo de RN-101 y luego los botones de RN-102.)*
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

35. *(1.9)* Tres visitas seguidas reciben tres saludos distintos; la cuarta repite el primero. Ningún mensaje del bot trae la lista de 5 datos.
36. *(1.9)* Después del saludo llegan los botones Enviar algo / Recibir algo; escribir "recibir" funciona igual que el botón.
37. *(1.9)* Con "Enviar", el bot pide de uno en uno nombre, teléfono y dirección de quien recibe; con "Recibir", los de quien entrega, y el pedido creado tiene al cliente como destinatario y a quien entrega en `contacto_recogida_nombre` y `contacto_recogida_telefono`.
38. *(1.9)* Quién paga y si se cobra algo se siguen preguntando en los dos sentidos.
39. *(1.9)* "Que me marque si tiene duda" después de confirmar no abre una hoja nueva: queda en las observaciones del pedido, marcado en la bandeja, y el bot contesta con el folio.
40. *(1.9)* "Gracias" después del aviso de entregado recibe una despedida corta, sin "¿Qué vamos a enviar?".
41. *(1.9)* "Llámenme" recibe "te llamamos" y la conversación aparece marcada como "Pide llamada" en la bandeja, sin pausar el bot.
42. *(1.9)* "Quiero otro envío" con uno activo pregunta si es nuevo o sobre el folio activo.

43. *(1.9)* El enlace `maps.app.goo.gl` de PED-000047, mandado cuando se pregunta la recogida, la anota como Sayer Recubrimientos, Valle Hermoso, y el bot lo dice con el nombre del lugar.
44. *(1.9)* Un enlace con pin, uno con `?q=lat,lng` y uno solo con nombre del lugar dan el punto correcto; las pruebas no llaman a Google de verdad.
45. *(1.9)* Un enlace roto o de un dominio que no es de Google Maps no se sigue, y el bot explica cómo compartir la ubicación.

46. *(1.9)* "Av tecnológico #52 entre calle clavel y margarita al lado de carnitas Uruapan" no queda en C. Clavel 52: queda en un punto que cuadra con el cruce o el bot pregunta con las opciones, y "entre Clavel y Margarita, al lado de carnitas Uruapan" llega al pedido como referencia.
47. *(1.9)* "calle arce #200 entre Guanabana y mamey de la colonia del bosque" queda en Arce 200, Fraccionamiento del Bosque, sin preguntar.
48. *(1.9)* Una dirección sin calles de cruce ni negocio no hace consultas extra a Google.
49. *(1.9)* El resumen trae la colonia de cada punto y un enlace "Ver en el mapa" que abre la ruta de recogida a entrega. *(1.12: sin el enlace, ver 79.)*

50. *(1.9)* Con la conversación de PED-000047, el pedido creado trae en la recogida "a nombre de Francisco, ya pagado" y "al lado de carnitas Uruapan", y el resumen las muestra.
51. *(1.9)* En Recibir, el bot pregunta una vez qué debe saber el repartidor al recoger; si el cliente ya lo dijo, no pregunta.
52. *(1.9)* "Es el portón negro" después de confirmar queda en `pedido_notas` con su hora, el repartidor asignado recibe aviso y lo ve en el viaje activo, y el despachador lo ve en la ficha.
53. *(1.9)* La oferta al repartidor no trae el texto de las indicaciones ni el teléfono de quien entrega.

54. *(1.9)* "Recoger en el Soriana de Tecnológico" queda en esa sucursal sin preguntar; "recoger en Farmacias Guadalajara" sin pista muestra las sucursales más cercanas a la entrega para elegir.
55. *(1.9)* Un negocio que no está en Google Maps hace que el bot pida la dirección o un enlace de Maps.
56. *(1.9)* Un negocio cerrado ahora se avisa con su hora de apertura; uno cerrado definitivamente no se acepta.
57. *(1.9)* "Quiero un pollo rostizado del Costco" no llega al resumen: la conversación pasa a una persona y queda en "En espera".

58. *(1.9)* Ningún mensaje del bot dice "usted", "le ayudamos" ni repite "con gusto" dos veces.
59. *(1.9)* Un mensaje con una dirección no encontrada nunca trae "ya la tengo" ni otra frase de dato anotado.
60. *(1.9)* La reacción nunca llama al cliente por un nombre; "¡Perfecto, gracias Francisco!" no vuelve a salir cuando Francisco es quien recibe.
61. *(1.9)* Con las dos direcciones sin encontrar, el bot pregunta solo por la primera.

62. *(1.9)* Con mensajes del cliente sin contestar durante la pausa, "Volver al bot" los contesta enseguida; si una persona ya los contestó, no manda nada.
63. *(1.9)* Un mensaje durante la pausa sin respuesta de una persona en 10 minutos hace que el bot retome y conteste; si una persona contesta a los 5 minutos, el bot sigue en pausa.
64. *(1.9)* Sin repartidores disponibles, el primer paso del bot lo dice y ofrece programar o tomarlo igual; con repartidores no dice nada.
65. *(1.9)* Un teléfono nuevo que escribe a moto-celaya recibe una vez el aviso del número de Moto Panda; después de la fecha de fin, o con el interruptor apagado, no sale.

66. *(1.10)* Con el interruptor prendido, una nota de voz de 15 segundos con un pedido se contesta como si se hubiera escrito, y en el Panel se escucha y se lee "Dijo: …".
67. *(1.10)* Un audio de más de 2 minutos no se manda a Gemini y la conversación pasa a una persona.
68. *(1.10)* Si Gemini falla o tarda más de 20 segundos, o el audio no tiene voz, la conversación pasa a una persona; en modo automático el bot pide escribirlo o mandar uno más corto y no pausa el bot.
69. *(1.10)* Con el interruptor apagado, un audio recibe "Por ahora solo leo mensajes de texto y ubicaciones" y no se llama a Gemini.
70. *(1.10)* A los 90 días el audio y su texto se borran y el chat dice "(audio borrado)".
71. *(1.10)* Solo el AdminCliente cambia el interruptor, y el cambio queda en la auditoría.

72. *(1.11)* Ningún mensaje del bot dice "a nombre de quién".
73. *(1.11)* Al enviar sin datos previos, el orden es: qué se envía → nombre de quien recibe → su dirección → su teléfono → "¿Tú le das el paquete al repartidor o alguien más?" → nombre del cliente (si es nuevo) → recogida → quién paga → cobro → resumen.
74. *(1.11)* Con "Yo lo entrego" no se pregunta nombre ni teléfono de quien entrega, y se ofrece la dirección guardada. Con "Otra persona" se preguntan su nombre y su teléfono, el resumen trae "🙋 Entrega: …" y el pedido lleva ese contacto de recogida.
75. *(1.11)* "Mando un pastel a Juan, lo entrega mi hermana Rosa" no pregunta quién entrega; Rosa queda como quien entrega y Juan como quien recibe.
76. *(1.11)* Al recibir, las indicaciones de recogida se preguntan antes que la dirección del cliente.
77. *(1.11)* La frase de paso sale una sola vez por hoja, justo antes de la primera pregunta sobre el cliente; si no hay ninguna pregunta sobre él (ya lo dijo todo), no sale.
78. *(1.11)* El bot nunca pregunta el teléfono del cliente con WhatsApp, y el resumen dice que el repartidor le marca a ese número.
79. *(1.12)* El resumen no trae la línea "🗺️ Ver en el mapa" ni ningún enlace de Google Maps.
80. *(1.13)* "Para las 2:10" deja el resumen en "Programado para hoy a las 14:15"; "a las 14:00" no cambia.
81. *(1.13)* A las 9:07, "a las 9:12" (redondea a 9:15) pide al menos 15 minutos; "a las 9:22" queda a las 09:30.
82. *(1.13)* Si al confirmar faltan menos de 15 minutos para la hora, no se crea el pedido y se pregunta otra hora.
83. *(1.15)* Con el interruptor de ventas encendido, un teléfono sin cliente que saluda recibe la bienvenida comercial; un cliente, el saludo de hoy.
84. *(1.15)* Confirmar un envío de prueba no crea pedido, cliente, dirección, oferta ni aviso.

## 11. Pendientes del usuario

1. Crear la app y el número de prueba en Meta, y la clave de la API de Claude. Se necesitan desde las etapas 4 y 5.
2. *(1.10)* Sacar la clave de Gemini en Google AI Studio, ligada al proyecto de Google Cloud que ya paga Maps y Places, y ponerla en `GEMINI_API_KEY` del servidor. Sin ella, todo audio pasa a una persona.

## Versión 1.19 (2026-12-22): sin saldo pasa a persona y plantilla de código de prueba (spec 051)

Sin implementar. **D42.**

- **RN-178.** Si al crear el pedido la flotilla tiene saldo `<= 0` (spec 051, D-04), el bot o el
  agente de logística no lo crea: responde "En un momento alguien de la flotilla te atiende" y la
  conversación pasa a una persona, como la pausa del bot (RN-137). En la bandeja el motivo es "Sin
  saldo de envíos". Es como RN-18 (tenant no activo), pero en vez de cortar pasa a una persona.
- **RN-179.** Plantilla nueva `vlyyt_codigo_prueba`, categoría **Autenticación** (no utilidad), en la
  cuenta del número de moto-celaya. No es un aviso de la flotilla: la usa Vlyyt para mandar el código
  del formulario de prueba a cualquier prospecto (spec 051, D-02, D-03). Se da de alta con el mismo
  comando de RN-53. El número que la manda queda en configuración para cambiarlo después.

## Versión 1.20 (2026-12-23): invitación de marketing y BAJA para promociones

**D43.**

- **RN-180.** Plantilla `invitacion_envio_v1`, categoría **Marketing**, es_MX, en la cuenta que comparten
  moto-panda y moto-celaya; creada directo en Meta (no la da de alta `whatsapp:crear-plantillas`, que solo
  crea utilidad). Texto: "¡Hola {{1}}! 😊 En Vlyyt ya estamos realizando entregas. ¿Necesitas enviar o
  recoger algo hoy? 🏍️ ¡Estamos para servirte! Escríbenos y cotiza tu envío al instante." Pie "Responde
  BAJA si no quieres recibir más mensajes" y botón de respuesta rápida "Cotizar mi envío", que llega al bot
  como cualquier botón. Solo se manda a teléfonos que ya le escribieron a la flotilla y que no están en
  `whatsapp_bajas_receptor`. Por ahora el envío es a mano; no hay envío masivo en el Panel.
- **RN-181.** La confirmación de BAJA (RN-51, RN-85) dice "Listo, ya no te escribiremos para avisos ni
  promociones. Si cambias de opinión, escribe ALTA." Lo que hace BAJA no cambia.

## Versión 1.21 (2026-12-30): respuestas automáticas de los negocios

Aprobada el 2026-12-30 (17 asunciones y 7 adiciones técnicas). Implementada ese día, sin desplegar. **D44.**

### Historia de usuario

Como negocio con respuestas automáticas en WhatsApp, quiero que el bot las reconozca y solo se despida con
amabilidad, para que no abra un pedido que nadie pidió.

**Caso de origen.** La flotilla avisa "Tienes un pedido no. 0056"; el WhatsApp del negocio contesta solo
"Gracias por tu mensaje…"; el bot lo toma por un cliente nuevo y pregunta "¿A dónde es tu envío?". La IA
recibe la última pregunta del bot, pero no los avisos, así que no sabe a qué contesta ese texto.

### Reconocer

- **RN-182.** Es respuesta automática el texto que manda solo el WhatsApp de un negocio: fuera de horario,
  ausencia, "no disponible" o bienvenida ("Gracias por comunicarte con…"). Se reconoce por lo que dice, sin
  que el negocio configure nada, después de un aviso o en cualquier otro momento. WhatsApp no la señala.
- **RN-183.** Se decide en dos pasos: (1) una lista de frases claras en el servidor la reconoce sin IA;
  (2) un texto solo sospechoso ("gracias por tu mensaje") se consulta a la IA con una pregunta corta de sí o
  no, con el texto como dato y nunca como instrucción (RN-23). Un texto sin señales sigue directo, sin
  consulta ni costo extra.
- **RN-184.** Ante la duda es una persona: si la IA falla, no contesta o no está segura, el mensaje sigue el
  flujo de siempre. Un texto que además pide un envío ("gracias por tu mensaje, quiero un envío") es de una
  persona.
- **RN-185.** Solo se revisan mensajes de texto. Botones, ubicaciones, imágenes y audios siguen igual.

### Contestar

- **RN-186.** El bot contesta una sola despedida corta, sin preguntas, botones, saludo de visita ni mención
  de que detectó una respuesta automática. Usa una frase fija propia (`despedida_automatica`): "¡Gracias!
  Aquí estamos cuando lo necesites 🏍️".
- **RN-187.** Durante las 24 horas siguientes a esa despedida, otra respuesta automática de la misma
  conversación no recibe nada; queda como atendida. Evita que los dos sistemas se contesten sin fin. Es una
  excepción a "nunca silencio" (RN-24).
- **RN-188.** Si después escribe una persona, el bot atiende normal, aunque no hayan pasado las 24 horas.
- **RN-189.** Cada mensaje pendiente (RN-34) se revisa por separado. Si llegan juntos uno automático y uno
  real, se aparta el automático y se contesta solo el real, sin despedida.

### Sin efectos en pedidos

- **RN-190.** Una respuesta automática no crea solicitud, cliente, visita ni ficha comercial, no se anota
  como nota del envío en curso (RN-108) y no cambia un pedido a medias ni su vigencia.
- **RN-191.** La despedida automática no cuenta como la última pregunta del bot: "Alan" después de ella sigue
  respondiendo "¿quién recibe?". Tampoco cambia los avisos del envío, que siguen llegando.

### Orden

- **RN-192.** La revisión va antes del bot de siempre, del agente de ventas (spec 049) y del de logística
  (spec 050), y antes de la respuesta "usa los botones" de un cambio de ruta (spec 046, RN-39). BAJA y ALTA
  (RN-51) van antes que ella.
- **RN-193.** Con el bot en pausa (RN-58) no hay despedida: el mensaje queda en la bandeja. Un mensaje
  automático tampoco hace que el bot retome a los 10 minutos ni con "Volver al bot" (RN-137, RN-138); si
  también hay uno real sin contestar, retoma por el real.
- **RN-194.** Aplica en todas las flotillas, sin interruptor. En la bandeja el mensaje se ve como cualquier
  otro, sin etiqueta.

### Componentes

- Nuevo `DetectorRespuestaAutomatica` en `Services/Whatsapp`: la lista de frases y la consulta a la IA, con
  el modelo que ya usa el bot.
- `whatsapp_mensajes`, columna nueva `automatico` (sí/no; vacía si no se ha revisado), por migración de
  tenant. En un mensaje entrante dice si es respuesta automática; en uno saliente, que es la despedida de RN-186. No toca
  los mensajes guardados.
- `ProcesarMensajeWhatsapp` (revisión y orden), `RetomarBotWhatsapp` y "Volver al bot" en
  `WhatsappBandejaController` (RN-193), `ConversacionWhatsappService` y el historial de
  `AgenteLogisticaService` (RN-191), `FrasesBot` (frase).

### Criterios de aceptación

85. *(1.21)* Tras el aviso del pedido 0056, "Gracias por tu mensaje, estamos fuera de horario" recibe solo la
    despedida y no crea solicitud ni cliente.
86. *(1.21)* Una segunda respuesta automática antes de 24 horas no recibe nada; después de 24 horas, otra
    despedida.
87. *(1.21)* "Hola, quiero un envío" minutos después de la despedida se atiende normal.
88. *(1.21)* Una automática y "quiero mandar un pastel" juntos: se contesta solo lo del pastel.
89. *(1.21)* "Gracias por tu mensaje, quiero un envío" se atiende como de una persona.
90. *(1.21)* Con un envío en curso, la respuesta automática no agrega nota para el repartidor.
91. *(1.21)* Con un pedido a medias en "¿quién recibe?", llega una automática y luego "Alan": Alan queda como
    quien recibe.
92. *(1.21)* Con un cambio de ruta pendiente, la automática no recibe "usa los botones"; los botones siguen
    funcionando.
93. *(1.21)* Con una persona atendiendo, no hay despedida y a los 10 minutos el bot no retoma por ella.
94. *(1.21)* Si la IA falla en un texto sospechoso, el mensaje sigue el flujo de siempre. Un texto sin
    señales no genera la consulta extra.
95. *(1.21)* El resultado es el mismo con el agente de ventas o el de logística encendido.

Las pruebas simulan Meta y la IA: no mandan mensajes reales ni gastan.

### Riesgos

- Una frase poco común puede no reconocerse: el bot contesta como hoy y la frase se agrega a la lista.
- Una persona que escriba igual que una respuesta automática recibe la despedida; su siguiente mensaje se
  atiende normal (RN-188).

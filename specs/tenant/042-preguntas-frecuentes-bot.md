# SPEC-042 — Preguntas frecuentes del bot de WhatsApp

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-042 |
| Módulo | Pedidos / Canal WhatsApp: respuestas a preguntas frecuentes |
| Versión | 1.7 |
| Estado | Aprobada el 2026-12-14. 1.1 del 2026-12-14: pregunta `donde_va_mi_envio` con respuesta del servidor (spec 043). 1.2 del 2026-12-15: pregunta `como_funciona` (qué es el servicio en general). 1.3 del 2026-12-15: "Inf" / "Información" contesta `como_funciona` con las ventajas. 1.4, reescrita el 2026-12-15: sin pregunta de cierre cuando el cliente se despide (D-09, RN-04). 1.5 del 2026-12-16: pregunta `horario` con horario fijo de 8:00 a 20:00 (D-10, RN-13) y respuesta de `agendar` al día con los programados de spec 031 v1.3 (D-11, RN-14). 1.6 del 2026-12-20: la respuesta de `agendar` dice 15 minutos de anticipación en lugar de media hora (spec 031 v1.13, RN-14). 1.7 del 2026-12-20 (sin implementar): con el agente de ventas encendido, `precio` contesta las tarifas de la flotilla y `como_funciona` invita a la prueba para prospectos (spec 049; D-12, RN-15) |
| Depende de | SPEC tenant/031 (pedidos por WhatsApp; D17, D23, D28, RN-22 a RN-24, RN-61 a RN-63, RN-77) |
| Reemplaza | — |

---

## 1. Historia de usuario

Como cliente que escribe por WhatsApp quiero que el bot conteste mis dudas ("¿aceptan tarjeta?",
"¿hasta dónde llegan?") en lugar de repetirme la pregunta del pedido, para resolverlas sin esperar a
una persona.

## 2. Objetivo

Hoy una duda del cliente se clasifica como `otra` y el bot sigue con la pregunta pendiente del
pedido, sin contestarla. Con esta spec el bot reconoce las preguntas frecuentes, contesta con un
texto fijo y aprobado, y retoma el pedido donde iba.

## 3. Alcance

**Incluye**

- Un archivo con las preguntas y respuestas, el mismo para todas las flotillas.
- Reconocer la pregunta en la misma llamada a la IA de spec 031.
- Contestar y retomar la pregunta pendiente del pedido.
- Responder qué hacer cuando la duda no está en el archivo.

**No incluye**

- Una pantalla para editar las preguntas. Se edita el archivo y se despliega.
- Respuestas distintas por flotilla, salvo las variables.
- Que la IA redacte respuestas.

## 4. Decisiones

| # | Decisión |
|---|---|
| D-01 | Las preguntas y respuestas viven en `backend/resources/whatsapp/preguntas-frecuentes.json`, el mismo para todas las flotillas. Lo que cambia por flotilla va como variable entre llaves (`{telefono_flotilla}`, `{nombre_flotilla}`, `{porcentaje_regreso}`) |
| D-02 | La IA solo elige el `id` de la pregunta, o ninguno. La respuesta sale tal cual del archivo, como las demás frases fijas (spec 031, D17). La IA no redacta respuestas |
| D-03 | La elección va en la misma llamada de la extracción (spec 031, RN-22): sin costo ni demora extra |
| D-04 | Una pregunta que no está en el archivo no se inventa: el bot dice que no tiene esa información y da el teléfono de la flotilla o la opción de hablar con una persona |
| D-05 | Spec aparte de la 031 porque esa ya es muy larga; la 031 la referencia en su D24 |
| D-06 | Versión 1.1 (2026-12-14): la pregunta `donde_va_mi_envio` ("¿dónde va mi envío?") es la única cuya respuesta no sale del archivo: la arma el servidor con el enlace de seguimiento del pedido activo. Detalle en spec tenant/043, RN-20 |
| D-07 | Versión 1.2 (2026-12-15): pregunta nueva `como_funciona` para "¿cómo funciona Moto Panda?" o "¿qué hacen ustedes?", que el cliente usa para preguntar por el servicio en general y no por cómo se hace un pedido. Explica el servicio en cuatro pasos; la pregunta de cierre la pone RN-04. El ejemplo "¿cómo funciona?" sale de `como_pedir`, para que la IA no confunda las dos preguntas |
| D-08 | Versión 1.3 (2026-12-15): "Inf", "Info", "Información por favor", "Quiero información" o "Informes" piden conocer el servicio y se contestan con `como_funciona`, que ahora agrega las ventajas. Una sola respuesta para "¿cómo funciona?" y para "información", así no hay dos textos casi iguales que mantener. "Información de mi envío" sigue siendo `donde_va_mi_envio` |
| D-09 | Si el cliente pregunta y en el mismo mensaje se despide ("¿cuánto cuesta? luego te escribo"), el bot contesta la duda y no agrega la pregunta de cierre, para no insistir (spec 031, D28 y RN-77) |
| D-10 | Versión 1.5 (2026-12-16): muchos clientes preguntan por los horarios ("¿qué horarios tienen?", "¿en qué horario puedo pedir?"). Pregunta nueva `horario` con texto fijo: de 8 de la mañana a 8 de la noche, igual para todas las flotillas y todos los días. Es provisional: más adelante el horario saldrá de una configuración (probablemente `horario_atencion` de spec 035, que ya existe por flotilla). El bot solo informa: no deja de tomar pedidos fuera de ese horario |
| D-11 | Versión 1.5 (2026-12-16): la respuesta de `agendar` decía "por WhatsApp solo tomamos envíos para lo antes posible", que quedó vieja desde spec 031 v1.3 (D26, programados para hoy o mañana). Se reescribe para invitar a programar y decir los límites que el sistema ya valida (spec 031, RN-67) |
| D-12 | Versión 1.7 (2026-12-20): con el interruptor `agente_ventas_whatsapp` de la spec 049 encendido, la respuesta de `precio` deja de ser texto fijo sin cifras y la arma el servidor con las tarifas de la configuración de la flotilla (banderazo, km incluidos, km adicional y, si está encendida, la tarifa nocturna). Apagado, todo sigue igual. |

## 5. Actores y permisos

| Actor | Qué hace |
|---|---|
| Cliente | Pregunta por WhatsApp |
| Dueño del sistema | Edita el archivo y lo despliega |

## 6. Reglas de negocio

- **RN-01.** Cada pregunta del archivo tiene `id` único, `pregunta`, `ejemplos` (cómo la escriben los clientes) y `respuesta`. Las respuestas solo dicen lo que el sistema ya hace; nunca horarios, pesos, objetos prohibidos ni formas de pago que el sistema no conoce. *(Versión 1.5)* Excepción: el horario de `horario` (RN-13), que el dueño fijó en 8:00 a 20:00 mientras no haya configuración.
- **RN-02.** La IA recibe la lista de `id`, preguntas y ejemplos, y devuelve en `pregunta_frecuente` el `id` que corresponde al mensaje, o vacío. Un `id` que no existe en el archivo se ignora (spec 031, RN-23).
- **RN-03.** Si el mensaje trae una pregunta frecuente, el bot contesta su respuesta con las variables de la flotilla. Una variable sin valor (por ejemplo, la flotilla sin teléfono) usa el texto de contacto de spec 031 (`contacto_sin_telefono`).
- **RN-04.** Si había un pedido a medias, después de la respuesta el bot retoma la pregunta pendiente en el mismo mensaje. Si no lo había, termina con la pregunta de en qué puede ayudar (spec 031, frase `en_que_ayudo`). Si la IA marca la intención `despedida` (spec 031, RN-77), no hay pregunta de cierre ni recordatorio de botones (RN-08): solo la respuesta, con la reacción antes si la hay.
- **RN-05.** Si el mismo mensaje trae datos del pedido, se anotan como siempre y además se contesta la duda.
- **RN-06.** Si el cliente pregunta el precio y la hoja ya tiene recogida y entrega, el bot da el precio real calculado por el servidor, no el texto genérico. Sin las dos direcciones, contesta el texto del archivo.
- **RN-07.** Si la IA marca la intención `pregunta_no_frecuente` (una duda sobre el servicio que no está en el archivo), el bot dice que no tiene esa información y da el contacto de la flotilla; no pausa el bot ni marca la conversación. Si el cliente pide una persona, aplica spec 031, RN-59.
- **RN-08.** La respuesta del archivo nunca reemplaza el resumen con botones: con el pedido en confirmación, se contesta la duda y se recuerdan los botones (spec 031, `pulsa_boton`).
- **RN-09.** La reacción corta de spec 031 (D23) puede ir antes de la respuesta, con sus mismos límites (RN-61).
- **RN-10.** *(Versión 1.1)* `donde_va_mi_envio` está en el archivo con sus ejemplos para que la IA la reconozca, pero su `respuesta` queda vacía: la contesta el servidor según la spec 043, RN-20 (enlace del pedido activo, "todavía buscamos repartidor", sin envíos o varios enlaces). Se contesta aunque el cliente haya escrito BAJA. Después aplica RN-04.
- **RN-11.** *(Versión 1.2)* `como_funciona` usa la variable `{nombre_flotilla}`, así sirve para cualquier flotilla. Texto aprobado:
  > En {nombre_flotilla} llevamos tus envíos en moto 🏍️ Así funciona:
  > 1. Me dices por aquí qué enviamos, dónde lo recogemos y a dónde lo llevamos.
  > 2. Te enseño un resumen con el precio y tú lo confirmas.
  > 3. Un repartidor lo recoge y lo entrega. Te aviso cada paso y te mando un enlace para seguirlo en el mapa.
  > 4. El envío se le paga al repartidor, tú o quien recibe.

  No termina con pregunta: la de cierre la agrega RN-04 ("¿Qué vamos a enviar hoy?" o la pregunta pendiente del pedido), para no mandar dos preguntas seguidas.
- **RN-12.** *(Versión 1.3)* `como_funciona` también responde a "Inf", "Info", "Información por favor", "Quiero información" e "Informes" (van en sus `ejemplos`). Las instrucciones de la IA dicen además que una palabra suelta como "info" o "información" es esta pregunta, no `saludo_o_charla` ni `pregunta_no_frecuente`. "Información de mi envío" o "¿info de mi pedido?" es `donde_va_mi_envio` (se agrega como ejemplo ahí). A los cuatro pasos de RN-11 se suman las ventajas, que solo dicen lo que el sistema ya hace (RN-01). Texto aprobado completo:
  > En {nombre_flotilla} llevamos tus envíos en moto 🏍️ Así funciona:
  > 1. Me dices por aquí qué enviamos, dónde lo recogemos y a dónde lo llevamos.
  > 2. Te enseño un resumen con el precio y tú lo confirmas.
  > 3. Un repartidor lo recoge y lo entrega. Te aviso cada paso y te mando un enlace para seguirlo en el mapa.
  > 4. El envío se le paga al repartidor, tú o quien recibe.
  >
  > Ventajas:
  > • Todo desde WhatsApp, sin descargar nada.
  > • Sabes el precio antes de confirmar.
  > • Ves a tu repartidor en el mapa mientras lleva tu envío.
  > • Si vendes por internet, el repartidor le cobra el producto a tu cliente.

  No menciona envíos programados: la respuesta de `agendar` todavía dice "solo lo antes posible" y se contradirían (*versión 1.5:* `agendar` ya está al día, RN-14; `como_funciona` no cambia). Sigue sin pregunta al final (RN-04).
- **RN-13.** *(Versión 1.5)* Pregunta nueva `horario`. Ejemplos: "¿qué horarios tienen?", "¿qué horario manejan?", "¿en qué horario puedo pedir?", "¿a qué hora abren?", "¿a qué hora cierran?", "¿trabajan los domingos?", "¿siguen abiertos?". Texto aprobado, sin variables:
  > Te atendemos de 8 de la mañana a 8 de la noche 🕗 Si quieres, puedes pedir tu envío desde ahora.

  Se contesta igual a cualquier hora y cualquier día; no consulta `horario_atencion` ni bloquea pedidos (D-10). Después aplica RN-04. Las instrucciones de la IA no cambian: basta con la pregunta y sus ejemplos.
- **RN-14.** *(Versión 1.5)* Nueva respuesta de `agendar`, que se suma a sus ejemplos "¿puedo programar un envío?" y "¿lo pueden recoger mañana temprano?":
  > Sí 🗓️ Puedes programar tu envío para hoy o para mañana: mientras armamos tu pedido, dime a qué hora lo necesitas, por ejemplo "mañana a las 4 de la tarde". Necesito al menos media hora de anticipación. Para otro día, comunícate con la flotilla al {telefono_flotilla}.

  *(Versión 1.6)* "Necesito al menos media hora de anticipación." cambia a "Necesito al menos 15 minutos de anticipación.", porque spec 031 v1.13 (RN-161) baja la anticipación a 15 minutos en todo el sistema. El resto del texto no cambia.

  Solo dice lo que valida spec 031, RN-67 (hoy o mañana, 30 minutos mínimo; 15 desde la 1.13). No menciona el horario: si la hora queda fuera de `horario_atencion`, el bot ya lo dice al validar.

- **RN-15.** *(Versión 1.7)* Con el agente de ventas encendido (spec 049, RN-01):
  - `precio` se contesta con las tarifas de la flotilla (spec 049, RN-12 a RN-15); sin tarifas configuradas, con el texto del archivo. RN-06 no cambia: con las dos direcciones, el precio real.
  - `como_funciona` de un prospecto sin pedido a medias se contesta con el texto de la spec 049, RN-09, que invita a la prueba con botones. Para un cliente, o con un pedido a medias, sigue RN-11 / RN-12 y RN-04.
  - Sin pedido a medias, la respuesta lleva los botones de la spec 049 en lugar de la pregunta de cierre de RN-04.

## 7. Cambios en archivos

| Archivo | Cambio |
|---|---|
| `resources/whatsapp/preguntas-frecuentes.json` | Ya existe (2026-12-14). *(Versión 1.2)* 17 preguntas: se agrega `como_funciona` y se quita "¿cómo funciona?" de los ejemplos de `como_pedir`. *(Versión 1.3)* `como_funciona` suma ejemplos de "información" y las ventajas; `donde_va_mi_envio` suma "información de mi envío". *(Versión 1.5)* 18 preguntas: se agrega `horario` (RN-13) y cambia la respuesta de `agendar`, con dos ejemplos más (RN-14) |
| `App\Services\Whatsapp\PreguntasFrecuentes` (nuevo) | Lee el archivo, da la lista para la IA y arma la respuesta con las variables |
| `ExtraccionPedido` | Campo `pregunta_frecuente` e intención `pregunta_no_frecuente` |
| `ExtractorPedidoIA` | Manda la lista de preguntas en la llamada. *(Versión 1.3)* Regla: "info" o "información" sola es `como_funciona` |
| `ConversacionWhatsappService` | Contesta, retoma el pedido y da el precio real (RN-03 a RN-08) |
| `FrasesBot` | Frase `sin_informacion` para RN-07 |
| `specs/tenant/031-pedidos-por-whatsapp.md` | D24 y la intención nueva. *(Versión 1.5)* Nota en D26: la respuesta de `agendar` ya invita a programar |

## 8. Criterios de aceptación

1. "¿Aceptan tarjeta?" sin pedido a medias recibe la respuesta de `forma_de_pago` con el teléfono de la flotilla y la pregunta de en qué se ayuda.
2. Con el pedido a medias en "dirección de entrega", "¿hasta dónde llegan?" recibe la respuesta de `cobertura` y, en el mismo mensaje, otra vez la pregunta de la dirección.
3. "¿Cuánto cuesta?" con recogida y entrega ya anotadas da el precio real; sin ellas, el texto del archivo.
4. Un `id` inventado por la IA no se contesta.
5. Una duda fuera del archivo recibe "no tengo esa información" y el contacto; el bot no se pausa.
6. Con el resumen en pantalla, una pregunta frecuente se contesta y se recuerdan los botones.
7. Ninguna respuesta del bot a una pregunta frecuente contiene texto redactado por la IA, salvo la reacción de spec 031.
8. *(Versión 1.2)* "¿Cómo funciona Moto Panda?" recibe la respuesta de `como_funciona` con el nombre de la flotilla, no la de `como_pedir`.
9. *(Versión 1.3)* "Información por favor" o "Inf" recibe la respuesta de `como_funciona` con los pasos, las ventajas y el nombre de la flotilla, más la pregunta de cierre; no "no tengo esa información" ni solo el saludo.
10. "¿Cuánto cuesta? Luego te escribo" recibe la respuesta de `precio` sin la pregunta de cierre.
11. *(Versión 1.5)* "¿Qué horarios tienen?" recibe el texto de `horario` (8 de la mañana a 8 de la noche) y la pregunta de cierre, a cualquier hora; si después manda los datos de un pedido a las 21:00, el bot lo toma como siempre.
12. *(Versión 1.5)* "¿Me lo pueden recoger mañana?" recibe la respuesta nueva de `agendar` con el teléfono de la flotilla; ya no dice "solo lo antes posible".

## 9. Pruebas automáticas

En `tests/Feature/WhatsappAsistenteTest.php`, con la IA simulada: los criterios 1 a 6, más que el
archivo real carga, no tiene `id` repetidos y todas sus variables existen. *(Versión 1.2)* Prueba de que
`como_funciona` existe y se arma con el nombre de la flotilla. *(Versión 1.3)* Prueba de que "Información por favor" recibe los pasos y las ventajas. *(Versión 1.5)* Criterios 11 y 12.

## 10. Plan de implementación

1. Servicio `PreguntasFrecuentes` y prueba de carga del archivo.
2. Campo e intención nuevos en la extracción, y lista en la llamada a la IA.
3. Respuesta y retoma en la conversación.
4. Spec 031 y despliegue.

## 11. Riesgos

- **La IA elige una pregunta equivocada.** El cliente recibe una respuesta que no pidió. Los ejemplos de cada pregunta lo reducen; si pasa seguido, se agregan ejemplos.
- **El archivo crece mucho.** Cada pregunta agrega texto a cada llamada a la IA. Con 17 preguntas es poco; arriba de 50 habría que revisarlo.
- *(Versión 1.5)* **Dos horarios distintos.** `horario` dice 8:00 a 20:00 para todos, pero los programados se validan contra `horario_atencion` de cada flotilla (spec 031, RN-67). Si una flotilla configura otro horario, el bot diría dos cosas distintas. Se resuelve cuando `horario` lea la configuración (D-10).

## 12. Adiciones técnicas aprobadas

1. La IA solo elige el `id`; la respuesta es texto fijo (D-02).
2. Misma llamada a la IA (D-03).
3. Precio real cuando ya hay dos direcciones (RN-06).
4. Validación del `id` en el servidor (RN-02).

## 13. Asunciones aprobadas

1. El bot contesta la duda en lugar de la pregunta pendiente.
2. Después retoma el pedido donde iba.
3. Si el mensaje trae datos y una duda, hace las dos cosas.
4. Las respuestas son las mismas para todas las flotillas, salvo las variables.

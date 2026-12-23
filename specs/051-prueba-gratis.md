# SPEC-051 — "Quiero una prueba": registro del prospecto y flotilla de prueba

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-051 |
| Módulo | Sitio público (landing) / Admin central / Panel del tenant / App de repartidores / WhatsApp |
| Versión | 1.0 |
| Estado | Aprobada el 2026-12-22 (asunciones A-01 a A-22 con la #9 cambiada, preguntas nuevas P-01 y P-02, adiciones T-01 a T-05, decisiones D-01 a D-07, asunciones agregadas AE-01 a AE-03). Implementada el 2026-12-22, sin desplegar (ver §17) |
| Depende de | SPEC-008 (alta de tenants), SPEC-011 (AdminCliente inicial), SPEC-012 (ciudades), SPEC-010 (paquetes de viajes), SPEC-013 (sitio público y slugs reservados), SPEC tenant/015 (saldo del tenant), SPEC tenant/031 (WhatsApp, plantillas), SPEC tenant/035 (app de clientes), SPEC tenant/037 (autorregistro y código de flotilla), SPEC tenant/047 (Panel de despacho) |
| Versiona | SPEC-008, SPEC-009, SPEC-010, SPEC-011, SPEC-012, SPEC-013 → 1.1, `db/02-base-de-datos.md`, SPEC tenant/003, SPEC tenant/007, SPEC tenant/015, SPEC tenant/031 → 1.19 (D42), SPEC tenant/035 → 1.10, SPEC tenant/037 → 1.2, SPEC tenant/047 → 1.8 |
| Reemplaza | SPEC tenant/015 **RN-C5** (con saldo en cero ya se bloquea la creación de envíos, en todas las flotillas: D-04) |

---

> **Nombres:** las claves, columnas, clases y rutas nuevas son propuestas y pueden cambiar al
> programarlas.

> **Producción:** nada de esta spec se despliega sin autorización expresa del dueño. **Antes de
> desplegar el bloqueo por saldo (D-04) se revisa y se carga el saldo de todas las flotillas
> reales** (§12): con saldo en cero o negativo dejarían de crear envíos en ese instante.

## 1. Historia de usuario

Como prospecto (dueño de una flotilla de reparto o de un negocio con repartidores), quiero tocar
"Quiero una prueba" en la página de Vlyyt y registrarme en un formulario por pasos, para obtener al
momento un Panel de control, acceso para 10 repartidores y 100 envíos sin costo.

**Ejemplo.** Luis tiene 4 repartidores en Celaya y despacha desde su WhatsApp mientras anda en la
calle. Ve un anuncio en Facebook, entra a vlyyt.mx desde su celular y toca **Quiero una prueba**.
Escribe su nombre, correo y celular, el nombre de su negocio "Mandados Luis", elige Celaya, contesta
las dos preguntas, pone su contraseña y acepta el aviso y los términos. Le llega un código por
WhatsApp, lo escribe y ve "Creando tu flotilla…" junto con su código `MAN482` y un botón para
compartirlo por WhatsApp con sus repartidores. A los pocos segundos entra a su Panel con 100 envíos.

## 2. Objetivo

- Que un prospecto pruebe Vlyyt solo, sin que nadie de Vlyyt intervenga.
- Reutilizar lo que ya existe: alta de tenants, AdminCliente inicial, ciudades, paquetes, saldo,
  código de flotilla, app única y autorregistro de repartidores.
- Que el dueño de Vlyyt vea cada prueba nueva, de dónde llegó y cuántos créditos le quedan.

## 3. Alcance

**Incluye**

- Botón "Quiero una prueba" en la landing (A-01) y la página `/prueba` (A-02).
- Formulario de 4 pasos pensado primero para celular (D-01), con código por WhatsApp (D-02).
- Freno contra robots (T-01) y reglas del código (T-02).
- Creación de la flotilla de prueba con 100 envíos de crédito y tope de 10 repartidores.
- Pantalla de espera con pasos animados, código de la flotilla y "Compartir por WhatsApp" (T-03).
- Origen del prospecto, "Llegó por" (T-04), y las respuestas del paso 2 en el panel central.
- Lista de primeros pasos en el Panel (T-05).
- Bloqueo de creación de envíos con saldo en cero en **todas** las flotillas (D-04, D-05).
- Página `/terminos` con los términos de la prueba (D-06).
- Correo de bienvenida al prospecto y aviso al dueño de Vlyyt.
- WhatsApp de soporte del dueño en el formulario, el correo, los primeros pasos y "Comprar envíos" (D-07).

**No incluye**

- Compra de paquetes desde el Panel. Los paquetes los sigue acreditando ADMIN_CENTRAL (spec 010,
  `CreditoPaqueteController`).
- Conectar un número de WhatsApp propio a la flotilla de prueba (A-18). Las respuestas de P-01 solo
  informan.
- Fecha de vencimiento de la prueba (A-15).
- Términos y condiciones completos del servicio para todas las flotillas.
- Seguimiento de prospectos que abandonan el formulario (A-22).

## 4. Decisiones

| # | Decisión |
|---|---|
| D-01 | El formulario y la pantalla de espera se diseñan primero para celular; la computadora se adapta después. Invitar repartidores siempre va con un botón **"Compartir por WhatsApp"** que manda el enlace de la app de Google Play y el código de la flotilla en un solo mensaje |
| D-02 | El celular se confirma con un código de 6 dígitos por WhatsApp, con una plantilla de categoría **Autenticación** (texto fijo y botón "Copiar código"). Sustituye a la asunción #9 original |
| D-03 | El código sale del número de **moto-celaya (56 3919 4419)**, el que hoy se usa menos. El número que manda los códigos queda en configuración (`config/prueba.php`, `PRUEBA_WHATSAPP_PHONE_NUMBER_ID`) para cambiarlo después sin tocar código |
| D-04 | Con saldo en cero o menos, **ninguna flotilla** puede crear envíos nuevos, sea de prueba o real. Reemplaza RN-C5 de la spec tenant/015 |
| D-05 | El bloqueo aplica al Panel, la app de clientes y WhatsApp. En WhatsApp (bot y agente de logística) el pedido no se crea y la conversación **pasa a una persona**, para no perder al cliente |
| D-06 | En el paso 3 el prospecto acepta el aviso de privacidad (`/privacidad`) y los **términos de la prueba**, una página corta nueva en `/terminos` |
| D-07 | **WhatsApp de soporte del dueño: 461 358 1090.** Aparece como enlace `wa.me/524613581090` con mensaje ya escrito en el formulario, el correo de bienvenida, la tarjeta de primeros pasos y "Comprar envíos" (RN-26 a RN-29). Lo atiende el dueño; el bot no lo toca. Queda en configuración (`PRUEBA_SOPORTE_WHATSAPP`) para cambiarlo sin programar |

## 5. Asunciones aprobadas

| # | Asunción |
|---|---|
| A-01 | El botón "Quiero una prueba" va en la parte principal de la landing de vlyyt.mx (junto al título) y se repite al final de la página |
| A-02 | Lleva a una página propia, `vlyyt.mx/prueba`, no a una ventana sobre la landing |
| A-03 | El formulario tiene 4 pasos: (1) tus datos, (2) tu negocio, (3) tu acceso, (4) confirmación del celular |
| A-04 | Paso 1: nombre completo, correo y celular de 10 dígitos |
| A-05 | Paso 2: nombre del negocio o flotilla, ciudad (solo donde opera Vlyyt) y cuántos repartidores tiene hoy. *Más P-01 y P-02 (§6)* |
| A-06 | Paso 3: contraseña del Panel y aceptación del aviso y los términos (D-06) |
| A-07 | La dirección de la flotilla (slug) y su código se generan solos a partir del nombre del negocio |
| A-08 | Una barra arriba muestra el paso actual y se puede regresar sin perder lo escrito |
| A-09 | *Cambiada:* el celular se confirma con un código por WhatsApp (D-02, D-03). El correo no se confirma |
| A-10 | La flotilla se crea sola al momento, sin aprobación de Vlyyt |
| A-11 | El prospecto queda como AdminCliente y entra directo al Panel, sin volver a iniciar sesión |
| A-12 | Hasta 10 repartidores dados de alta mientras siga en prueba; el número 11 no se puede agregar |
| A-13 | Los repartidores se registran como hoy: app única de Google Play y código de la flotilla (spec tenant/037) |
| A-14 | Los 100 créditos son 100 envíos que se descuentan al **entregar**; un cancelado no gasta crédito |
| A-15 | La prueba no vence: dura hasta gastar los 100 envíos |
| A-16 | Con los créditos en cero, el Panel ya no deja crear envíos y muestra un aviso para comprar un paquete; los que ya existían terminan (D-04 lo extiende a todas las flotillas) |
| A-17 | La flotilla de prueba nace con los extras apagados (bot, agente, tarifa nocturna, comida, app de clientes, promociones, etc.) |
| A-18 | Sin número de WhatsApp propio; los envíos se crean desde el Panel |
| A-19 | Una prueba por celular y una por correo; si ya existe, se avisa y se ofrece iniciar sesión |
| A-20 | Al dueño de Vlyyt le llega un aviso de cada prueba nueva y ve la lista de pruebas con créditos restantes |
| A-21 | Correo de bienvenida con el enlace al Panel, el código de la flotilla y el enlace de la app |
| A-22 | Si abandona a medias, no se guarda nada ni se le contacta |

## 6. Preguntas nuevas del paso 2

Las dos son **solo informativas**: cualquier respuesta sigue adelante y se ve en el panel central.

| # | Pregunta | Respuestas |
|---|---|---|
| P-01 | "Para que el sistema atienda a tus clientes por WhatsApp necesitas un número que no esté en ningún celular. ¿Puedes conseguir uno?" | Sí, ya lo tengo · Sí, puedo conseguirlo · No |
| P-02 | "Hoy, ¿quién recibe los pedidos y los reparte entre tus repartidores?" | Tengo una persona dedicada a despachar · Yo despacho desde mi WhatsApp mientras ando en la calle · Todavía no tengo repartidores |

"¿Cuántos repartidores tienes hoy?" (A-05) ofrece: Ninguno · 1 a 5 · 6 a 10 · Más de 10.

## 7. Adiciones técnicas aprobadas

| # | Adición |
|---|---|
| T-01 | **Freno contra robots invisible** (Cloudflare Turnstile en modo administrado, propuesta). Solo pide algo a la persona si tiene dudas. Se verifica en el servidor antes de mandar el código |
| T-02 | **Reglas del código:** vence a los 10 minutos, 5 intentos por código, "Reenviar" se activa al minuto, máximo **3 códigos por celular al día** |
| T-03 | **Pantalla "Preparando tu panel"** con pasos animados, el código de la flotilla y "Compartir por WhatsApp" (D-01) mientras se crea; al terminar entra sola al Panel |
| T-04 | **"Llegó por":** se guarda el origen de cada prospecto y se ve como columna en la lista de pruebas del panel central |
| T-05 | **Primeros pasos** en el Panel: "Invita a tu primer repartidor" (con "Compartir por WhatsApp"), "Crea tu primer envío", "Sigue tu envío en el mapa". Se palomean solos y la lista desaparece al completar los 3 |

## 8. Pantallas

### 8.1 Landing

- Botón primario "Quiero una prueba" en la parte principal y al final (A-01). Lleva a `/prueba`
  conservando los parámetros `utm_*` de la URL (T-04).

### 8.2 `/prueba` — formulario

- Barra de pasos arriba: "1 Tus datos · 2 Tu negocio · 3 Tu acceso · 4 Confirmar" (A-08). En celular
  solo números y el nombre del paso actual.
- Cada paso valida antes de avanzar; "Atrás" conserva lo escrito (en memoria del navegador; nada se
  manda al servidor hasta el paso 3, A-22).
- **Paso 1:** nombre completo, correo, celular (10 dígitos, con +52 fijo a la vista).
- **Paso 2:** nombre del negocio, ciudad (lista cerrada de las ciudades donde opera Vlyyt, §11.4),
  cuántos repartidores, P-01 y P-02.
- **Paso 3:** contraseña (mínimo 8 caracteres, con "ver"), casilla "Acepto el aviso de privacidad y
  los términos de la prueba" con enlaces que abren en pestaña nueva. Botón **"Recibir código por
  WhatsApp"**. Aquí corre el freno contra robots (T-01) y la revisión de duplicados (RN-03).
- **Paso 4:** "Te mandamos un código por WhatsApp al 461 123 4567". Seis casillas, "Reenviar
  código" con cuenta regresiva de 60 s (T-02), "¿No es tu número? Corrígelo" (regresa al paso 1).
  Al acertar pasa a la pantalla de espera.
- En todos los pasos, abajo y en letra chica: "¿Tienes dudas? Escríbenos por WhatsApp", con el
  enlace de soporte (RN-26).

### 8.3 Pantalla de espera (T-03)

- Pasos que se palomean uno tras otro: "Creando tu flotilla…", "Preparando tu Panel…", "Cargando tus
  100 envíos…", "¡Listo!". La animación es del navegador; el último paso solo se palomea cuando el
  servidor responde.
- Tarjeta fija: "El código de tu flotilla es **MAN482**". Botón **"Compartir por WhatsApp"** que abre
  `https://wa.me/?text=…` con: "Únete a Mandados Luis en Vlyyt: descarga la app {enlace de Google
  Play} y usa el código MAN482".
- Si la creación falla: "No pudimos crear tu flotilla. Intenta de nuevo" con botón que repite la
  creación (RN-11).

### 8.4 Panel — primeros pasos (T-05)

- Tarjeta "Primeros pasos" con 3 renglones y su palomita. Visible solo para el AdminCliente de una
  flotilla de prueba, hasta completar los 3.
- Se palomean solos: (1) hay al menos 1 repartidor dado de alta; (2) hay al menos 1 envío creado;
  (3) hay al menos 1 envío que llegó a "en camino" (el prospecto lo pudo seguir en el mapa).
- En celular va arriba de "Viajes en turno"; en computadora, dentro de la tarjeta Viajes en turno
  (spec tenant/047), sobre la lista.
- Renglón fijo abajo de la tarjeta: "¿Necesitas ayuda? WhatsApp 461 358 1090", con el enlace de
  soporte (RN-28). Desaparece junto con la tarjeta.

### 8.5 Panel — sin saldo (D-04)

- "+ Nuevo envío" se ve deshabilitado con el texto "Sin envíos disponibles". Al tocarlo explica:
  "Se acabaron tus envíos. Para seguir, compra un paquete" y el botón "Comprar envíos", que abre el
  WhatsApp de soporte (RN-29).
- El indicador de saldo sobre el mapa (spec tenant/007) sigue como hoy, en rojo.

### 8.6 Panel central — pruebas

- En la lista de tenants (spec 009): filtro "Solo pruebas" y columnas "Tipo" (Prueba/Cliente),
  "Créditos restantes", "Llegó por", "Repartidores hoy", "Número exclusivo" (P-01) y "Quién
  despacha" (P-02).

### 8.7 `/terminos`

- Página estática, sin sesión, como `/privacidad` (spec 013). Contenido mínimo: la prueba incluye
  100 envíos sin costo y hasta 10 repartidores; no vence; Vlyyt puede cancelar pruebas falsas o
  repetidas; el servicio se da "tal cual", sin garantía durante la prueba; para seguir hay que
  comprar un paquete; datos personales según el aviso de privacidad. Texto final a revisión del
  dueño (PD-04).

## 9. Reglas de negocio

**Registro**

- **RN-01.** Nada se guarda antes del paso 3. Al pedir el código se guarda solo la solicitud de
  verificación (§11.2); si no se confirma, se borra a las 24 horas (A-22).
- **RN-02.** El celular se guarda en E.164 (`+52` + 10 dígitos). El correo en minúsculas.
- **RN-03.** Una prueba por celular y una por correo (A-19): si ya existe una flotilla (de prueba o
  no) con ese correo o ese teléfono, el paso 3 muestra "Ya tienes una cuenta con este correo/celular"
  y un enlace "Iniciar sesión" a `/{slug}` de esa flotilla. No se manda código.
- **RN-04.** El slug se genera con la misma función que usa hoy el alta central
  (`generarSlugUnico`) y respeta los slugs reservados (spec 013, RN de slugs reservados, que suma
  `prueba` y `terminos`).
- **RN-05.** El código de flotilla se genera con `CodigoRegistro::generarUnico()` (spec tenant/037,
  D2) **antes** de crear la flotilla, para mostrarlo en la pantalla de espera (T-03).

**Código por WhatsApp**

- **RN-06.** El código se manda con la plantilla de Autenticación `vlyyt_codigo_prueba` (es_MX) desde
  el número de D-03. Si Meta rechaza el envío, el paso 3 muestra "No pudimos mandarte el código,
  revisa tu número" y no gasta del tope diario.
- **RN-07.** Código de 6 dígitos al azar; se guarda solo su hash. Vence a los 10 minutos; 5 intentos
  por código; al quinto error se invalida y hay que pedir otro (T-02).
- **RN-08.** "Reenviar" se activa a los 60 s del último envío. Máximo 3 códigos por celular por día
  natural (zona horaria de México). Al llegar al tope: "Ya pediste 3 códigos hoy. Inténtalo mañana".
- **RN-09.** El freno contra robots (T-01) se verifica en el servidor en cada petición de código. Sin
  verificación válida no se manda nada. Además, límite por IP: 10 peticiones de código por hora.

**Creación de la flotilla**

- **RN-10.** Al acertar el código se crea la flotilla con el mismo proceso del alta central (spec
  008): registro en `tenants`, base de datos propia, AdminCliente inicial (spec 011) con la
  contraseña que eligió el prospecto, ciudad asignada (spec 012) y un paquete de prueba de 100 envíos
  (spec 010).
- **RN-11.** Si la creación falla, se revierte como ya hace el alta central y la verificación del
  celular sigue válida 30 minutos más, para reintentar sin otro código.
- **RN-12.** La flotilla nace con `tipo = Prueba` y todos los interruptores en su valor por defecto,
  que es apagado (A-17). Se revisa al programar que ninguno nazca prendido.
- **RN-13.** La respuesta de la creación trae la sesión del AdminCliente, igual que un inicio de
  sesión, y el navegador entra a `/{slug}/panel` sin pedir contraseña (A-11).
- **RN-14.** Se registra en `logs_centrales` (`tipo = 'TENANT'`, `accion = 'ALTA_PRUEBA'`), sin
  `id_admin`.

**Límites de la prueba**

- **RN-15.** Tope de 10 repartidores mientras `tipo = Prueba` (A-12). Cuenta los repartidores que no
  están dados de baja, incluidos los que esperan autorización. El número 11 se rechaza en el
  autorregistro (spec tenant/037) y en el alta manual (spec tenant/003) con el mensaje "Esta flotilla
  está en prueba y ya tiene 10 repartidores".
- **RN-16.** Los 100 créditos son un paquete de prueba (`codigo_paquete = PRUEBA-100`, precio 0) que
  se descuenta como cualquier saldo: un envío entregado gasta uno (spec tenant/015).
- **RN-17.** La flotilla deja de ser de prueba (`tipo = Cliente`) cuando ADMIN_CENTRAL le acredita
  cualquier paquete que no sea el de prueba. Desde ese momento no tiene tope de repartidores.

**Bloqueo por saldo (todas las flotillas)**

- **RN-18.** Con saldo del tenant `<= 0` no se crea ningún envío nuevo, venga de donde venga (D-04).
  La revisión es al crear: el saldo actual (comprado menos entregados) debe ser mayor que cero. Los
  envíos que ya existen, incluidos los programados, siguen su curso y al entregarse pueden dejar el
  saldo en negativo.
- **RN-19.** Panel: la API responde 422 con `codigo = sin_saldo` y el mensaje de §8.5.
- **RN-20.** App de clientes: la API responde lo mismo y la app muestra "Por ahora no podemos tomar tu
  pedido. Intenta más tarde". No dice nada de saldo al cliente final.
- **RN-21.** WhatsApp (bot y agente de logística): el pedido no se crea; el cliente recibe "En un
  momento alguien de la flotilla te atiende" y la conversación pasa a una persona, como en la pausa
  del bot (spec tenant/031). Motivo visible en la bandeja: "Sin saldo de envíos".
- **RN-22.** Al acreditar un paquete, el bloqueo se levanta solo en ese momento (el Panel ya recibe
  el saldo nuevo en vivo, spec tenant/027 §12).

**Avisos**

- **RN-23.** Correo de bienvenida al prospecto (A-21): enlace al Panel, código de la flotilla, enlace
  de la app, recordatorio de los 100 envíos y, al final, "¿Dudas? Escríbenos por WhatsApp al 461 358
  1090" con el enlace de soporte (RN-27). Sin contraseña.
- **RN-24.** Correo a cada ADMIN_CENTRAL por cada prueba nueva (A-20): negocio, ciudad, nombre,
  celular, "Llegó por", repartidores hoy, P-01 y P-02.

**Soporte (D-07)**

- **RN-26.** Formulario: enlace `https://wa.me/524613581090?text=` con "Hola, tengo una duda sobre mi
  prueba de Vlyyt".
- **RN-27.** Correo de bienvenida: mismo enlace, con "Hola, tengo una duda sobre mi prueba de Vlyyt
  ({negocio})".
- **RN-28.** Primeros pasos del Panel: mismo enlace y mensaje que RN-27.
- **RN-29.** "Comprar envíos" (§8.5): mismo número, con "Hola, quiero comprar más envíos para
  {negocio}". Aplica a cualquier flotilla sin saldo, no solo a las de prueba.
- El número se lee de `PRUEBA_SOPORTE_WHATSAPP` (`config/prueba.php`); si está vacío, los enlaces no
  se muestran.

**Origen (T-04)**

- **RN-25.** "Llegó por" se decide en este orden: `utm_source` de la URL; si no hay, el dominio del
  referente reconocido (Facebook, Instagram, Google, WhatsApp, TikTok); si no, "Directo". También se
  guarda `utm_campaign` si viene.

## 10. Endpoints (propuestos)

| Método y ruta | Qué hace |
|---|---|
| `POST /api/prueba/codigo` | Recibe los datos de los pasos 1-3 y el token del freno contra robots. Valida (RN-02, RN-03, RN-09), crea la verificación y manda el código (RN-06 a RN-08). Responde `{ id_verificacion, reenviar_en }` |
| `POST /api/prueba/codigo/{id}/reenviar` | Reenvía (RN-08) |
| `POST /api/prueba/codigo/{id}/confirmar` | Revisa el código (RN-07). Al acertar reserva slug y código de flotilla (RN-04, RN-05) y responde `{ slug, codigo_flotilla, nombre_comercial, enlace_app }` para la pantalla de espera |
| `POST /api/prueba/{id}/crear` | Crea la flotilla (RN-10 a RN-14), manda los correos (RN-23, RN-24) y responde la sesión (RN-13). Se puede repetir si falló (RN-11) |

Limitador propio `prueba` para las cuatro rutas, además de RN-08 y RN-09.

## 11. Datos

### 11.1 `tenants` (central)

- `tipo` enum `Cliente`/`Prueba`, default `Cliente`. Las flotillas existentes quedan `Cliente`.
- `origen_registro` (string, nullable) y `utm_campaign` (string, nullable) — T-04.
- `prueba_repartidores_hoy`, `prueba_numero_exclusivo`, `prueba_quien_despacha` (string, nullable)
  — respuestas del paso 2.

### 11.2 `verificaciones_prueba` (central, nueva)

`id`, `telefono`, `email`, `datos` (JSON cifrado con los pasos 1-3, incluida la contraseña ya con
hash), `codigo_hash`, `intentos`, `expira_en`, `enviado_en`, `verificado_en`, `slug_reservado`,
`codigo_flotilla_reservado`, `id_tenant` (nullable, al crear), `ip`, timestamps. Se borra a las 24 h
si no se verificó (RN-01). El tope diario (RN-08) se cuenta sobre esta tabla.

### 11.3 Paquete de prueba (central, `paquetes_viajes`)

Fila `PRUEBA-100`: 100 viajes, precio 0, `estado = Inactivo` para que no aparezca como paquete a la
venta en el panel central. La creación de la prueba lo acredita directamente, sin pasar por la
validación de "solo paquetes activos".

### 11.4 Ciudades de la prueba

Lista cerrada en `config/prueba.php` (nombre visible y `place_id` de Google), para no gastar Places
en el formulario. Arranca con Celaya.

## 12. Despliegue

1. Registrar la plantilla `vlyyt_codigo_prueba` en la cuenta de WhatsApp del número de moto-celaya
   (PD-01) y esperar la aprobación.
2. Llaves del freno contra robots en el `.env` del servidor (PD-02).
3. **Antes de desplegar RN-18:** listar el saldo de cada flotilla real y acreditar lo necesario.
   Ninguna flotilla operando debe quedar en cero o negativo al desplegar.
4. Desplegar backend, Panel, landing, `/prueba` y `/terminos` juntos.
5. Prueba completa con un celular propio: registro, código, espera, Panel, compartir código,
   registro de un repartidor, primer envío, y bloqueo al llegar a cero (con una flotilla de prueba
   a la que se le baje el saldo).

## 13. Pruebas automáticas

- Formulario: duplicado por correo y por celular (RN-03); slug reservado (RN-04).
- Código: vence a los 10 min; 5 intentos; reenviar antes de 60 s → 429; cuarto código del día → 429;
  sin token del freno → 422 (RN-06 a RN-09).
- Creación: flotilla `tipo = Prueba`, AdminCliente con la contraseña elegida, ciudad, saldo 100,
  interruptores apagados, log `ALTA_PRUEBA`, correos (RN-10 a RN-14, RN-23, RN-24). Fallo a medias →
  se revierte y se puede reintentar (RN-11).
- Tope: el repartidor 11 se rechaza en autorregistro y en alta manual; con `tipo = Cliente` no
  (RN-15, RN-17).
- Saldo: con saldo 0, Panel → 422 `sin_saldo`; app de clientes → 422; WhatsApp → pasa a persona sin
  crear pedido; envío ya creado se entrega y deja saldo negativo; al acreditar se levanta (RN-18 a
  RN-22).
- Origen: `utm_source`, referente y "Directo" (RN-25).

## 14. Criterios de aceptación

1. Desde la landing en un celular, "Quiero una prueba" lleva a `/prueba` y el formulario se usa
   cómodo con una mano.
2. Un prospecto nuevo termina los 4 pasos, recibe el código por WhatsApp desde el número de
   moto-celaya y entra a su Panel sin escribir de nuevo su contraseña.
3. En la espera ve el código de su flotilla y lo puede compartir por WhatsApp.
4. Su Panel muestra 100 envíos y la lista de primeros pasos, que se palomea sola.
5. El repartidor 11 no puede unirse.
6. Al llegar a 0 no puede crear envíos; al acreditarle un paquete sí, y deja de ser prueba.
7. Una flotilla real con saldo 0 tampoco crea envíos; su WhatsApp pasa a una persona.
8. En el formulario, el correo de bienvenida, los primeros pasos y "Comprar envíos" hay un enlace que
   abre WhatsApp con el 461 358 1090 y el mensaje ya escrito.
9. En el panel central aparece la prueba con "Llegó por", créditos y las respuestas del paso 2, y
   llega el correo de aviso.
10. El mismo correo o celular no puede abrir una segunda prueba.

## 15. Pendientes del dueño

- **PD-01.** Dar de alta la plantilla de Autenticación en Meta, en la cuenta del número de
  moto-celaya (se hace con el comando de plantillas, spec tenant/031 RN-53).
- **PD-02.** Crear la cuenta del freno contra robots (Cloudflare Turnstile, gratis) para vlyyt.mx.
- ~~**PD-03.** A dónde lleva "Comprar envíos" en el Panel.~~ *Resuelto: al WhatsApp de soporte
  461 358 1090 (D-07, RN-29).*
- **PD-04.** Revisar el texto de `/terminos`.
- **PD-05.** Confirmar las ciudades de la lista del paso 2 (§11.4).

## 16. Asunciones agregadas al escribir

Salieron al redactar; el dueño las aprobó el 2026-12-22 sin cambios:

- **AE-01 (RN-17).** La prueba se vuelve cliente sola cuando ADMIN_CENTRAL le acredita un paquete
  pagado, y ahí se quita el tope de 10.
- **AE-02 (RN-18).** El bloqueo mira solo el saldo actual. Con 1 crédito y varios envíos en curso, el
  saldo puede terminar en negativo; no se apartan créditos al crear.
- **AE-03 (RN-03).** Si el correo o el celular ya pertenecen a una flotilla real, también se rechaza
  la prueba.

## 17. Notas de la implementación (2026-12-22)

Lo que se ajustó al programar, sin cambiar lo decidido:

- **Nombre:** el paso 1 pide "Nombre" y "Apellidos" en dos campos (A-04 decía "nombre completo"),
  porque el usuario del Panel guarda nombre y apellido por separado.
- **Código:** una sola casilla de 6 dígitos con `autocomplete="one-time-code"` en lugar de seis
  casillas: el teclado del celular lo pega solo desde el WhatsApp.
- **Tope de 10 (RN-15):** cuenta repartidores `Activo`, `Suspendido` y `Pendiente`; no cuenta
  `Rechazado` ni `Inactivo`. En el autorregistro el mensaje sale en el campo **correo** del paso 1,
  porque la app publicada solo pinta los errores de esos campos; así no hace falta otro APK. En el
  alta desde el Panel aplica al crear un usuario con rol Conductor y al reactivar uno.
- **Entrada al Panel (RN-13):** `POST /t/{slug}/prueba/entrar` con una entrada de un solo uso que
  vale 15 minutos.
- **Primeros pasos (T-05):** `GET /t/{slug}/primeros-pasos`. El tercer paso se palomea cuando algún
  envío pasó a `EN_CAMINO`. La tarjeta va dentro de Viajes en turno, arriba de la lista, en
  celular y en computadora.
- **Bloqueo (D-04):** la revisión vive en `CreacionPedidoService`, el único camino de alta del
  Panel, la app y WhatsApp. `BLOQUEAR_SIN_SALDO=false` en el `.env` lo apaga sin desplegar (respiro
  de emergencia). En WhatsApp se revisa antes de tomar la hoja, que se queda en el resumen.
- **Slugs reservados:** además de `prueba` y `terminos`, `whatsapp` y `pidemotopanda` (enlaces
  cortos de nginx).
- **Configuración nueva** (`config/prueba.php`): `PRUEBA_WHATSAPP_PHONE_NUMBER_ID`,
  `PRUEBA_SOPORTE_WHATSAPP` (por defecto 524613581090), `PRUEBA_ENLACE_APP` (por defecto el de
  `PANDA_EXPRESS_PLAY_STORE_URL`), `TURNSTILE_SITE_KEY`, `TURNSTILE_SECRET`, `BLOQUEAR_SIN_SALDO`.
- **Plantilla:** `php artisan whatsapp:plantilla-codigo-prueba` la da de alta en la cuenta del número
  configurado (PD-01).
- **Limpieza:** `prueba:purgar-verificaciones`, diario (RN-01).
- **Ciudad de Celaya (§11.4):** coordenadas y límites aproximados de la mancha urbana; el `place_id`
  hay que confirmarlo (PD-05).
- **Pendiente nuevo PD-06:** la app de repartidores sigue en prueba cerrada en Google Play; el
  enlace solo funciona para quien esté en la lista de testers.


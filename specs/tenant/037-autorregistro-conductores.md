# SPEC-037 — Autorregistro de conductores desde Panda Express

**Metadatos**

| Campo | Valor |
|---|---|
| ID | SPEC-037 |
| Módulo | App de conductor (panda_express) — registro; Panel — Solicitudes de registro; Admin central — código de flotilla |
| Versión | 1.2 |
| Estado | 1.0 implementada el 2026-11-28 (backend, Panel y app), sin desplegar. **1.1 del 2026-11-28, implementada en local, sin desplegar:** registro en 3 pasos con la moto del repartidor, autorizar con un clic, licencia suspendida (D13 a D18, RN-25 a RN-36). Asunciones y adiciones de las dos versiones aprobadas sin cambios. **1.2 del 2026-12-22, sin implementar:** tope de 10 repartidores en flotillas de prueba (spec 051) |
| Depende de | SPEC tenant/036 (APK única, correo del conductor), tenant/013 (Login de conductor), tenant/019 (Disponibilidad), tenant/028 (Permiso GPS), tenant/031 (Canal del Panel y contador de la bandeja), tenant/035 (Logo de la flotilla, RN-60), tenant/003 (Perfil de conductor), 008 (Alta de flotillas) |
| Reemplaza | SPEC tenant/036: **D1** (el código de flotilla es el slug) y la parte de **RN-16** que dice que todo alta con rol `Conductor` manda la bienvenida (ver §13) |

---

## 1. Historia de usuario

Como repartidor quiero registrarme yo mismo desde la app Panda Express con el código que me dio mi
flotilla, para no esperar a que el dueño capture mis datos y me mande una contraseña.

Como dueño de una flotilla quiero ver quién se registró y con qué moto, y autorizarlo con un clic o
rechazarlo, para que solo trabajen los repartidores que yo acepto.

## 2. Objetivo

Hoy un repartidor solo existe si el AdminCliente lo da de alta en el Panel: el sistema le genera
una contraseña y se la manda por correo (spec 036). Con esta spec el repartidor se registra solo,
crea su propia contraseña y queda **pendiente** hasta que el dueño lo autoriza. La bienvenida se
manda una sola vez, al autorizarlo.

Cada flotilla recibe un **código de registro corto** (`CEL482`) que el dueño comparte por WhatsApp.
El mismo código sirve para iniciar sesión, en lugar del slug que pide hoy la app.

El alta manual desde el Panel se conserva como está.

## 3. Alcance

**Incluye:**

- Código de registro por flotilla: generarlo, consultarlo, copiarlo, compartirlo por WhatsApp y
  regenerarlo. Se genera solo al crear una flotilla, y una vez para las flotillas que ya existen.
- Un endpoint central que valida el código y devuelve la flotilla (nombre y logo).
- En la app: "Registrarme como repartidor", el registro en 3 pasos (tus datos, tu contraseña y tu
  moto) y una pantalla con el estado de la solicitud.
- El login de la app pide el código corto en lugar del slug, y acepta el slug durante la transición
  (D6).
- En el Panel: "Solicitudes de registro" con contador en vivo, autorizar con un clic (solo se
  elige despachador si hace falta) y rechazar.
- La licencia y su vencimiento dejan de pedirse en todo el sistema, con un interruptor para volver
  a pedirlos (D16).
- El backend bloquea las funciones de operación a cualquier conductor que no esté `Activo`, en cada
  petición y no solo al iniciar sesión (D4).
- El correo de bienvenida para autorregistrados (sin contraseña), con envío idempotente.

**No incluye:**

- Pedir licencia, fotos o documentos en la app.
- Que el dueño corrija los datos del repartidor desde Solicitudes (se corrigen en Conductores
  después de autorizar).
- Un motivo de rechazo, o avisarle al conductor del rechazo por correo, push o WhatsApp.
- Deshacer un rechazo.
- Avisarle al dueño por WhatsApp o por correo. Solo ve el contador en el Panel (igual que en
  SPEC-034 v1.1).
- Cambios en el microservicio GPS, en Reverb, en el despacho, en la app de clientes o en el login
  del Panel.
- Un listado público de flotillas.

## 4. Decisiones

| # | Decisión | Por qué |
|---|---|---|
| D1 | El código de registro se guarda en una columna nueva `codigo_registro` de la tabla central `tenants`. **Reemplaza SPEC-036 D1** como lo que escribe el repartidor. El slug sigue siendo el identificador de las rutas `/t/{slug}/...`. | Es el lugar central que ya relaciona cada flotilla con su base. Una columna única cubre "qué código es de qué flotilla" sin otra tabla. |
| D2 | El formato es 3 letras tomadas del nombre comercial más 3 dígitos al azar (`CEL482`). No distingue mayúsculas: se guarda en mayúsculas y se compara normalizado. | Es corto, se dicta por teléfono y se reconoce la flotilla. Los 3 dígitos dan 1 000 combinaciones por prefijo; junto con el límite de intentos (RN-05) eso basta para que adivinar no sea práctico. |
| D3 | "Pendiente" y "rechazado" son dos valores nuevos de `usuarios.estado`: `Pendiente` y `Rechazado`. No hay tabla de solicitudes. | El estado ya decide si alguien puede entrar. Una tabla aparte duplicaría los datos del usuario y obligaría a mantener las dos en sincronía. |
| D4 | Un middleware nuevo, `conductor.activo`, revisa en **cada** petición operativa de la app que el usuario esté `Activo` y tenga perfil de conductor `ACTIVO`. | Hoy el estado solo se revisa en el login: un conductor suspendido con sesión abierta sigue operando. Pendientes y rechazados tendrán sesión (D5), así que la revisión tiene que estar en el backend, en cada llamada. |
| D5 | Un conductor `Pendiente` o `Rechazado` **sí** puede iniciar sesión. Solo puede usar `me`, `logout` y `solicitud`. | Así consulta el estado de su solicitud en la app sin volver a escribir el código ni pedir nada. |
| D6 | Durante la transición, el endpoint que valida el código también acepta el slug (`moto-celaya`). | A los repartidores actuales ya se les pasó el slug (SPEC-036). Que no se queden fuera mientras cada flotilla les pasa el código nuevo. |
| D7 | ~~Autorizar exige capturar la licencia y el vehículo.~~ **Reemplazada en 1.1 por D14.** | — |
| D8 | El alta manual (Panel → Usuarios → Crear `Conductor`, y Admin central → Conductores → Alta) crea al conductor ya autorizado. Manda `CredencialesConductor` **con contraseña**, igual que hoy, y no pasa por Solicitudes. | Hacer el alta a mano ya es la autorización explícita, y en ese caso la contraseña la creó el sistema, así que el conductor no la conoce. |
| D9 | El autorregistrado recibe un correo nuevo, `BienvenidaConductor`, con la misma plantilla de marca que `CredencialesConductor` (SPEC-036 RN-11 y RN-13 a RN-15), pero **sin la contraseña**. | Él creó su contraseña. Se reutiliza el diseño y solo cambia el recuadro de datos de acceso. |
| D10 | Idempotencia: la autorización es un `UPDATE ... WHERE estado = 'Pendiente'` dentro de una transacción. Solo la petición que cambia la fila manda el correo, y además llena `bienvenida_enviada_en`. | Si el dueño da doble clic, si hay dos pestañas o si se reintenta la petición, solo una gana. La fecha deja constancia de que ya se mandó. |
| D11 | El aviso al dueño es un evento nuevo, `SolicitudesRegistroCambiadas`, en el canal del Panel que ya existe (`tenant.{slug}.panel`), más un contador en el menú lateral, igual que el de "Conversaciones esperando" (SPEC-031). | Reutiliza el canal, la autorización del canal y el patrón del contador. No agrega otro canal ni otro tipo de aviso. |
| D12 | La app guarda el **slug** que devuelve la validación, no el código. Regenerar el código no afecta las sesiones ni los logins guardados (`tenant_slug`, SPEC-036 D3). | El código solo es la forma de encontrar la flotilla. Las peticiones siguen yendo a `/t/{slug}`. |
| D13 | (1.1) El registro tiene 3 pasos después de confirmar la flotilla: **tus datos** (nombre, apellidos, celular y correo), **tu contraseña** y **tu moto** (placa y marca). Se envía todo junto al terminar el paso 3. | Cada pantalla pide poco y el repartidor siente que avanza. Enviar al final evita solicitudes a medias. |
| D14 | (1.1) Al registrarse se crean, en una transacción, el usuario `Pendiente`, su perfil `Conductor` con `estado = INACTIVO` y su `Vehiculo`. Autorizar solo enciende lo que ya existe. | El vehículo solo puede guardarse colgado de un perfil (`vehiculos.id_conductor`). Con todo creado al registrarse, autorizar es un clic y el dueño solo revisa. |
| D15 | (1.1) `conductores.numero_licencia` pasa a aceptar `NULL`. No se borra ni se cambia ningún dato existente. | Hoy la base exige la licencia. Es la única forma de crear el perfil sin ella. |
| D16 | (1.1) La licencia se apaga con un interruptor de configuración, `services.conductores.pedir_licencia` (variable `CONDUCTORES_PEDIR_LICENCIA`), apagado por defecto. Apagado: ningún formulario la exige y el Panel la muestra deshabilitada. Encendido: se pide como antes en el Panel; el registro de la app no la pide en ningún caso en esta versión. | El negocio la suspende "por ahora". Volver a pedirla es cambiar una variable, no rehacer pantallas. |
| D17 | (1.1) La placa se guarda normalizada: mayúsculas, sin espacios ni guiones. La unicidad se compara normalizada también contra las placas viejas, que no se reescriben. | "abc-123" y "ABC 123" son la misma moto. No se tocan los datos existentes para no cambiar nada que ya se use. |
| D18 | (1.1) La marca se elige de una lista fija en la app (Italika, Honda, Yamaha, Suzuki, Vento, Bajaj, Otra); "Otra" abre un campo de texto. El backend la guarda como texto libre. | Más rápido de llenar y menos variantes de la misma marca. La lista vive en la app; cambiarla no toca la base. |

## 5. Actores y permisos

| Actor | Qué hace |
|---|---|
| Repartidor (sin sesión) | Valida un código, se registra e inicia sesión. |
| Conductor `Pendiente` / `Rechazado` | Inicia sesión y ve el estado de su solicitud. No puede operar (RN-20). |
| AdminCliente | Ve, copia, comparte y regenera el código. Ve, autoriza y rechaza solicitudes. No corrige los datos desde Solicitudes. |
| Despachador | Ve la lista de solicitudes y el contador. No autoriza, no rechaza y no ve ni regenera el código. |
| Admin central | Ve el código de cada flotilla en su detalle. El alta manual de conductores sigue igual. |

## 6. Modelo de datos

### Base central

**`tenants`** — columna nueva:

| Columna | Tipo | Notas |
|---|---|---|
| `codigo_registro` | `string(6)`, único, nullable | En mayúsculas. Es nullable solo para que la migración pueda llenarlo después de crear la columna. |

Migración: agrega la columna y genera un código para cada flotilla que ya existe (RN-02), con el
mismo generador que el alta. Volver a correrla no cambia los códigos ya asignados.

### Base de cada flotilla

**`usuarios`** — cambios:

| Columna | Cambio |
|---|---|
| `estado` | El enum pasa de `Activo, Suspendido, Inactivo` a `Activo, Suspendido, Inactivo, Pendiente, Rechazado`. Default `Activo`. |
| `origen` | **Nueva.** `enum('Panel','App')`, default `Panel`. Los usuarios que ya existen quedan en `Panel`. |
| `autorizado_en` | **Nueva.** `timestamp` nullable. Cuándo se autorizó la solicitud. |
| `bienvenida_enviada_en` | **Nueva.** `timestamp` nullable. Cuándo se mandó la bienvenida del autorregistro (D10). |

No se toca ningún registro existente: todos siguen `Activo`, `Suspendido` o `Inactivo`, con
`origen = Panel`.

**`conductores`** — cambio (1.1, D15):

| Columna | Cambio |
|---|---|
| `numero_licencia` | Pasa de obligatoria a `nullable`. Los valores existentes no cambian. |

Un autorregistrado tiene su perfil desde que se registra, con `estado = INACTIVO`,
`disponibilidad = FUERA_DE_SERVICIO`, sin licencia y sin despachador (D14).

### panda_express (`localStorage`)

Al registrarse se guarda `tenant_slug` (SPEC-036), igual que en un login exitoso, para no pedir
el código otra vez.

| Clave | Valor | Se borra |
|---|---|---|
| `flotilla_marca` | Nombre y logo de la flotilla validada, para la pantalla de estado. | Se reemplaza al validar otro código. |
| `registro_borrador` | **Nueva (1.1, RN-31).** El paso en que va y lo que lleva escrito, **sin contraseña**: código, slug, nombre, apellidos, celular, correo, placa y marca. | Al terminar el registro o al tocar "Empezar de nuevo". |

## 7. Endpoints

### Nuevos

| Método y ruta | Quién | Qué hace |
|---|---|---|
| `POST /api/v1/flotillas/validar-codigo` | Público, `throttle:codigo-flotilla` | Recibe `{codigo}` y responde `{slug, nombre_comercial, logo_url}`, o 404. Es central: busca en `tenants` por `codigo_registro` o, durante la transición, por `slug` (D6). Solo responde flotillas `Activo`. |
| `POST /t/{slug}/conductor/registro` | Público, `throttle:registro-conductor` | Recibe `{codigo, nombre, apellido_paterno, apellido_materno?, telefono, email, password, password_confirmation, placa, marca}`. Crea el usuario `Pendiente`, su perfil `INACTIVO` y su vehículo (RN-10, RN-28) y devuelve el token de sesión. |
| `POST /t/{slug}/conductor/registro/revisar-correo` | Público, `throttle:codigo-flotilla` | (1.1, RN-30) Recibe `{codigo, email}`. Vuelve a validar el código contra la flotilla de la ruta (404 si no es suyo) y responde `{disponible: true|false}`. |
| `GET /t/{slug}/conductor/solicitud` | `auth:conductor-token` | `{estado: 'Pendiente'|'Rechazado'|'Activo', creado_en}`. |
| `GET /t/{slug}/solicitudes-registro` | `rol.tenant:AdminCliente,Despachador` | Lista paginada con filtro `estado` (`Pendiente` por defecto, `Rechazado`, `Activo`). Solo usuarios con `origen = App`. |
| `GET /t/{slug}/solicitudes-registro/pendientes` | `rol.tenant:AdminCliente,Despachador`, `throttle:tenant-panel-lectura` | `{total}` para el contador. |
| `POST /t/{slug}/solicitudes-registro/{id}/autorizar` | `rol.tenant:AdminCliente` | (1.1) Recibe solo `{id_despachador?}`. Autoriza (RN-15). |
| `POST /t/{slug}/solicitudes-registro/{id}/rechazar` | `rol.tenant:AdminCliente` | Rechaza (RN-17). |
| `GET /t/{slug}/codigo-registro` | `rol.tenant:AdminCliente` | `{codigo, nombre_comercial, play_store_url}`. El nombre y la liga son para armar el mensaje de WhatsApp (RN-06). |
| `POST /t/{slug}/codigo-registro/regenerar` | `rol.tenant:AdminCliente` | Genera uno nuevo y devuelve `{codigo}` (RN-03). |

### Modificados

| Endpoint | Cambio |
|---|---|
| `POST /t/{slug}/conductor/login` | Acepta `Activo`, `Pendiente` y `Rechazado` (D5). Sigue rechazando `Suspendido` e `Inactivo` con el mensaje de credenciales incorrectas de hoy. Devuelve además `usuario.estado`. |
| `GET /t/{slug}/conductor/me` | Devuelve `estado`. |
| Resto de `/t/{slug}/conductor/*` (estado, gps-token, ubicación, pedidos, saldo, monedero, dispositivo, sync, broadcasting/auth) | Pasan por `conductor.activo` (D4, RN-20). |
| `PUT /t/{slug}/usuarios/{id}` | Si el usuario está `Pendiente` o `Rechazado`, no deja cambiar su `estado` ni su `rol` (RN-19). |
| `POST /api/v1/admin/tenants` (alta de flotilla) | Genera `codigo_registro` (RN-01). |
| `GET /api/v1/admin/tenants/{id}` | Incluye `codigo_registro`. |
| `GET /t/{slug}/solicitudes-registro` | (1.1) Cada fila trae además `placa` y `marca`. |
| `GET /t/{slug}/me` (Panel) | (1.1) Agrega `pedir_licencia: bool` (D16), para que los formularios sepan si piden la licencia. |
| `POST /t/{slug}/conductores`, `PUT /t/{slug}/conductores/{id}` y `POST /api/v1/admin/tenants/{id}/conductores` | (1.1) `numero_licencia` es obligatoria solo con `pedir_licencia` encendido; si no, se ignora lo que llegue y se conserva el valor guardado. La placa se normaliza (D17). |
| `GET /t/{slug}/conductores`, `GET /t/{slug}/conductores/activos`, `GET /api/v1/admin/tenants/{id}/conductores` | (1.1) No incluyen perfiles de usuarios `Pendiente` o `Rechazado` (RN-34). |

## 8. Reglas de negocio

### Código de flotilla

- **RN-01.** Al crear una flotilla se le genera `codigo_registro`. Las 3 letras son las 3 primeras
  letras A–Z del nombre comercial sin acentos ni espacios, en mayúsculas ("Moto Celaya" → `MOT`).
  Si el nombre tiene menos de 3 letras, se completa con `X`. Los 3 dígitos van de `100` a `999`, al
  azar con `random_int`. Si el código ya existe, se genera otro, hasta 20 veces. Si las 20 chocan,
  se cambian también las letras por 3 al azar. La columna única es la última garantía: si dos altas
  generan el mismo código al mismo tiempo, una falla al guardar y se reintenta.
- **RN-02.** La migración genera el código para cada flotilla que no lo tiene, con la regla de
  RN-01, una por una. No cambia ningún otro dato de la flotilla.
- **RN-03.** Regenerar cambia `codigo_registro` por uno nuevo con la regla de RN-01. Desde ese
  momento el anterior responde 404 en la validación. No afecta a ningún usuario ni sesión (D12).
  Se registra en la auditoría de la flotilla ("Se regeneró el código de registro").
- **RN-04.** La validación normaliza el código: quita espacios y guiones, y lo pasa a mayúsculas
  para comparar con `codigo_registro`, y a minúsculas para comparar con `slug` (D6). Un código que
  no corresponde a una flotilla `Activo` responde **404**, sin distinguir si no existe o si la
  flotilla está suspendida.
- **RN-05.** Límite de intentos: `codigo-flotilla` permite 10 por minuto y 50 por hora por IP;
  `registro-conductor` permite 5 por minuto y 20 por día por IP. Al pasarse, se responde 429 y la
  app muestra "Hiciste muchos intentos. Espera un momento y vuelve a intentarlo".

### En el Panel (código)

- **RN-06.** En Configuración aparece "Código para que tus repartidores se registren": el código
  en letra grande y monoespaciada, y tres botones:
  - **Copiar**: copia el código.
  - **Compartir por WhatsApp**: abre `https://wa.me/?text=` con este texto: "Descarga la app
    Panda Express en Google Play y regístrate como repartidor de {flotilla} con el código
    {código}". Si `PANDA_EXPRESS_PLAY_STORE_URL` tiene valor, se agrega la liga al final.
  - **Generar otro código**: antes pide confirmación con este texto: "El código actual dejará de
    servir para registrarse y para iniciar sesión. Los repartidores que ya tienen la app abierta no
    se ven afectados".

### Registro en la app

- **RN-07.** En el login, debajo de "Entrar", aparece el botón "Registrarme como repartidor". El
  login de los conductores existentes no cambia, salvo que ahora acepta el código corto (RN-24).
- **RN-08.** Paso 1, código. Se pide solo el código, lleno si hay un `tenant_slug` guardado (en ese
  caso, con el nombre de la flotilla ya validado). Si es válido, se muestran el logo (o la inicial
  en un círculo amarillo, como en SPEC-036 RN-13), el nombre comercial, el texto "Estás
  registrándote en esta flotilla", el botón "Continuar" y una liga "No es mi flotilla, corregir
  código". Si responde 404: "No encontramos esa flotilla. Revisa el código con tu flotilla".
- **RN-09.** ~~Paso 2, datos, en una sola pantalla.~~ **Reemplazada en 1.1 por RN-25 a RN-31.** Se
  conservan sus reglas: el celular se valida con `TelefonoMexicano` (10 dígitos) y se guarda en
  formato nacional; la contraseña pide al menos 8 caracteres y confirmación; hay un botón para
  mostrarla u ocultarla; el botón de enviar se bloquea mientras se envía.
- **RN-10.** El registro:
  1. corre bajo el tenant del slug de la ruta y vuelve a validar el `codigo` contra **ese** tenant:
     si el código no es de esa flotilla, responde 404. Así no se puede usar el código de una
     flotilla para registrarse en otra cambiando la URL;
  2. ignora cualquier campo `rol`, `estado`, `origen`, `id_usuario` u otro que venga en la
     petición. Se toman solo los campos listados en §7, y `rol = Conductor`, `estado = Pendiente` y
     `origen = App` los pone el servidor;
  3. valida el correo único en `usuarios` de esa flotilla, la misma regla que el alta manual. Si ya
     existe (en cualquier estado, también `Rechazado`), responde 422 con este texto: "Ya hay una
     cuenta con este correo en esta flotilla. Si no recuerdas tu contraseña, usa «¿Olvidaste tu
     contraseña?»";
  4. guarda la contraseña con el cast `hashed` del modelo, como hoy;
  5. crea el usuario en una transacción. Si dos registros con el mismo correo llegan a la vez, el
     índice único hace fallar al segundo, que responde con el mismo 422 del punto 3. (1.1) En la
     misma transacción crea el perfil `INACTIVO` y el vehículo (RN-28); si la placa ya existe, se
     revierte todo y responde 422 en `placa` (RN-29);
  6. **no** manda ningún correo;
  7. después de confirmar, emite `SolicitudesRegistroCambiadas` (RN-13) y responde `201` con el
     token y el usuario, igual que el login.
- **RN-11.** Al terminar, la app guarda `token`, `user` y `tenant_slug`, y muestra este texto:
  "¡Registro exitoso! Tu solicitud ha sido enviada a tu flotilla. Una vez que el administrador
  autorice tu cuenta, podrás comenzar a trabajar". Después pasa a la pantalla de estado (RN-12).
- **RN-12.** Pantalla de estado: la app la muestra siempre que `user.estado` no sea `Activo`, en
  lugar del Dashboard. El router la usa como destino de cualquier ruta protegida.
  - `Pendiente`: el logo de la flotilla, el texto "Tu solicitud está en revisión" y "{flotilla} la
    revisará pronto", un botón "Actualizar" que llama a `GET /conductor/solicitud`, y "Cerrar
    sesión".
  - `Rechazado`: "Tu solicitud no fue aceptada. Si crees que es un error, comunícate con
    {flotilla}", y "Cerrar sesión".
  - La pantalla consulta `GET /conductor/solicitud` cada 60 s mientras está abierta y cada vez que
    la app vuelve a primer plano. Si llega `Activo`, recarga `me` y entra al Dashboard sin cerrar
    sesión.
  - No registra push, no conecta Reverb ni pide permiso de ubicación hasta que el estado sea
    `Activo`.

### Aviso al dueño

- **RN-13.** `SolicitudesRegistroCambiadas` se emite en `tenant.{slug}.panel` al registrarse,
  autorizar o rechazar, con `{pendientes: n}`. El menú lateral del Panel muestra "Solicitudes de
  registro" con un globo con `n` si `n > 0`. Al cargar el Panel, el contador se lee de
  `GET /solicitudes-registro/pendientes`. Con cada evento se actualiza, igual que el contador de la
  bandeja de WhatsApp, y se vuelve a leer al cambiar de pantalla (no hay recarga propia al
  reconectar el socket, igual que la bandeja).

### Autorizar

- **RN-14.** La pantalla "Solicitudes de registro" muestra Nombre, Celular, Correo, **Placa,
  Marca** (1.1), Fecha de registro y Estado, con las pestañas Pendientes, Autorizadas y Rechazadas.
  En cada pendiente, el AdminCliente ve "Autorizar" y "Rechazar". El Despachador ve la lista sin
  botones. Los datos no se editan aquí.
- **RN-15.** (1.1) "Autorizar" pide confirmación con un diálogo corto: "¿Autorizar a {nombre}?
  Podrá empezar a trabajar y le llegará la bienvenida por correo". Si la flotilla usa despachadores
  y tiene 2 o más activos, el mismo diálogo pide elegir el despachador responsable (obligatorio);
  con 0 o 1 no pide nada (`DespachadorDeConductor::resolver`, spec tenant/011). Al confirmar, en
  **una** transacción:
  1. `UPDATE usuarios SET estado='Activo', autorizado_en=now() WHERE id_usuario=? AND
     estado='Pendiente'`. Si no cambia ninguna fila (ya estaba autorizado o rechazado), se revierte
     todo y se responde **409** "Esta solicitud ya fue atendida". Esto también ocurre si el id es
     de un usuario con `origen = Panel`;
  2. el perfil creado al registrarse pasa a `estado = ACTIVO`, con el despachador resuelto. Si el
     despachador no es válido, se responde 422 en `id_despachador` sin cambiar nada;
  3. registra la auditoría "Autorizó la solicitud de registro de {nombre}".
- **RN-16.** Después de confirmar la transacción, solo la petición que ganó en RN-15.1 hace
  `UPDATE usuarios SET bienvenida_enviada_en=now() WHERE id_usuario=? AND bienvenida_enviada_en IS
  NULL`. Si cambió una fila, manda `BienvenidaConductor` (RN-21). Si el envío falla, la
  autorización no se revierte, `bienvenida_enviada_en` se pone otra vez en `null` y se responde
  `{bienvenida_enviada: false}`. El Panel entonces muestra "Se autorizó, pero no se pudo mandar el
  correo. Puedes usar «Reenviar acceso» en Conductores". Ese botón manda la versión con contraseña
  nueva (SPEC-036 D14).
- **RN-17. Rechazar.** Pide confirmación ("¿Rechazar la solicitud de {nombre}? No se puede
  deshacer"). Hace `UPDATE usuarios SET estado='Rechazado' WHERE id_usuario=? AND
  estado='Pendiente'`. Si no cambia ninguna fila, responde 409. Borra los tokens de Sanctum del
  usuario para que la app salga a la pantalla de estado en la siguiente petición. No manda correo.
  Se registra en la auditoría. (1.1) En la misma transacción borra su perfil y su vehículo, para
  que la placa quede libre; el usuario `Rechazado` se conserva.
- **RN-18.** El conductor no puede autorizarse ni rechazarse a sí mismo: las rutas de Solicitudes
  usan el guard `usuario` del Panel con `rol.tenant:AdminCliente`, y un token de la app
  (`conductor-token`) no pasa por ese guard.
- **RN-19.** En Panel → Usuarios, un usuario `Pendiente` o `Rechazado` aparece con su estado. Al
  editarlo, el selector de estado y el de rol están deshabilitados con la nota "Se atiende en
  Solicitudes de registro". El backend responde 422 si se intenta cambiarlos. El nombre, el
  teléfono y el correo sí se pueden editar. Borrarlo funciona como hoy.

### Bloqueo de operación

- **RN-20.** `conductor.activo` responde **403** `{codigo: 'cuenta_no_activa', estado}` si el
  usuario no está `Activo` o si no tiene perfil `Conductor` con estado `ACTIVO`. Se aplica a todas
  las rutas de `/conductor/*` salvo `logout`, `me` y `solicitud`. Esto cubre ponerse en línea,
  recibir y aceptar pedidos, mandar ubicaciones (Laravel y permiso GPS), registrar push y
  autorizar el canal de Reverb. Un permiso GPS ya emitido sigue sirviendo hasta que vence, como
  hoy; no se emiten nuevos.
  - La app, al recibir 403 `cuenta_no_activa`, recarga `me` y pasa a la pantalla de estado (si es
    `Pendiente` o `Rechazado`) o cierra la sesión (si es `Suspendido` o `Inactivo`).
  - **Efecto en conductores existentes:** quien hoy es `Activo` con perfil `ACTIVO` no nota
    nada. Quien fue suspendido con la sesión abierta deja de operar en su siguiente petición.

### Correos (resumen)

- **RN-21.** `BienvenidaConductor` usa la plantilla de `CredencialesConductor` (SPEC-036 RN-11,
  RN-13 a RN-15). Cambios:
  - en el punto 3, el texto es "Tu cuenta de repartidor en **{flotilla}** ya fue autorizada";
  - el recuadro de datos de acceso lleva el código de flotilla (`codigo_registro`) y el correo,
    **sin** contraseña, y debajo: "Entra con el correo y la contraseña que creaste al registrarte.
    Si no la recuerdas, usa «¿Olvidaste tu contraseña?» en la app";
  - sin la línea de "Te recomendamos cambiar tu contraseña";
  - asunto: "Ya puedes trabajar con {flotilla}".
- **RN-22.** Cuándo se manda cada correo de un conductor:

| Momento | Correo |
|---|---|
| Autorregistro | Ninguno |
| Autorizar una solicitud (primera vez) | `BienvenidaConductor`, una vez (RN-16) |
| Rechazar | Ninguno |
| Alta manual con rol `Conductor` (Panel o Admin central) | `CredencialesConductor` con contraseña, como hoy (D8) |
| Cambio de rol a `Conductor` en Usuarios | `CredencialesConductor` con contraseña nueva, como hoy (SPEC-036 RN-18) |
| Editar datos, suspender, reactivar | Ninguno |
| "Reenviar acceso" | `CredencialesConductor` con contraseña nueva, como hoy |
| Recuperar contraseña | Igual que hoy |

- **RN-23.** `CredencialesConductor` y `BienvenidaConductor` muestran el **código corto** como
  "Código de flotilla", en lugar del slug.

### Registro en 3 pasos (1.1)

- **RN-25.** Después de confirmar la flotilla (RN-08) vienen 3 pasos. Arriba de cada uno se ve
  "Paso N de 3" y una barra de avance. Cada paso tiene "Atrás" (no borra lo escrito) y un botón
  grande para seguir. El tono es cercano, de tú y positivo, sin palabras técnicas.
- **RN-26. Paso 1 — Tus datos.** Título: "¡Bienvenido a {flotilla}!" y "Cuéntanos quién eres".
  Campos: Nombre, Apellido paterno, Apellido materno (opcional), Celular y Correo. Antes de seguir
  se revisa en la app que estén llenos, que el celular tenga 10 dígitos y que el correo tenga @, y
  después el correo en el servidor (RN-30). Botón: "Continuar".
- **RN-27. Paso 2 — Tu contraseña.** Título: "Crea tu contraseña" y "La usarás para entrar a la
  app". Campos: Contraseña (al menos 8 caracteres, con "Ver") y Confirmar contraseña. Antes de
  seguir se revisa que coincidan. Botón: "Continuar".
- **RN-28. Paso 3 — Tu moto.** Título: "¡Ya casi terminas!" y "Último paso: cuéntanos de tu moto".
  Campos: Placa y Marca (D18): botones grandes con las marcas de la lista; "Otra" muestra un campo
  "¿Qué marca es?". Las dos son obligatorias. Botón: "Enviar mi registro". Al enviarlo se manda
  todo (§7) y el backend crea usuario, perfil `INACTIVO` y vehículo (D14).
- **RN-29. Errores al enviar.** Si el servidor responde 422 en `email`, la app regresa al paso 1 con
  el mensaje junto al correo. En `placa`, se queda en el paso 3 con "Esa placa ya está registrada
  en esta flotilla. Revísala o comunícate con tu flotilla". En `telefono` o nombres, regresa al
  paso 1. Un 404 (código ya no válido) regresa a escribir el código con "Ese código ya no es
  válido. Pídele a tu flotilla el código nuevo".
- **RN-30. Revisar el correo en el paso 1.** `POST /conductor/registro/revisar-correo`. Si responde
  `disponible: false`, el paso 1 muestra el mensaje de RN-10.3 y no avanza. Comparte el límite de
  intentos de `codigo-flotilla` (RN-05), para que no sirva para averiguar qué correos existen. Si
  la revisión falla por red, deja avanzar: el registro vuelve a validar el correo al final.
- **RN-31. Borrador.** Mientras llena los pasos, la app guarda su avance en `registro_borrador`, sin
  la contraseña. Si cierra la app y vuelve a "Registrarme", retoma en el paso en que iba, con la
  flotilla ya confirmada; si estaba en el paso 3, la contraseña se vuelve a pedir en el paso 2. En
  el paso del código aparece "Empezar de nuevo", que borra el borrador. Al terminar el registro se
  borra.

### Licencia suspendida (1.1)

- **RN-32.** Con `pedir_licencia` apagado (D16): la licencia y el vencimiento no se piden en la app,
  ni al autorizar, ni en "Nuevo conductor", "Editar conductor" o el alta de conductores del Admin
  central. En los formularios del Panel los dos campos siguen visibles pero deshabilitados, con la
  nota "Por ahora no es obligatorio". El backend no los exige y no sobrescribe los que ya estaban
  guardados.
- **RN-33.** Los conductores que ya tienen licencia la conservan y se sigue mostrando donde se
  muestra hoy. La búsqueda por licencia en la lista de Conductores sigue funcionando.

### Listas y placas (1.1)

- **RN-34.** Un perfil cuyo usuario está `Pendiente` o `Rechazado` no aparece en Panel →
  Conductores, en conductores activos del Panel, en la lista de conductores del Admin central ni
  en "usuarios disponibles". El despacho ya no los alcanza porque nunca están `DISPONIBLE` (RN-20).
- **RN-35.** La placa se normaliza al guardarla en el registro y en los formularios del Panel
  (D17). La unicidad compara la placa normalizada contra
  `UPPER(REPLACE(REPLACE(placa,' ',''),'-',''))` de las existentes, ignorando el propio vehículo
  al editar.
- **RN-36.** Como la 1.0 no se ha desplegado, no hay solicitudes en producción sin vehículo. Las de
  prueba de la base local se borran antes de implementar la 1.1.

### Login con código corto

- **RN-24.** En el login, la app manda primero el código a `validar-codigo`, obtiene el slug y con
  él hace `POST /t/{slug}/conductor/login`, como hoy. Si hay un `tenant_slug` guardado y el campo no
  se tocó, se salta la validación. La normalización de SPEC-036 RN-02 se cambia por la de RN-04.
  "¿Olvidaste tu contraseña?" usa la misma resolución.

## 9. Proceso

```
Login ─ "Registrarme como repartidor"
  └─ Código → POST /flotillas/validar-codigo
       ├─ 404 → "No encontramos esa flotilla"
       └─ 200 → logo + nombre → "Continuar"
            └─ Paso 1 Tus datos → revisar-correo ─ ocupado → se queda en el paso 1
                 └─ Paso 2 Tu contraseña
                      └─ Paso 3 Tu moto → POST /t/{slug}/conductor/registro
                           ├─ 422 email → paso 1 · 422 placa → paso 3
                           └─ 201 → usuario Pendiente + perfil INACTIVO + moto
                                → "¡Registro exitoso!" → Pantalla de estado
                                                      │
Panel: globo en "Solicitudes de registro" ◄───────────┘ (SolicitudesRegistroCambiadas)
  ├─ Autorizar (un clic; despachador si hay 2+) → usuario Activo + perfil ACTIVO → BienvenidaConductor (una vez)
  │                                       └─ App: estado Activo → Dashboard
  └─ Rechazar → estado Rechazado, perfil y moto borrados, tokens borrados → App: "Tu solicitud no fue aceptada"
```

## 10. Cambios en archivos

### Backend — existentes

| Archivo | Cambio |
|---|---|
| `routes/api.php` | Rutas nuevas (§7); `conductor.activo` en el grupo `/conductor/*` salvo `logout`, `me` y `solicitud`. |
| `bootstrap/app.php` | Alias `conductor.activo`. |
| `app/Providers/AppServiceProvider.php` | Limitadores `codigo-flotilla` y `registro-conductor` (RN-05). |
| `app/Models/Tenant.php` | `codigo_registro` en fillable y resource. |
| `app/Models/Tenant/Usuario.php` | Casts de `autorizado_en` y `bienvenida_enviada_en`. |
| `app/Http/Controllers/Admin/TenantController.php` | `store` genera el código; `show` lo devuelve. |
| `app/Http/Controllers/Tenant/Conductor/AuthController.php` | `login` acepta `Pendiente`/`Rechazado`; `me` y login devuelven `estado`. |
| `app/Http/Controllers/Tenant/ConductorController.php` | `store` delega en el servicio compartido de alta de perfil (RN-15.2). `reenviarCredenciales` manda `codigo_registro`. |
| `app/Http/Controllers/Tenant/UsuarioController.php` | RN-19; `CredencialesConductor` con `codigo_registro` (RN-23). |
| `app/Http/Controllers/Admin/ConductorTenantController.php` | `CredencialesConductor` con `codigo_registro`. |
| `app/Notifications/CredencialesConductor.php` y su plantilla | El texto "Código de flotilla" muestra el código corto (RN-23). |
| `app/Http/Resources/Tenant/UsuarioResource.php` | Incluye `estado` y `origen` si no los trae. |

### Backend — nuevos

| Archivo | Qué es |
|---|---|
| `database/migrations/2026_11_28_xxxxxx_add_codigo_registro_to_tenants_table.php` | Columna y relleno (RN-02). |
| `database/migrations/tenant/2026_11_28_xxxxxx_add_autorregistro_to_usuarios_table.php` | Enum de `estado`, `origen`, `autorizado_en` y `bienvenida_enviada_en`. |
| `app/Support/CodigoRegistro.php` | Generar y normalizar el código (RN-01, RN-04). |
| `app/Http/Controllers/FlotillaCodigoController.php` | `validar-codigo` (central). |
| `app/Http/Controllers/Tenant/Conductor/RegistroController.php` | `registro` y `solicitud`. |
| `app/Http/Controllers/Tenant/SolicitudRegistroController.php` | Lista, pendientes, autorizar y rechazar. |
| `app/Http/Controllers/Tenant/CodigoRegistroController.php` | Consultar y regenerar. |
| `app/Http/Middleware/AsegurarConductorActivo.php` | `conductor.activo` (RN-20). |
| `app/Services/AltaPerfilConductor.php` | Crear `Conductor` y `Vehiculo`, extraído de `ConductorController@store`. |
| `app/Events/Tenant/SolicitudesRegistroCambiadas.php` | Contador en vivo (RN-13). |
| `app/Notifications/BienvenidaConductor.php` | RN-21. Hereda de `CredencialesConductor` sin contraseña y con su propio asunto. Usa las mismas plantillas `mail.credenciales-conductor` y `-texto`, que cambian el texto cuando no hay contraseña; no hay plantillas nuevas. |

### Panel (frontend)

| Archivo | Cambio |
|---|---|
| `src/router/index.ts` | Ruta `/solicitudes-registro`. |
| `src/components/ui/UiSidebar.vue` | Entrada con globo (RN-13). |
| `src/stores/solicitudesRegistro.ts` | **Nuevo.** Contador, carga inicial y escucha del evento (patrón de `bandejaWhatsapp.ts`). |
| `src/views/tenant/solicitudes/SolicitudesRegistroView.vue` | **Nueva.** Lista, pestañas y acciones (RN-14 a RN-17). |
| `src/views/tenant/conductores/CrearConductorView.vue` | Usa el componente compartido `src/components/tenant/PerfilConductorCampos.vue` (con `src/lib/perfilConductor.ts`), el mismo del diálogo de autorizar. |
| `src/views/tenant/configuracion/ConfiguracionView.vue` | Pestaña "Registro de repartidores" con `src/components/tenant/CodigoRegistroConfig.vue` (RN-06). |
| `src/views/tenant/usuarios/EditarUsuarioView.vue` | RN-19. |
| Detalle de flotilla del Admin central | Muestra `codigo_registro`. |

### panda_express

| Archivo | Cambio |
|---|---|
| `src/router/index.js` | Rutas públicas `/registro`; ruta `/solicitud`; guardia que manda a `/solicitud` si `user.estado !== 'Activo'`. |
| `src/views/Login.vue` | Botón "Registrarme como repartidor" y resolución del código (RN-24). |
| `src/views/ForgotPassword.vue` | Resolución del código (RN-24). |
| `src/views/Registro.vue` | **Nueva.** Paso 1 y paso 2 (RN-08 a RN-11). |
| `src/views/EstadoSolicitud.vue` | **Nueva.** RN-12. |
| `src/stores/auth.js` | `validarCodigo`, `registrar`, `consultarSolicitud`; guarda `estado`. |
| `src/utils/flotilla.js` | `limpiarCodigo` reemplaza a `normalizarCodigo` (la normalización real la hace el backend, RN-04); `cuentaActiva`, `esSolicitud` y `redireccionPorCuenta` (RN-12). |
| `src/services/flotilla.js` | Guarda el nombre y el logo de la flotilla validada, para la pantalla de estado. |
| `src/composables/useDriverSession.js` | No arranca GPS, sondeo ni tiempo real si la cuenta no está `Activo`. |
| `src/services/api.js` | Manejo de 403 `cuenta_no_activa` (RN-20). |
| `src/App.vue` / arranque | No inicia push, Reverb ni GPS si el estado no es `Activo`. |

### Cambios de la versión 1.1

| Archivo | Cambio |
|---|---|
| `backend/database/migrations/tenant/…_make_numero_licencia_nullable_in_conductores_table.php` | **Nuevo.** D15. |
| `backend/config/services.php`, `.env.example` | `conductores.pedir_licencia` (D16). |
| `backend/app/Support/Placa.php` | **Nuevo.** Normalizar la placa y la regla de unicidad normalizada (D17, RN-35). |
| `backend/app/Services/AltaPerfilConductor.php` | Licencia según D16; placa con `Placa`; crear perfil `INACTIVO` para el registro; activar con despachador. |
| `backend/app/Http/Controllers/Tenant/Conductor/RegistroController.php` | `placa` y `marca`; perfil y vehículo en la transacción; `revisarCorreo`. |
| `backend/app/Http/Controllers/Tenant/SolicitudRegistroController.php` | Lista con placa y marca; `autorizar` solo con despachador; `rechazar` borra perfil y vehículo. |
| `backend/app/Http/Controllers/Tenant/ConductorController.php`, `Admin/ConductorTenantController.php` | RN-32, RN-34, RN-35. |
| `backend/app/Http/Controllers/Tenant/AuthController.php` | `pedir_licencia` en `me`. |
| `backend/routes/api.php` | `revisar-correo`. |
| `frontend/src/components/tenant/PerfilConductorCampos.vue`, `components/admin/ConductoresTenant.vue`, `views/tenant/conductores/EditarConductorView.vue` | Licencia deshabilitada con la nota (RN-32). |
| `frontend/src/views/tenant/solicitudes/SolicitudesRegistroView.vue` | Columnas de placa y marca; autorizar con diálogo de confirmación y despachador si aplica. |
| `panda_express/src/views/Registro.vue` | 3 pasos, barra de avance, marcas, borrador y textos (RN-25 a RN-31). |
| `panda_express/src/utils/registro.js` | **Nuevo.** Borrador, lista de marcas y validación de cada paso, como funciones puras para probarlas. |
| `panda_express/src/stores/auth.js` | `revisarCorreo`. |

## 11. Criterios de aceptación

1. Con un código válido, un repartidor ve el nombre y el logo de su flotilla, se registra en menos
   de dos minutos y ve "¡Registro exitoso!".
2. Un código que no existe muestra "No encontramos esa flotilla".
3. Después de regenerar, el código anterior muestra "No encontramos esa flotilla". Los
   repartidores con sesión abierta siguen trabajando.
4. Registrarse con un correo que ya existe en esa flotilla muestra el mensaje de RN-10.3. El mismo
   correo sí se registra en otra flotilla.
5. Un registro en la flotilla A no aparece en las Solicitudes de la flotilla B.
6. Mandar al registro de la flotilla B el código de la flotilla A responde 404.
7. Mandar `rol: AdminCliente` o `estado: Activo` en el registro crea igual un `Conductor`
   `Pendiente`.
8. Al autorizar, el conductor recibe un solo correo `BienvenidaConductor` sin contraseña. La app
   pasa sola al Dashboard y puede ponerse en línea.
9. Al rechazar no se manda correo y la app muestra "Tu solicitud no fue aceptada".
10. Con la sesión de un `Pendiente`, llamar directo a `/conductor/estado`, `/gps-token`,
    `/ubicacion`, `/pedidos/*/aceptar` o `/broadcasting/auth` responde 403.
11. Dos clics o dos pestañas en "Autorizar" sobre la misma solicitud crean un solo perfil y mandan
    un solo correo; la segunda petición responde 409.
12. Los conductores existentes entran como siempre y no notan cambios. El slug viejo sigue
    sirviendo como código durante la transición.
13. El alta manual de un conductor desde el Panel sigue mandando `CredencialesConductor` con
    contraseña y no pasa por Solicitudes.
14. Suspender y reactivar a un conductor no manda correo. Un suspendido con sesión abierta deja de
    recibir pedidos.
15. El contador del menú sube al llegar un registro y baja al autorizar o rechazar, sin recargar.
16. Un Despachador ve las solicitudes pero no puede autorizar, rechazar ni ver el código.
17. Funciona igual en la PWA y en el APK.
18. (1.1) El registro tiene 3 pasos con "Paso N de 3"; "Atrás" no borra lo escrito.
19. (1.1) Un correo que ya existe se avisa al terminar el paso 1, no al final.
20. (1.1) Una placa repetida, escrita en otro formato ("abc 123" contra "ABC-123"), se rechaza en el
    paso 3.
21. (1.1) Cerrar la app a mitad del registro y volver retoma donde iba, sin la contraseña.
22. (1.1) En Solicitudes el dueño ve placa y marca y autoriza con un clic; solo con 2 o más
    despachadores activos se le pide elegir uno.
23. (1.1) Un pendiente no aparece en Conductores. Al autorizarlo aparece con su moto; al
    rechazarlo, su placa queda libre.
24. (1.1) Ningún formulario pide licencia; en el Panel se ve deshabilitada con "Por ahora no es
    obligatorio". Con `CONDUCTORES_PEDIR_LICENCIA=true` se vuelve a pedir en el Panel.

## 12. Pruebas automáticas

**Backend (Pest)**, una o más por cada escenario de la lista del negocio:

1. Registro válido → usuario `Conductor` `Pendiente` `origen=App`, contraseña hasheada, sin
   notificaciones, evento emitido.
2. Código incorrecto → 404 en `validar-codigo` y en `registro`.
3. Código regenerado → el viejo da 404; el nuevo funciona.
4. Correo duplicado (también contra un `Rechazado`) → 422.
5. Registro en dos flotillas con el mismo correo → dos usuarios, cada uno en su base.
6. Código de A en la ruta de B → 404.
7. `rol`, `estado`, `origen` en la petición → se ignoran.
8. Autorizar → `Activo`, perfil y vehículo creados, `autorizado_en` y `bienvenida_enviada_en`
   llenos, `BienvenidaConductor` enviada una vez, sin contraseña en el HTML.
9. Rechazar → `Rechazado`, tokens borrados, sin notificaciones.
10. `Pendiente`/`Rechazado`/`Suspendido` → 403 `cuenta_no_activa` en cada ruta operativa; 200 en
    `me`, `logout` y `solicitud`.
11. Autorizar dos veces seguidas → la segunda 409, una sola notificación. Autorizar con
    `bienvenida_enviada_en` ya lleno → no manda.
12. Regenerar → código nuevo distinto, único, auditoría escrita; los tokens existentes siguen
    válidos.
13. Login de un `Activo` existente → igual que hoy. Login de `Suspendido` → credenciales
    incorrectas.
15. Alta manual de `Conductor` → `CredencialesConductor` con contraseña y código corto; estado
    `Activo`; no aparece en Solicitudes.
16. Dos autorizaciones concurrentes (dos conexiones) → un solo perfil, un solo correo.
17. Solicitudes de A no se ven desde B (ni por id: autorizar un id que no existe en B → 404).
- Despachador → 403 en autorizar, rechazar y código.
- `PUT /usuarios/{id}` cambiando estado de un `Pendiente` → 422.
- Migración: todas las flotillas quedan con código único; volver a correrla no los cambia.
- `CodigoRegistro`: formato, normalización y reintento ante choque.
- Límite de intentos: la llamada número 11 en un minuto → 429.

**Backend, 1.1**

- Registro con placa y marca → perfil `INACTIVO` sin licencia y vehículo con placa normalizada.
- Placa repetida en otro formato → 422 `placa` y no queda ni usuario ni perfil.
- `revisar-correo` → `disponible` verdadero o falso; código de otra flotilla → 404; límite de
  intentos.
- Autorizar sin datos → perfil `ACTIVO`; con 2 despachadores y sin elegir → 422 `id_despachador`.
- Rechazar → perfil y vehículo borrados; la placa se puede volver a registrar.
- Listas de Conductores (Panel y Admin central) y activos → sin pendientes ni rechazados.
- Con `pedir_licencia` apagado, `POST` y `PUT /conductores` sin licencia → 201/200 y la licencia
  guardada no cambia; encendido → 422 sin licencia.

**panda_express (node --test)**

- Normalización del código (RN-04).
- La guardia del router manda a `/solicitud` si el estado no es `Activo`.
- 403 `cuenta_no_activa` → recarga `me` y cambia de pantalla.
- El registro exitoso guarda `tenant_slug`.
- (1.1) Borrador: se guarda sin contraseña, se retoma en el paso correcto y se borra al terminar.
- (1.1) Normalización de la placa y validación de cada paso.

**Manual (14):** PWA en navegador móvil y APK en Android con el flujo completo.

## 13. Cambios a otras specs

- **SPEC-036 D1:** marcarlo "Reemplazado por SPEC-037 D1: el repartidor escribe el código corto;
  el slug se conserva en las rutas y en `tenant_slug`".
- **SPEC-036 RN-11.5 y RN-23 de esta spec:** "Código de flotilla" en el correo es el código corto.
- **SPEC-036 RN-16:** agregar que el autorregistro no cuenta como adquirir el rol; su bienvenida es
  `BienvenidaConductor` al autorizar (SPEC-037 RN-16).

## 14. Plan de implementación por etapas

Cada etapa se puede desplegar sola y no rompe los APKs que ya están instalados.

1. **Código de flotilla (backend y Panel).** Migración central, `CodigoRegistro`, alta de flotilla,
   `validar-codigo` (aceptando el slug), la tarjeta en Configuración y el detalle en el Admin
   central. Los correos ya muestran el código corto.
2. **Bloqueo de operación.** `conductor.activo` en las rutas de la app y pruebas de que los
   `Activo` no cambian. Va antes del registro, para que ningún pendiente pueda operar ni un
   minuto.
3. **Registro y solicitudes (backend).** Migración de tenant, registro, solicitud, autorizar,
   rechazar, `BienvenidaConductor`, el evento y el servicio de alta de perfil.
4. **Panel.** Solicitudes de registro, contador y RN-19.
5. **App.** Registro, pantalla de estado, login con código corto y manejo del 403. Nueva versión en
   Google Play.

La 1.1 se implementa sobre la 1.0 antes del primer despliegue, así que se despliegan juntas con
las mismas etapas; la migración de la licencia (D15) va en la etapa 3.

Las migraciones de tenant corren en todas las flotillas con `tenants:migrate`. Ningún deploy a
producción se hace sin autorización expresa.

## 15. Riesgos

- **RN-20 toca a todos los conductores.** Si algún conductor `Activo` en producción no tiene
  perfil, o lo tiene `INACTIVO`, hoy puede entrar a la app y con esta spec dejaría de poder
  operar. Antes de la etapa 2 hay que correr una consulta en cada flotilla para contarlos.
- **APKs viejos.** No conocen el 403 `cuenta_no_activa`: a un suspendido le mostrarán un error
  genérico. No afecta a los `Activo`. Los APKs viejos tampoco muestran "Registrarme", así que solo
  se puede registrar quien tenga la versión nueva.
- **Cambiar el enum de `usuarios.estado`** en MySQL reescribe la tabla. En las bases actuales es
  pequeña, pero se corre fuera de horario.
- **Código del slug durante la transición (D6).** Mientras se acepte el slug, quien lo conozca
  puede registrarse sin el código nuevo. El riesgo es bajo porque toda solicitud necesita
  autorización.
- **Correo que no llega al autorizar (RN-16).** El conductor ya puede trabajar; la app se lo
  muestra aunque no le llegue el correo.

## 16. Pendientes

- Definir cuándo se deja de aceptar el slug como código (D6). Por ejemplo, 60 días después de
  publicar la app nueva.
- Consulta previa de RN-20 en producción (conductores `Activo` sin perfil `ACTIVO`).
- ~~Ubicación de la tarjeta del código~~: quedó en Configuración → "Registro de repartidores".
- (1.1) Cuándo se vuelve a pedir la licencia, y si entonces también la pide el registro de la app.

## Versión 1.2 (2026-12-22): tope de 10 repartidores en prueba (spec 051)

Sin implementar.

- En una flotilla con `tipo = Prueba`, el registro desde la app se rechaza si ya hay 10 repartidores
  que no están dados de baja, incluidos los que esperan autorización (spec 051, RN-15). El mensaje
  "Esta flotilla está en prueba y ya tiene 10 repartidores" sale en el campo correo del paso 1
  (`revisar-correo` y el registro final responden 422 en `email`), que la app publicada ya pinta.
- El código de flotilla de una prueba se genera antes de crear la flotilla, para mostrarlo en la
  pantalla de espera (spec 051, RN-05). Mismo formato de D2.

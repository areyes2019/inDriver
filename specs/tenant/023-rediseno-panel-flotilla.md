# Spec: Rediseño del panel de conductores activos ("Flotilla") y mapa a pantalla completa

**Versión 1.1** (2026-12-13: D-55, clic en un conductor centra el mapa en su moto; ver
"Versión 1.1" al final). Antes: 1.0.

## Historia de usuario

Como dueño de tenant en mi papel de Despachador, o como Despachador propiamente, quiero que la
columna derecha del Panel se vea como una lista de flotilla compacta —avatar, nombre, saldo de
viajes y vehículo— ocupando menos ancho, y poder esconderla con su pestaña para que el mapa quede
completamente despejado, sin perder de vista quién está en línea ni quién va ocupado.

## Objetivo / Alcance

`tenant/014-datos-reales-conductores-activos.md` dejó el panel derecho funcionando: un `<aside>`
fijo al 30% con tarjetas de borde gris (nombre + badge del enum `disponibilidad` + placa), y el mapa
central encajonado entre `ml-[20%]` y `mr-[30%]`. Esta spec lo rediseña y lo vuelve colapsable, y de
paso corrige dos huecos que el rediseño destapa: el endpoint no manda el saldo de viajes, y el
sistema no emite ningún aviso de tiempo real cuando un envío se entrega.

Deja funcionando:

- Panel derecho reducido de `w-[30%]` a `w-[20%]`, con encabezado nuevo ("FLOTILLA" + ícono de
  camioneta + píldora "N en línea") y tarjetas nuevas (avatar de inicial, nombre, saldo de viajes,
  vehículo, badge).
- Mapa a pantalla completa: toda la ventana de borde a borde (`h-screen w-screen`), también por
  detrás del menú lateral (spec 032), con los paneles flotando encima en vez de robarle espacio.
- Pestaña con icono de flotilla (`tabler:car`) pegada al borde izquierdo del panel, que lo desliza
  fuera de la pantalla por la derecha y, con el panel escondido, queda pegada al borde derecho de la
  ventana para reabrirlo. Comparte una pila de pestañas con la del chat de WhatsApp, justo debajo
  (spec 032, paso 3).
- Badge calculado: `Ocupado` (naranja) si el conductor trae un pedido activo, `Disponible` (verde)
  si no. Ya no se muestra el texto crudo del enum.
- `saldo_viajes` (viajes prepagados restantes) en `GET /t/{slug}/conductores/activos`.
- Evento nuevo `PedidoEntregado` (`pedido.entregado`) en el canal del tenant, para que el badge y el
  saldo del panel se corrijan solos al cerrarse un envío.

**No** incluye:

- Click, filtros, búsqueda o acciones sobre los ítems (el panel sigue siendo de solo lectura).
  — *La 1.1 agrega el clic para centrar el mapa.*
- Resaltar en el mapa al conductor seleccionado en la lista, ni viceversa. — *La 1.1 cubre de la
  lista al mapa.*
- Colapsar también el panel izquierdo ("Viajes en turno"), que se queda tal cual.
- Recordar el estado colapsado entre recargas (ver "Decisión técnica").
- Descontar la comisión del saldo en dinero al entregar (`conductores.saldo`), que hoy no ocurre —
  ver "Hallazgo".
- Cambios a `panda_express`.

## Decisión técnica

### El mapa sale del carril centrado de `TenantLayout`

`TenantLayout.vue:110` envuelve todo su `<slot />` en
`<main class="mx-auto max-w-screen-xl px-4 pb-4 pt-[5.25rem] md:px-8 md:pb-8 md:pt-[6.25rem]">`.
Ese carril de 1280px con padding es lo que hoy impide que el mapa toque los bordes de la ventana,
por más grande que sea el monitor; los paneles nunca lo notaron porque son `fixed` y se salen del
flujo. Se agrega a `TenantLayout` una prop booleana `anchoCompleto` (default `false`): cuando es
`true`, el `<main>` pierde `mx-auto max-w-screen-xl` y todo su padding, sin margen ni relleno: el
tenant no tiene barra superior (spec 032), así que no hay franja que reservar arriba.

Solo `PanelView.vue` la activa; el resto de las pantallas del tenant (Clientes, Usuarios,
Despachadores, Conductores, Configuración) siguen renderizándose exactamente igual. Se descarta un
`<slot name="full-bleed">` alternativo: obligaría a cada vista a saber en qué ranura va, cuando la
diferencia es una sola decisión booleana de la vista.

### El mapa cubre toda la ventana; los paneles flotan encima

`PanelView.vue` pierde el `<div class="ml-[20%] mr-[30%] min-h-[calc(100vh-4.25rem-2rem)]">` que
envolvía a `<MapaConductores />`. En su lugar, el contenedor del mapa pasa a
`class="h-screen w-screen"`, que dentro del `<main>` sin padding equivale a toda la ventana de borde
a borde, también por detrás del menú lateral (spec 032).

Los dos `<aside>` fijos van de `top: var(--alto-banda)` al borde inferior, con `z-30` (spec 032), así
que quedan encima del mapa. Se conserva el estilo de "losa": pegados al borde, de arriba a abajo, sin margen ni
esquinas redondeadas, separados del mapa por `shadow-xl`. Se descartan las variantes de tarjeta
flotante con margen y de panel semitransparente: la primera desperdicia ancho en un panel que
justamente se está angostando al 20%, y la segunda baja el contraste de nombres y saldos sobre un
mapa lleno de color.

Consecuencia asumida: el mapa sigue existiendo bajo los paneles, pero esa franja no es visible ni
clickeable. Es el precio de que los paneles floten, y es el comportamiento que se pidió.

### `MapaConductores` necesita un aviso de "cambiaste de tamaño"

La API de Google Maps calcula el viewport una sola vez, al montarse: si su contenedor cambia de
tamaño después, la superficie nueva queda en gris hasta que el usuario arrastra el mapa. Esto se
dispara dos veces en esta spec — al pasar el contenedor a pantalla completa y, sobre todo, cada vez
que el panel derecho se colapsa o se expande (el mapa gana o pierde un 20% de ancho visible).

`MapaConductores.vue` expone un método `redimensionar()` vía `defineExpose`, que dispara el `resize`
de Google Maps y reencuadra. `PanelView.vue` lo invoca al terminar la animación de colapso (evento
`transitionend` del `<aside>`, no un `setTimeout` con el número mágico de la duración, que se
desincroniza si la animación cambia).

### El badge se calcula en el frontend a partir del pedido asignado

`conductores.disponibilidad` no sirve para esto: la app del repartidor solo escribe `DISPONIBLE` al
conectarse y `FUERA_DE_SERVICIO` al desconectarse (`EstadoController@actualizar`, spec
`tenant/013`), nunca `OCUPADO`. Un panel que muestre ese enum diría "Disponible" para un conductor
que va manejando con el paquete encima.

`ConductorActivoResource` ya expone `pedido_asignado` (el pedido en estado no final del conductor;
`ConductorController::activos()` filtra con
`whereNotIn('estado', PedidoEstadoService::ESTADOS_FINALES)` y spec `tenant/020` RN-06 garantiza que
hay como mucho uno). El badge sale de ahí:

| Condición | Texto | Color `UiBadge` |
| --- | --- | --- |
| `pedido_asignado !== null` | `Ocupado` | `orange` |
| `pedido_asignado === null` | `Disponible` | `green` |

Se descarta desglosar la etapa del viaje (`Recogiendo`/`Entregando`): son etiquetas más largas en un
panel que se está reduciendo al 20%. Se descarta también anteponer `DESCANSO`/`FUERA_DE_SERVICIO`
del enum: esta lista solo contiene conductores `ONLINE`, y esos valores hoy no se producen.

`disponibilidad` se conserva en la respuesta del endpoint (lo consume `MapaConductores.vue`); lo que
cambia es que este panel deja de pintarlo.

### `saldo_viajes` se calcula en el índice, no por fila

El panel muestra los **viajes prepagados restantes**, no el saldo en dinero. Se reusa exactamente la
fórmula y el patrón que ya tiene `ConductorController::index()` (`ConductorController.php:43-44`,
spec `tenant/015`): `withSum('ventasViajes as viajes_vendidos', 'cantidad_viajes')` +
`withCount(['pedidos as viajes_consumidos' => fn ($q) => $q->where('prepago_descontado', true)])`, y
la resta en el resource. Ambos son subconsultas independientes del `with('pedidos')` acotado que ya
tiene `activos()`, así que conviven sin pisarse y sin N+1 (una consulta para toda la lista, no una
por conductor como haría `GET /conductores/{id}/saldo-viajes`).

Se manda **siempre**, sin condicionar a la modalidad del tenant, por la misma razón que en spec
`tenant/015`: evitarle al panel una petición previa a `/configuracion` solo para saber si pedir el
campo. En un tenant configurado en modalidad `Comision` el número será 0 y poco informativo; se
asume aceptable porque la operación actual es Prepago (el default de
`ConfiguracionTenant::MODALIDAD`).

### Falta el aviso de tiempo real al entregar

`PedidoEstadoService::notificarConductores()` (`PedidoEstadoService.php:115-142`) emite
`PedidoYaTomado` (`pedido.tomado`) al pasar a `TOMADO` y `PedidoCanceladoParaConductor`
(`pedido.cancelado`) al cancelar, pero al pasar a `ENTREGADO` cae en el `default => null` del `match`
y no emite nada al canal del tenant.

Con el badge calculado por pedido asignado, ese hueco deja de ser cosmético: un conductor que
entrega su paquete quedaría en naranja "Ocupado" indefinidamente, y su saldo de viajes seguiría
mostrando el valor previo al descuento — información falsa, peor que no mostrarla. Se agrega
`PedidoEntregado` (`pedido.entregado`), calcado de `PedidoYaTomado`: mismo canal privado
`tenant.{slug}.conductores`, misma carga `['id_pedido', 'event_id']`, mismo carácter no crítico de
spec `tenant/018` RN-05 (solo socket, sin respaldo de push — si se pierde, la lista se corrige en la
siguiente recarga).

### Qué eventos recarga el panel

Hoy `ConductoresActivos.vue` solo escucha `conductor.disponibilidad-cambiada`. Con el saldo y el
badge nuevos, la lista tiene tres fuentes más de cambio, todas ya presentes en el canal:

| Evento | Por qué afecta al panel |
| --- | --- |
| `conductor.disponibilidad-cambiada` | entra o sale un conductor de la lista (ya se escuchaba) |
| `pedido.tomado` | un conductor pasa a `Ocupado` |
| `pedido.cancelado` | un conductor vuelve a `Disponible` sin entregar |
| `pedido.devuelto` (SPEC-027) | el conductor canceló y vuelve a `Disponible` |
| `pedido.incidencia` (SPEC-027) | el Panel cerró el viaje y el conductor vuelve a `Disponible` |
| `pedido.entregado` (nuevo) | vuelve a `Disponible` y baja su saldo de viajes |
| `saldo.acreditado` | el dueño le vendió viajes (`VentaViajeConductorController.php:68`) |

Todos disparan la misma `cargarConductores()` ya existente, igual que hace `MapaConductores.vue`
(`MapaConductores.vue:109-111`). Se descarta actualizar el ítem en memoria a partir de la carga del
evento: los payloads traen `id_pedido`, no el conductor ni su saldo recalculado, y la lista es
corta.

> **Reemplazado por `tenant/027-panel-reactivo-sin-recargas.md`.** La decisión de recargar la lista
> completa en cada evento resultó insostenible: con `ConductoresActivos`, `MapaConductores` y
> `ServiciosEnTurno` recargando por su cuenta contra un limitador de 20 peticiones por minuto, un
> viaje que se toma y se entrega producía 429 y dejaba los dos paneles en "No se pudo cargar". El
> motivo que aquí se daba —"los payloads traen `id_pedido`, no el conductor ni su saldo"— la 027 lo
> resuelve por el otro lado: enriquece los payloads con el saldo y el conductor completos, y el
> Panel actualiza el ítem en memoria sin pedir nada. La tabla de eventos de arriba sigue siendo
> correcta en **qué** eventos afectan al panel; lo que cambia es que ya no recargan, aplican.

El toast "X está en línea" se sigue mostrando **solo** desde `conductor.disponibilidad-cambiada` con
`DISPONIBLE`, como hoy; los eventos nuevos recargan en silencio.

### Si la flotilla está abierta lo decide `PanelView`, y no se recuerda entre recargas

La flotilla comparte el lado derecho con el panel de chat de WhatsApp (spec 032, paso 3), y los dos
no pueden estar abiertos a la vez: abrir uno cierra el otro. Por eso el estado ya no es un `ref`
local de `ConductoresActivos`: `PanelView` es dueño de cuál panel derecho está abierto
(`'flotilla' | 'chat' | null`, empieza en `'flotilla'`) y se lo pasa como prop `abierto`. La pestaña
también sale del componente, a la pila compartida `PestanasPanelDerecho`. `PanelView` sigue
escuchando `@colapso-terminado` para llamar a `redimensionar()` del mapa.

Se descarta persistirlo en `localStorage`: un panel que sigue escondido al día siguiente se lee como
"la flotilla desapareció", no como "yo la escondí". Abierto es el estado normal; esconderlo es una
acción momentánea y cada carga de `/panel` vuelve a abrirlo.

La animación es `transition-transform duration-[400ms] ease-in-out` con `translate-x-0` /
`translate-x-full`, el mismo patrón y la misma duración que ya usan `NuevaEntregaPanel.vue:267` y
`DetalleEnvioPanel.vue:74`. Un corte seco haría imposible entender a dónde se fue el panel; por eso
hay animación, y por eso se respeta `prefers-reduced-motion` (quien tenga activada la reducción de
movimiento en su sistema operativo lo ve aparecer y desaparecer sin deslizamiento).

### Formato del saldo y de la línea de vehículo

`saldo_viajes` es un entero de viajes, no dinero: se pinta como `Saldo: 12 viajes` (`1 viaje` en
singular, `0 viajes` cuando no le quedan). No se usa `Intl.NumberFormat` con `currency`, que
aplicaría al saldo en dinero que esta spec no muestra.

La línea de vehículo se arma con lo que hoy existe en la tabla `vehiculos`: **solo `placa` y
`marca`**. Las columnas `modelo`, `anio` y `color` fueron eliminadas por
`2026_09_04_160000_drop_modelo_anio_color_from_vehiculos_table.php`, así que no es posible
reproducir literalmente "Italica, Blanca HJT5636" ni "Honda Civic" del mockup. Se muestra
`"{marca} {placa}"`, o solo la placa si no hay marca, o `"Sin vehículo"` si el conductor no tiene
uno.

### Se replica el marcado del avatar en vez de reusar `UiPersonListItem`

`UiPersonListItem` existe en `components/ui/` y hoy solo aparece en `StyleGuideView.vue`, nunca en
una pantalla real. No encaja aquí sin cambios: le falta la línea del saldo, su avatar es `h-10 w-10`
(demasiado para un panel al 20%) y su badge va en línea con el nombre, no alineado a la derecha del
ítem. Ampliarlo con props opcionales para un único consumidor produciría una pieza compartida con
más opciones que usos. `ConductoresActivos.vue` escribe su propio `<li>`, igual que ya hacía.

## Hallazgo (fuera de alcance, documentado)

En modalidad `Comision`, `PedidoEstadoService::liquidarConductor()`
(`PedidoEstadoService.php:191-214`) calcula `comision_calculada` sobre el pedido pero **no descuenta
nada de `conductores.saldo`**; ese saldo en dinero solo se mueve desde `SaldoService` cuando un
`AdminCliente` acredita o ajusta a mano. No se corrige aquí —esta spec muestra viajes prepagados, no
dinero— pero queda registrado porque contradice lo que sugiere `tenant/022`.

## Reglas de negocio

1. El panel derecho mide el 20% del ancho de la ventana (antes 30%), sigue fijo al borde derecho,
   desde el borde superior (debajo de la banda de "Modo prueba" en TEST) hasta el borde inferior.
2. El mapa ocupa toda la ventana de borde a borde, también por detrás del menú lateral (spec 032);
   los paneles se dibujan encima de él.
3. El encabezado del panel muestra un ícono de camioneta, el texto "FLOTILLA" en mayúsculas, y a la
   derecha una píldora verde suave con "N en línea", donde N es la cantidad de conductores de la
   lista.
4. Sin conductores en línea, la píldora dice "0 en línea" y el cuerpo muestra "No hay conductores
   activos".
5. Cada ítem muestra, en este orden: avatar circular con la inicial del nombre, nombre completo,
   `Saldo: N viajes`, línea de vehículo, y un badge alineado a la derecha.
6. El badge dice `Ocupado` (naranja) si el conductor tiene un pedido activo asignado, y `Disponible`
   (verde) si no.
7. La línea de vehículo es `"{marca} {placa}"`; solo `placa` si no hay marca; `"Sin vehículo"` si el
   conductor no tiene vehículo.
8. `Saldo: N viajes` son los viajes prepagados restantes: viajes vendidos al conductor menos pedidos
   suyos con `prepago_descontado = true`. Se concuerda el singular ("1 viaje").
9. Los ítems no tienen borde propio: se separan entre sí por una línea divisoria y espaciado.
10. Los ítems son de solo lectura: no responden al click ni ofrecen acciones. — **Cambiada en la
    1.1:** el clic en un ítem centra el mapa en esa moto (RN-1.1-1). Sigue sin haber otras acciones.
11. La lista se recarga sola con `conductor.disponibilidad-cambiada`, `pedido.tomado`,
    `pedido.cancelado`, `pedido.entregado` y `saldo.acreditado`.
12. El toast "X está en línea" se sigue disparando solo desde `conductor.disponibilidad-cambiada`
    con `disponibilidad = DISPONIBLE`.
13. La pestaña de flotilla (icono `tabler:car`) está pegada al borde izquierdo del panel, arriba de
    la pestaña de WhatsApp; al activarla desliza el panel completo fuera de la pantalla por el borde
    derecho. Con el panel abierto se ve marcada como activa.
14. Con el panel escondido, la pila de pestañas queda pegada al borde derecho de la ventana, y la de
    flotilla lo devuelve. Abrir la flotilla cierra el chat de WhatsApp, y abrir el chat cierra la
    flotilla.
15. El mapa se remide al terminar cada animación de colapso o expansión.
16. El estado colapsado no se recuerda: cada carga de `/panel` muestra el panel abierto.
17. Si el sistema operativo del usuario pide movimiento reducido, el panel cambia de estado sin
    animación de deslizamiento.
18. Los conductores de prueba se listan y se cuentan igual que cualquier otro, sin distintivo.
19. Al pasar un pedido a `ENTREGADO` se emite `pedido.entregado` en el canal privado del tenant.

## Backend (Laravel)

- **Nuevo evento** `app/Events/Tenant/PedidoEntregado.php`: calcado de `PedidoYaTomado`
  (`ShouldBroadcast`, `PrivateChannel("tenant.{$tenantSlug}.conductores")`,
  `broadcastAs(): 'pedido.entregado'`, `broadcastWith(): ['id_pedido', 'event_id']`, `eventId` con
  `Str::uuid()`).
- **`app/Services/PedidoEstadoService.php`**: en `notificarConductores()`, el `match (true)` gana un
  brazo `$nuevoEstado === 'ENTREGADO' => PedidoEntregado::dispatch($pedido->id_pedido, $slug)`,
  junto al de `TOMADO`.
- **`app/Http/Controllers/Tenant/ConductorController.php`**, método `activos()`: se agregan al query
  las dos subconsultas del saldo, con los mismos alias que usa `index()`:
  ```php
  ->withSum('ventasViajes as viajes_vendidos', 'cantidad_viajes')
  ->withCount(['pedidos as viajes_consumidos' => fn ($q) => $q->where('prepago_descontado', true)])
  ```
  Las dos subconsultas van **después** del `->select('conductores.*')` que ya tenía el método:
  `withSum`/`withCount` agregan sus columnas con `addSelect`, y un `select()` posterior las borra —
  el saldo llegaría siempre en 0.
- **`app/Http/Resources/Tenant/ConductorActivoResource.php`**: campos nuevos
  `'saldo_viajes' => (int) $this->viajes_vendidos - (int) $this->viajes_consumidos` y
  `'marca' => $this->vehiculo?->marca` (la línea de vehículo del panel es `"{marca} {placa}"`, y
  hasta ahora el recurso solo mandaba la placa). Los demás campos no cambian.
- Sin migraciones, sin rutas nuevas, sin cambios de permisos.

## Frontend (Vue 3)

- **`frontend/src/layouts/TenantLayout.vue`**: prop nueva `anchoCompleto?: boolean` (default
  `false`). El `<main>` se vuelve `:class`: con `false`, las clases del carril (con el relleno
  izquierdo del menú lateral, spec 032); con `true`, sin clases de relleno ni carril.
- **`frontend/src/views/tenant/panel/PanelView.vue`**:
  - Pasa `ancho-completo` a `TenantLayout`.
  - El `<div>` del mapa cambia de `class="ml-[20%] mr-[30%] min-h-[calc(100vh-4.25rem-2rem)]"` a
    `class="h-screen w-screen"` (spec 032).
  - `mapaRef` nuevo; escucha `@colapso-terminado` de `<ConductoresActivos>` y llama a
    `mapaRef.value?.redimensionar()`.
- **`frontend/src/components/panel/MapaConductores.vue`**: pierde el envoltorio `<UiCard title="Mapa">`
  (su encabezado, esquinas redondeadas y `p-5` impedían que el mapa llegara a los bordes) y queda
  como un `<div class="h-full w-full">`. Gana `defineExpose({ redimensionar })` y se suscribe también
  a `pedido.entregado`, por la misma razón que ya escuchaba `pedido.tomado`: la ruta dibujada deja de
  aplicar.
- **`frontend/src/services/maps/`**: método `resize(containerId)` nuevo en `MapService` (fachada),
  `GoogleProvider` (dispara `google.maps.event.trigger(map, 'resize')` y restaura el centro, que
  `fitBounds` no conserva) y `BaseProvider` (stub, como el resto de la interfaz).
- **`frontend/src/components/panel/ConductoresActivos.vue`** (el grueso del cambio):
  - `ConductorActivo` gana `saldo_viajes: number` y `pedido_asignado: { id_pedido: number } | null`.
  - Prop `abierto: boolean` (la decide `PanelView`); emit `colapso-terminado`.
  - `enLinea = computed(() => conductores.value.length)`.
  - Helpers: `inicial(nombre)`, `textoVehiculo(conductor)`, `textoSaldo(n)`, `badge(conductor)`
    (texto + color).
  - `<aside>`: `w-[20%]` (era `w-[30%]`), más `transition-transform duration-[400ms] ease-in-out` y
    `:class="abierto ? 'translate-x-0' : 'translate-x-full'"` e `inert` cerrado; conserva
    `fixed right-0 z-30 bg-white shadow-xl`, con `top: var(--alto-banda)` y
    `height: calc(100vh - var(--alto-banda))` (spec 032).
  - `<header>`: ícono de camioneta (`@iconify/vue`, ya instalado y ya usado en
    `ServiciosEnTurno.vue:4`), "FLOTILLA" en
    `text-xs font-semibold uppercase tracking-wide text-body`, y píldora "N en línea" a la derecha.
  - Sin botón de colapso propio: la pestaña vive en `PestanasPanelDerecho.vue` (spec 032, paso 3),
    con `aria-expanded`, `aria-label` ("Ocultar panel de flotilla" / "Mostrar panel de flotilla") y
    anillo de foco visible.
  - `@transitionend` en el `<aside>` emite `colapso-terminado`.
  - Ítems: `<li class="flex items-start gap-3 border-b border-default py-3 last:border-b-0">` con
    avatar `h-9 w-9 rounded-full bg-accent-soft text-accent`, nombre `text-sm font-semibold`, saldo
    `text-sm font-semibold text-success-text`, vehículo `text-xs text-body/70 truncate`, badge a la
    derecha. Sin `border` alrededor del ítem.
  - `onMounted`/`onUnmounted`: `bind`/`unbind` de los 5 eventos de la tabla de arriba.
  - Toasts: su contenedor se ancla a `right: calc(var(--ancho-panel-derecho) + 1rem)`, la variable
    que pone `PanelView` con el ancho del panel derecho abierto (20 % la flotilla, 26rem el chat,
    `0px` ninguno; spec 032). Además sale de dentro del `<aside>` y pasa a ser su hermano en
    el template: un ancestro con `transform` se vuelve el bloque contenedor de sus descendientes
    `position: fixed`, así que dentro del panel los toasts viajarían con él al colapsarlo en vez de
    quedarse anclados a la ventana.
- **`frontend/src/assets/main.css`**: bloque `@media (prefers-reduced-motion: reduce)` que anula la
  transición del panel.

## Fuera de alcance

- Persistir el estado colapsado entre recargas.
- Colapsar el panel izquierdo de "Viajes en turno".
- Click, filtros, búsqueda o acciones sobre los ítems. — *La 1.1 agrega el clic para centrar el
  mapa; filtros, búsqueda y otras acciones siguen fuera.*
- Sincronizar selección entre la lista y el mapa. — *La 1.1 cubre de la lista al mapa; del mapa a
  la lista sigue fuera.*
- Distinguir visualmente conductores de prueba.
- Mostrar el saldo en dinero (`conductores.saldo`) o corregir que la comisión no lo descuente.
- Desglosar la etapa del viaje en el badge (`Recogiendo`/`Entregando`).
- Reponer `modelo`, `anio` o `color` en `vehiculos`.
- Cambios a `panda_express`.

## Criterios de aceptación

1. En `/t/{slug}/panel`, el mapa llega a los cuatro bordes de la ventana, también por detrás del
   menú lateral, sin franjas grises ni carril centrado, en pantallas anchas.
2. Las demás pantallas del tenant conservan su carril centrado de 1280px, sin quedar debajo del menú
   lateral (spec 032).
3. El panel derecho mide 20% del ancho y flota sobre el mapa, pegado al borde, de arriba a abajo.
4. El encabezado muestra ícono + "FLOTILLA" + píldora "N en línea", con N igual a la cantidad de
   ítems listados.
5. Cada ítem muestra avatar con inicial, nombre, `Saldo: N viajes`, vehículo y badge.
6. Un conductor con pedido activo muestra `Ocupado` en naranja; uno sin pedido, `Disponible` en
   verde.
7. Al entregar un envío, el panel pasa ese conductor a `Disponible` y baja su saldo de viajes sin
   recargar la página.
8. Al vender viajes a un conductor conectado, su saldo sube en el panel sin recargar la página.
9. La pestaña de flotilla esconde el panel deslizándolo a la derecha y lo devuelve; el mapa se
   remide en ambos casos y no queda gris.
10. La pestaña es alcanzable con Tab, muestra foco visible y anuncia su estado (`aria-expanded`,
    `aria-label`).
11. Con movimiento reducido activado en el sistema operativo, el panel cambia de estado sin
    deslizamiento.
12. Al recargar `/panel` con el panel previamente escondido, vuelve a aparecer abierto.
13. `GET /t/{slug}/conductores/activos` incluye `saldo_viajes` para `AdminCliente` y `Despachador`,
    en una sola consulta (sin N+1).
14. `ENTREGADO` emite `pedido.entregado` en `tenant.{slug}.conductores`.
15. Un conductor sin vehículo muestra "Sin vehículo"; uno con vehículo sin marca, solo la placa.
16. Los toasts de "en línea" siguen apareciendo y no quedan tapados por el panel derecho abierto
    (flotilla o chat), ni con los dos cerrados.
17. ESLint/Prettier corren sin errores; Pint corre sin errores; `php artisan test` pasa, con
    `ConductoresActivosTest` actualizado (`saldo_viajes` en la respuesta) y prueba nueva de que
    `ENTREGADO` emite `PedidoEntregado`.

## Supuestos asumidos (registro completo)

1. "Reducir al 20%" se refiere al ancho del panel, no al tamaño de la tipografía; el panel sigue
   fijo al borde derecho.
2. El mapa ocupa toda la ventana de borde a borde y pasa por detrás del menú lateral flotante
   (spec 032); no hay barra superior. Los paneles flotan encima del mapa en vez de reducirle el
   área.
3. Al angostar el panel, los textos largos se truncan con "…"; no se reduce el tamaño de fuente.
4. El título pasa a "FLOTILLA" en mayúsculas, pequeño y en gris, con ícono de camioneta a la
   izquierda.
5. El contador "N en línea" es la cantidad de conductores listados en ese momento.
6. Sin conductores, la píldora dice "0 en línea" y se conserva el mensaje "No hay conductores
   activos".
7. Cada ítem gana un avatar circular con la inicial del nombre, en el morado del acento.
8. Los ítems pierden el borde completo y se separan por líneas divisorias y espaciado.
9. Se agrega la línea `Saldo: N viajes` — viajes prepagados restantes, no dinero (decisión del
   usuario). En un tenant en modalidad `Comision` ese número será 0; se acepta.
10. La línea de vehículo es `"{marca} {placa}"`, y no puede reproducir el color ni el modelo del
    mockup porque esas columnas ya no existen en la base de datos.
11. El badge dice `Disponible` (verde) u `Ocupado` (naranja), calculado por la presencia de un
    pedido activo asignado, no por la columna `disponibilidad`.
12. Los ítems siguen siendo de solo lectura.
13. La pestaña de colapso lleva el icono de flotilla, no una flecha, y vive pegada al borde izquierdo
    del panel, encima de la del chat de WhatsApp; lo saca por la derecha.
14. El movimiento es una animación de deslizamiento de 400ms, la misma que ya usan los otros paneles
    deslizantes del proyecto.
15. Con el panel escondido queda una pestaña de reapertura pegada al borde derecho, para no dejar al
    usuario sin salida.
16. Con el panel escondido, el mapa queda visible en todo ese ancho (ya lo ocupaba: solo deja de
    estar tapado).
17. El estado colapsado no se persiste entre recargas.
18. Los toasts de "en línea" se siguen mostrando con el panel colapsado, reacomodados según el
    panel derecho que esté abierto.
19. El contador y la lista incluyen a los conductores de prueba sin distintivo, porque en esta etapa
    toda la operación es ficticia.
20. El endpoint necesita mandar `saldo_viajes`, que hoy no manda.
21. Hace falta un evento de tiempo real al entregar un pedido, que hoy no existe, para que el badge
    calculado y el saldo no queden desactualizados.
22. El panel recarga la lista completa ante cada evento, en vez de actualizar el ítem afectado en
    memoria. — **Deuda pagada en `tenant/027-panel-reactivo-sin-recargas.md`**, que era la causa de
    los 429 y del parpadeo de los dos paneles.
23. Se replica el marcado del avatar en el propio componente en vez de ampliar `UiPersonListItem`
    para un único consumidor.
24. `TenantLayout` gana una prop `anchoCompleto` que solo activa `PanelView`; las demás pantallas no
    cambian.
25. Se respeta la preferencia de movimiento reducido del sistema operativo.

---

## Versión 1.1 — clic en un conductor centra el mapa en su moto (D-55)

> Historia del dueño (2026-12-13): *"cuando un conductor está en camino, en el panel quiero poder
> hacer clic sobre él y centrar su ubicación donde esté en el mapa, porque cuando más de 10 o 15
> motos estén navegando será importante que pueda ubicar bien a los motociclistas"*.

### Qué agrega la 1.1

- Cada fila de la Flotilla se vuelve un botón: al hacer clic, el mapa se desliza hasta la moto de
  ese conductor, se acerca a nivel de calle y su marcador salta unos segundos.
- Nada más cambia: ni el backend, ni los eventos, ni el orden de la lista, ni `panda_express`. La
  ubicación ya llega al Panel (`ConductorActivo.latitud` / `longitud`, actualizada con
  `ubicacion.actualizada`, spec tenant/027).

### Decisión técnica (1.1)

#### La lista y el mapa se hablan por el store del Panel

`ConductoresActivos` y `MapaConductores` son hermanos dentro de `PanelView` y ya leen los dos de
`usePanelStore` (spec tenant/027). La lista no llama al mapa: escribe en el store una petición de
enfoque y el mapa, que la observa, se mueve.

- `usePanelStore` gana `enfoqueConductor: { id_conductor: number; marca: number } | null` y la
  acción `enfocarConductor(id)`. `marca` es un contador que sube en cada clic, para que dos clics
  seguidos sobre el mismo conductor vuelvan a centrar (un `watch` sobre el puro id no se dispararía
  la segunda vez).
- `enfocarConductor(id)` también llama a `resaltar('conductor:{id}')`, el mismo resaltado de fila
  que ya usan los avisos de tiempo real, así que la fila elegida se pinta en `bg-accent-soft`.
- Se descarta un `defineExpose` en el mapa invocado desde `PanelView`: obligaría a pasar un evento
  de la lista a la vista y de la vista al mapa, cuando el store ya es el punto común de los dos.

#### Centrar en el hueco visible, no en el centro del mapa

El mapa ocupa toda la ventana y los dos paneles flotan encima (RN-2): "Viajes en turno" a la
izquierda y la Flotilla (o el chat) a la derecha, ambos colapsables. Si la moto se pone en el centro
real del mapa puede quedar oculta tras un panel. Al recibir el enfoque, `MapaConductores` mide en
ese instante, con `getBoundingClientRect()`, cuánto tapan los paneles por cada lado (0 si están
colapsados) y le pasa a `MapService` ese relleno. El punto queda en el centro del hueco que se ve
entre los dos.

- `MapService` / `BaseProvider` / `GoogleProvider` ganan
  `enfocar(containerId, position, { zoomMinimo, relleno: { izquierda, derecha } })`.
- En `GoogleProvider`: si el zoom actual es menor que `zoomMinimo` (16, nivel de calle), lo sube a
  16; si ya es mayor, lo respeta (no aleja). Después calcula con la proyección del mapa un centro
  corrido `(derecha - izquierda) / 2` píxeles respecto a la moto y hace `map.panTo(centro)`
  (desplazamiento suave). Se descartó `panTo` seguido de `panBy`: encadenados, el segundo
  interrumpe la animación del primero. Si la distancia es mayor que la pantalla, Google salta en vez
  de deslizar, y se acepta.
- Los elementos que tapan el mapa llevan `data-tapa-mapa="izquierda"` o `"derecha"`: el menú lateral
  (`UiSidebar`) y "Viajes en turno" a la izquierda; la Flotilla y el chat de WhatsApp a la derecha.
  De cada lado cuenta el que más tape. Si entre los dos taparan todo el mapa, se usa el centro real.
  El cálculo vive en `services/maps/enfoqueConPaneles.ts`, sin Google ni DOM, para poder probarlo.
- Se conserva `centerOn` tal cual: lo usan otros consumidores y no compensa paneles.

#### El marcador salta unos segundos

Los marcadores del Panel son `google.maps.Marker` clásicos, que traen
`setAnimation(google.maps.Animation.BOUNCE)`. `GoogleProvider` gana `destacarMarcador(containerId,
markerId, ms)`: activa el salto y lo quita a los 2 s. Un segundo clic antes de que termine reinicia
el plazo. Con `prefers-reduced-motion` no salta: el resaltado de la fila basta.

#### Centrado de una sola vez

El mapa se mueve en el momento del clic y no persigue a la moto mientras avanza: perseguirla le
quitaría al despachador el control del mapa justo cuando quiere mirar alrededor (otras motos, el
destino). Para volver a ubicarla, otro clic.

#### El orden congelado protege el clic

La lista se reordena sola cuando cambian los estados, pero ya se congela mientras el puntero está
encima (`useOrdenEstable`, `congelar` / `descongelar`). Con eso la fila no se mueve bajo el cursor
justo al hacer clic, y el clic cae en el conductor que se ve. No se agrega nada; queda registrado
porque la 1.1 depende de ello.

### Reglas de negocio (1.1)

1. **RN-1.1-1.** Clic en cualquier parte de la fila de un conductor (inicial, nombre, saldo,
   vehículo, badge) centra el mapa en su ubicación.
2. **RN-1.1-2.** Aplica a todos los conductores de la lista con ubicación conocida, estén `Ocupado`
   o `Disponible`.
3. **RN-1.1-3.** El mapa se desliza hasta la moto y se acerca a nivel de calle (zoom 16); si ya
   estaba más cerca, no se aleja.
4. **RN-1.1-4.** La moto queda en el centro de la parte del mapa que no tapan los paneles abiertos.
5. **RN-1.1-5.** El centrado ocurre una vez, al hacer clic; el mapa no sigue a la moto después.
6. **RN-1.1-6.** El marcador de esa moto salta durante 2 segundos, y la fila se resalta con el
   mismo color suave de los avisos de tiempo real.
7. **RN-1.1-7.** Si el conductor aún no tiene ubicación, el mapa no se mueve y aparece el toast
   "Aún no hay ubicación de {nombre}".
8. **RN-1.1-8.** El clic no cierra la Flotilla.
9. **RN-1.1-9.** La fila muestra que es clicable: cambia de fondo al pasar el puntero y el cursor es
   una mano.
10. **RN-1.1-10.** La fila se puede usar con teclado: se alcanza con Tab, muestra foco visible y se
    activa con Enter o Espacio.
11. **RN-1.1-11.** Con movimiento reducido el marcador no salta y el mapa puede saltar en vez de
    deslizarse.

### Frontend (1.1)

- **`frontend/src/stores/panel.ts`**: estado `enfoqueConductor` y acción
  `enfocarConductor(id_conductor)` (sube `marca` y llama a `resaltar`).
- **`frontend/src/components/panel/ConductoresActivos.vue`**: el contenido de cada `<li>` pasa a un
  `<button type="button">` de ancho completo (accesible por teclado sin `tabindex` ni manejo manual
  de teclas), con `hover:bg-slate-50`, `cursor-pointer`, anillo de foco visible y
  `aria-label="Ver a {nombre} en el mapa"`. Al hacer clic: si el conductor no tiene `latitud` /
  `longitud`, muestra el toast de RN-1.1-7; si las tiene, llama a `panel.enfocarConductor(id)`.
- **`frontend/src/components/panel/MapaConductores.vue`**: `watch` sobre
  `panel.enfoqueConductor`; mide los paneles visibles (`data-tapa-mapa`) y llama a `mapService.enfocar(...)` y a
  `mapService.destacarMarcador(..., 2000)`. Si el marcador aún no existe (sin ubicación), no hace
  nada.
- **`frontend/src/services/maps/`** (`MapService`, `BaseProvider`, `GoogleProvider`): métodos
  nuevos `enfocar` y `destacarMarcador`, descritos arriba. `BaseProvider` los declara como el resto
  de la interfaz.
- **`ServiciosEnTurno.vue`, `ChatWhatsappPanel.vue`, `ConductoresActivos.vue`, `UiSidebar.vue`**:
  atributo `data-tapa-mapa` en su elemento raíz.
- Sin cambios en backend, rutas, permisos ni migraciones.

### Fuera de alcance (1.1)

- Clic en un marcador del mapa para encontrar al conductor en la lista.
- Seguir a la moto de forma continua ("modo seguimiento").
- Buscar o filtrar conductores en la lista.
- Cambios a `panda_express`.

### Criterios de aceptación (1.1)

1. Con varios conductores en línea, clic en uno lleva el mapa a su moto, acercado a nivel de calle,
   y su marcador salta unos 2 s.
2. Con la Flotilla y "Viajes en turno" abiertos, la moto queda en el centro del hueco visible, no
   debajo de un panel; con uno de ellos colapsado, el centro se recalcula.
3. Si el mapa ya estaba más cerca que el zoom 16, el clic no lo aleja.
4. Dos clics seguidos sobre el mismo conductor vuelven a centrar (por ejemplo, después de arrastrar
   el mapa).
5. Un conductor sin ubicación muestra el toast "Aún no hay ubicación de {nombre}" y el mapa no se
   mueve.
6. La fila se alcanza con Tab, muestra foco y se activa con Enter.
7. La Flotilla sigue abierta después del clic.
8. Con movimiento reducido activado, el marcador no salta.
9. ESLint/Prettier, `vue-tsc` y las pruebas del frontend pasan; hay prueba del cálculo del
   relleno por paneles, del desplazamiento y del zoom que no aleja
   (`services/maps/__tests__/enfoqueConPaneles.test.ts`). El store no tiene prueba propia: las del
   frontend corren con `node --test` sobre módulos sin Pinia ni Vue.

### Supuestos asumidos (1.1)

Todos aprobados por el dueño el 2026-12-13, junto con las cuatro adiciones técnicas (centrar en el
hueco visible, orden congelado, uso con teclado, comunicación por el store).

1. El clic vale en cualquier parte de la fila.
2. Aplica a todos los conductores con ubicación, no solo a los que van en camino.
3. Desplazamiento suave y acercamiento a nivel de calle, sin alejar si ya estaba más cerca.
4. Centrado de una sola vez, sin seguimiento.
5. El marcador salta unos 2 s.
6. La fila se resalta con el color de los avisos de tiempo real.
7. Sin ubicación: toast "Aún no hay ubicación de {nombre}".
8. La Flotilla no se cierra al hacer clic.
9. La fila muestra que es clicable (fondo al pasar el puntero, cursor de mano).
10. Del mapa a la lista queda fuera de alcance.

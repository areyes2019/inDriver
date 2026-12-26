<?php

use App\Http\Controllers\Admin\AdminClienteCiudadController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\ConductorTenantController;
use App\Http\Controllers\Admin\CreditoPaqueteController;
use App\Http\Controllers\Admin\EspectadorController;
use App\Http\Controllers\Admin\PaqueteViajeController;
use App\Http\Controllers\Admin\PromocionesTenantController;
use App\Http\Controllers\Admin\TenantController;
use App\Http\Controllers\Cliente\AccesoController as ClienteAccesoController;
use App\Http\Controllers\Cliente\CotizacionController as ClienteCotizacionController;
use App\Http\Controllers\Cliente\DireccionController as ClienteDireccionController;
use App\Http\Controllers\Cliente\ManifiestoController as ClienteManifiestoController;
use App\Http\Controllers\Cliente\MarcaArchivoController as ClienteMarcaArchivoController;
use App\Http\Controllers\Cliente\MarcaController as ClienteMarcaController;
use App\Http\Controllers\Cliente\PedidoController as ClientePedidoController;
use App\Http\Controllers\Cliente\PerfilController as ClientePerfilController;
use App\Http\Controllers\ContactoController;
use App\Http\Controllers\FlotillaCodigoController;
use App\Http\Controllers\Prueba\PruebaController;
use App\Http\Controllers\SeguimientoPublicoController;
use App\Http\Controllers\Tenant\AgenteAvisoController;
use App\Http\Controllers\Tenant\AuthController as TenantAuthController;
use App\Http\Controllers\Tenant\CambioRutaPendienteController;
use App\Http\Controllers\Tenant\ClienteController;
use App\Http\Controllers\Tenant\CodigoRegistroController;
use App\Http\Controllers\Tenant\ComisionController;
use App\Http\Controllers\Tenant\ConciliacionClienteController;
use App\Http\Controllers\Tenant\Conductor\AjusteCambioRutaController as ConductorAjusteCambioRutaController;
use App\Http\Controllers\Tenant\Conductor\AuthController as ConductorAuthController;
use App\Http\Controllers\Tenant\Conductor\DispositivoController as ConductorDispositivoController;
use App\Http\Controllers\Tenant\Conductor\EstadoController as ConductorEstadoController;
use App\Http\Controllers\Tenant\Conductor\GpsTokenController as ConductorGpsTokenController;
use App\Http\Controllers\Tenant\Conductor\MensajeController as ConductorMensajeAppController;
use App\Http\Controllers\Tenant\Conductor\NavegacionController as ConductorNavegacionController;
use App\Http\Controllers\Tenant\Conductor\PedidoController as ConductorPedidoController;
use App\Http\Controllers\Tenant\Conductor\RegistroController as ConductorRegistroController;
use App\Http\Controllers\Tenant\Conductor\SaldoController as ConductorSaldoController;
use App\Http\Controllers\Tenant\Conductor\SyncController as ConductorSyncController;
use App\Http\Controllers\Tenant\Conductor\UbicacionController as ConductorUbicacionController;
use App\Http\Controllers\Tenant\ConductorController;
use App\Http\Controllers\Tenant\ConductorMensajeController;
use App\Http\Controllers\Tenant\ConfiguracionController;
use App\Http\Controllers\Tenant\DespachadorController;
use App\Http\Controllers\Tenant\DireccionClienteController;
use App\Http\Controllers\Tenant\MarcaAppController;
use App\Http\Controllers\Tenant\ModificacionRutaController;
use App\Http\Controllers\Tenant\PedidoController;
use App\Http\Controllers\Tenant\PrimerosPasosController;
use App\Http\Controllers\Tenant\PromocionController;
use App\Http\Controllers\Tenant\SaldoConductorController;
use App\Http\Controllers\Tenant\SolicitudRegistroController;
use App\Http\Controllers\Tenant\UsuarioController;
use App\Http\Controllers\Tenant\VentaViajeConductorController;
use App\Http\Controllers\Tenant\WhatsappBandejaController;
use App\Http\Controllers\Tenant\ZonaCoberturaController;
use App\Http\Controllers\WhatsappWebhookController;
use Illuminate\Broadcasting\BroadcastController;
use Illuminate\Support\Facades\Route;

// spec tenant/031: una sola URL para todas las flotillas; el tenant sale del número. Sin `tenant.slug`
// ni sesión: lo que la protege es la firma de Meta.
Route::get('/webhooks/whatsapp', [WhatsappWebhookController::class, 'verificar']);
Route::post('/webhooks/whatsapp', [WhatsappWebhookController::class, 'recibir']);

// spec tenant/037, RN-04: el repartidor encuentra su flotilla con el código de registro. Central:
// el código no dice todavía a qué base ir.
Route::post('/flotillas/validar-codigo', [FlotillaCodigoController::class, 'validar'])
    ->middleware('throttle:codigo-flotilla');

// Formulario de contacto de la página pública (vlyyt.mx).
Route::post('/contacto', [ContactoController::class, 'store'])->middleware('throttle:contacto');

// spec 051: "Quiero una prueba". Público; lo protegen el freno contra robots y los límites.
Route::prefix('prueba')->middleware('throttle:prueba')->group(function () {
    Route::get('/opciones', [PruebaController::class, 'opciones']);
    Route::post('/codigo', [PruebaController::class, 'codigo'])->middleware('throttle:prueba-codigo');
    Route::post('/codigo/{uuid}/reenviar', [PruebaController::class, 'reenviar'])->middleware('throttle:prueba-codigo');
    Route::post('/codigo/{uuid}/confirmar', [PruebaController::class, 'confirmar']);
    Route::post('/{uuid}/crear', [PruebaController::class, 'crear']);
});

Route::prefix('admin')->group(function () {
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:admin-login');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [AuthController::class, 'resetPassword']);

    Route::middleware('auth:admin')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);

        Route::middleware('throttle:admin-tenants')->group(function () {
            Route::get('/tenants', [TenantController::class, 'index']);
            Route::post('/tenants', [TenantController::class, 'store']);
            Route::get('/tenants/{tenant}', [TenantController::class, 'show']);
            Route::put('/tenants/{tenant}', [TenantController::class, 'update']);
            Route::patch('/tenants/{tenant}/estado', [TenantController::class, 'cambiarEstado']);
            // spec tenant/044, D-07: Moto Panda habilita las promociones por flotilla.
            Route::patch('/tenants/{tenant}/promociones', [PromocionesTenantController::class, 'update']);
            Route::delete('/tenants/{tenant}', [TenantController::class, 'destroy']);

            Route::get('/paquetes-viajes', [PaqueteViajeController::class, 'index']);
            Route::post('/paquetes-viajes', [PaqueteViajeController::class, 'store']);
            Route::get('/paquetes-viajes/{paquete}', [PaqueteViajeController::class, 'show']);
            Route::put('/paquetes-viajes/{paquete}', [PaqueteViajeController::class, 'update']);
            Route::patch('/paquetes-viajes/{paquete}/estado', [PaqueteViajeController::class, 'cambiarEstado']);
            Route::delete('/paquetes-viajes/{paquete}', [PaqueteViajeController::class, 'destroy']);

            Route::post('/tenants/{tenant}/creditos-paquetes', [CreditoPaqueteController::class, 'store']);

            Route::get('/tenants/{tenant}/admins-cliente', [AdminClienteCiudadController::class, 'index']);
            Route::put('/tenants/{tenant}/admins-cliente/{idUsuario}/ciudades', [AdminClienteCiudadController::class, 'update']);

            Route::get('/tenants/{tenant}/conductores', [ConductorTenantController::class, 'index']);
            Route::post('/tenants/{tenant}/conductores', [ConductorTenantController::class, 'store']);
            Route::post('/tenants/{tenant}/conductores/{idConductor}/vender-viajes', [ConductorTenantController::class, 'venderViajes'])
                ->whereNumber('idConductor');

            Route::post('/tenants/{tenant}/espectador', [EspectadorController::class, 'store']);
        });
    });
});

Route::prefix('t/{slug}')->middleware('tenant.slug')->group(function () {
    // Enlace de seguimiento de los pedidos de WhatsApp (spec tenant/043, §9): público, sin sesión.
    Route::prefix('envio/{clave}')->group(function () {
        Route::get('/', [SeguimientoPublicoController::class, 'show'])->middleware('throttle:envio-publico');
        Route::get('/avisar', [SeguimientoPublicoController::class, 'avisar'])->middleware('throttle:envio-publico');
        Route::post('/recalcular', [SeguimientoPublicoController::class, 'recalcular'])->middleware('throttle:envio-recalcular');
    });

    Route::post('/login', [TenantAuthController::class, 'login'])->middleware('throttle:tenant-login');
    // spec 051, RN-13: entrada única al Panel recién creado de una prueba.
    Route::post('/prueba/entrar', [TenantAuthController::class, 'entrarPrueba'])->middleware('throttle:tenant-login');
    Route::post('/forgot-password', [TenantAuthController::class, 'forgotPassword']);
    Route::post('/reset-password', [TenantAuthController::class, 'resetPassword']);

    // App de conductor (panda_express, spec tenant/013): token de Sanctum, guard propio
    // "conductor-token", separado del guard de sesión "usuario" que usa el resto del panel.
    // `conductor.version` (spec tenant/039, D8) va en el login y en los dos grupos de la app.
    Route::post('/conductor/login', [ConductorAuthController::class, 'login'])
        ->middleware(['conductor.version', 'throttle:tenant-login']);

    Route::middleware(['auth:usuario', 'espectador'])->group(function () {
        Route::post('/logout', [TenantAuthController::class, 'logout']);
        Route::get('/me', [TenantAuthController::class, 'me']);
        Route::middleware('throttle:tenant-usuarios')->post('/cambiar-password', [TenantAuthController::class, 'changePassword']);

        // Autenticación del canal privado de tiempo real (Reverb, spec tenant/018) para el Panel
        // (AdminCliente/Despachador) — separada de la ruta homónima del conductor porque cada una
        // corre bajo un guard distinto ("usuario" por sesión aquí, "conductor-token" allá).
        Route::post('/broadcasting/auth', [BroadcastController::class, 'authenticate']);

        // Registrada antes que GET /conductores/{conductor} (ambas empiezan con /conductores/...)
        // para que "activos" no se interprete como un id de conductor. Va en el grupo de
        // AdminCliente+Despachador (mismo que /pedidos), no en el de AdminCliente exclusivo donde
        // vive el resto de ConductorController.
        // Las dos lecturas que alimentan el `/panel` van en `tenant-panel-lectura` y no en
        // `tenant-usuarios` (spec tenant/027): el bucket de 20/min está pensado para escrituras de
        // CRUD hechas a mano, y una pantalla de operación que se reconstruye sola no cabe ahí.
        Route::middleware(['throttle:tenant-panel-lectura', 'rol.tenant:AdminCliente,Despachador'])
            ->group(function () {
                Route::get('/conductores/activos', [ConductorController::class, 'activos']);
                // spec tenant/047 v1.11, RN-MD-40: la lista del botón 💬 de la barra. Antes que
                // /conductores/{conductor}, por la misma razón que "activos".
                Route::get('/conductores/conversaciones', [ConductorMensajeController::class, 'conversaciones']);
                // spec tenant/047 v1.10, RN-MD-20: la conversación general de la tarjeta del globo.
                Route::get('/conductores/{conductor}/mensajes', [ConductorMensajeController::class, 'index']);
                // Antes que GET /pedidos/{pedido}, o "en-turno" se tomaría por un id.
                Route::get('/pedidos/en-turno', [PedidoController::class, 'enTurno']);
                // spec tenant/047, D-36: el ETA del viaje seleccionado en Viajes tomados, cada minuto.
                Route::get('/pedidos/{pedido}/eta', [PedidoController::class, 'eta']);
                // spec tenant/006 (versión 2026-12-17) y 045, RN-17 bis: "Calcular envío" de la
                // ventana "Nuevo envío". Se repite cada vez que cambia la ruta o el horario, así que va
                // en el bucket de lectura.
                Route::post('/pedidos/calcular', [PedidoController::class, 'calcular']);
                // spec tenant/006 (versión 2026-12-20): las horas de hoy y mañana para programar.
                Route::get('/pedidos/horas-programables', [PedidoController::class, 'horasProgramables']);

                // Bandeja de WhatsApp (spec tenant/031, etapa 7b): se relee sola con cada aviso del
                // socket, igual que el Panel, así que va en el mismo bucket de lectura.
                Route::get('/whatsapp/conversaciones', [WhatsappBandejaController::class, 'index']);
                Route::get('/whatsapp/conversaciones/esperando', [WhatsappBandejaController::class, 'esperando']);

                // spec tenant/037, RN-13 y RN-14: el contador se relee con cada aviso del socket.
                Route::get('/solicitudes-registro/pendientes', [SolicitudRegistroController::class, 'pendientes']);
                Route::get('/solicitudes-registro', [SolicitudRegistroController::class, 'index']);
                Route::get('/whatsapp/conversaciones/{conversacion}', [WhatsappBandejaController::class, 'show']);
                // spec tenant/047, RN-11: se marca cada vez que llega un mensaje a la conversación abierta,
                // así que va en el bucket de lectura aunque escriba.
                Route::post('/whatsapp/conversaciones/{conversacion}/leida', [WhatsappBandejaController::class, 'marcarLeida']);
                // spec 031, RN-97: los archivos del chat, solo con sesión de la flotilla. Las miniaturas se
                // piden al pintar la conversación, así que van en el bucket de lectura.
                Route::get('/whatsapp/archivos/{mensaje}', [WhatsappBandejaController::class, 'archivo']);
            });

        // spec 051, T-05: lectura del Panel, en el bucket de lecturas.
        Route::middleware(['throttle:tenant-panel-lectura', 'rol.tenant:AdminCliente'])
            ->get('/primeros-pasos', [PrimerosPasosController::class, 'show']);

        Route::middleware(['throttle:tenant-usuarios', 'rol.tenant:AdminCliente'])->group(function () {
            Route::get('/usuarios', [UsuarioController::class, 'index']);
            Route::post('/usuarios', [UsuarioController::class, 'store']);
            Route::get('/usuarios/{id}', [UsuarioController::class, 'show']);
            Route::put('/usuarios/{id}', [UsuarioController::class, 'update']);
            Route::delete('/usuarios/{id}', [UsuarioController::class, 'destroy']);

            Route::get('/despachadores/activos', [DespachadorController::class, 'activos']);

            // spec tenant/037: autorizar y rechazar solicitudes, y el código de registro.
            Route::post('/solicitudes-registro/{id}/autorizar', [SolicitudRegistroController::class, 'autorizar'])->whereNumber('id');
            Route::post('/solicitudes-registro/{id}/rechazar', [SolicitudRegistroController::class, 'rechazar'])->whereNumber('id');
            Route::get('/codigo-registro', [CodigoRegistroController::class, 'show']);
            Route::post('/codigo-registro/regenerar', [CodigoRegistroController::class, 'regenerar']);
            Route::get('/despachadores', [DespachadorController::class, 'index']);
            Route::patch('/despachadores/{despachador}/estado', [DespachadorController::class, 'cambiarEstado']);

            Route::get('/conductores/usuarios-disponibles', [ConductorController::class, 'usuariosDisponibles']);
            Route::get('/conductores', [ConductorController::class, 'index']);
            Route::post('/conductores', [ConductorController::class, 'store']);
            Route::get('/conductores/{conductor}', [ConductorController::class, 'show']);
            Route::put('/conductores/{conductor}', [ConductorController::class, 'update']);
            Route::get('/conductores/{conductor}/saldo-viajes', [ConductorController::class, 'saldoViajes']);
            Route::post('/conductores/{conductor}/reenviar-credenciales', [ConductorController::class, 'reenviarCredenciales']);
            Route::delete('/conductores/{conductor}', [ConductorController::class, 'destroy']);
            Route::post('/conductores/{conductor}/vender-viajes', [VentaViajeConductorController::class, 'store']);
            Route::get('/conductores/{conductor}/historial-pagos', [VentaViajeConductorController::class, 'historialConductor']);
            Route::get('/reportes/pagos-conductores', [VentaViajeConductorController::class, 'reportePagos']);

            Route::post('/conductores/{conductor}/saldo', [SaldoConductorController::class, 'store']);
            Route::get('/conductores/{conductor}/saldo', [SaldoConductorController::class, 'historial']);

            // Comisiones de conductores (spec tenant/030).
            Route::get('/comisiones/resumen', [ComisionController::class, 'resumen']);
            Route::get('/conductores/{conductor}/comisiones', [ComisionController::class, 'conductor']);
            Route::post('/conductores/{conductor}/liquidaciones', [ComisionController::class, 'liquidar']);

            // spec tenant/044: promociones de envío gratis, si Moto Panda habilitó la flotilla.
            Route::get('/promociones', [PromocionController::class, 'index']);
            Route::post('/promociones', [PromocionController::class, 'store']);
            Route::get('/promociones/{promocion}', [PromocionController::class, 'show']);
            Route::put('/promociones/{promocion}', [PromocionController::class, 'update']);
            Route::patch('/promociones/{promocion}/estado', [PromocionController::class, 'cambiarEstado']);
            Route::get('/promociones/{promocion}/conductores/{conductor}', [PromocionController::class, 'conductor']);
            Route::post('/promociones/{promocion}/conductores/{conductor}/pagos', [PromocionController::class, 'pagar']);

            Route::post('/clientes', [ClienteController::class, 'store']);
            Route::put('/clientes/{cliente}', [ClienteController::class, 'update']);
            Route::patch('/clientes/{cliente}/estado', [ClienteController::class, 'cambiarEstado']);

            // spec tenant/035, 6.8: teléfonos repetidos. Se registra antes que GET /clientes/{cliente}
            // (grupo de abajo) para que "por-revisar" no se tome por un id.
            Route::get('/clientes/por-revisar', [ConciliacionClienteController::class, 'index']);
            Route::post('/clientes/unificar', [ConciliacionClienteController::class, 'unificar']);

            Route::post('/clientes/{cliente}/direcciones', [DireccionClienteController::class, 'store']);
            Route::put('/clientes/{cliente}/direcciones/{direccion}', [DireccionClienteController::class, 'update']);
            Route::delete('/clientes/{cliente}/direcciones/{direccion}', [DireccionClienteController::class, 'destroy']);

            Route::put('/configuracion', [ConfiguracionController::class, 'update']);
            // spec tenant/034, D2: el modo automático, solo AdminCliente.
            Route::put('/configuracion/modo-automatico', [ConfiguracionController::class, 'modoAutomatico']);
            // spec tenant/035, D17: la app de clientes, solo AdminCliente.
            Route::put('/configuracion/app-clientes', [ConfiguracionController::class, 'appClientes']);
            // spec tenant/031, D30: el aviso por WhatsApp a quien recibe, solo AdminCliente.
            Route::put('/configuracion/avisar-quien-recibe', [ConfiguracionController::class, 'avisarQuienRecibe']);
            // spec tenant/031 v1.10, D33: pasar a texto los audios de WhatsApp, solo AdminCliente.
            Route::put('/configuracion/audios-whatsapp', [ConfiguracionController::class, 'audiosWhatsapp']);
            // spec tenant/048, D-07: el botón "🍔 Enviar comida" del bot, solo AdminCliente.
            Route::put('/configuracion/envio-comida-whatsapp', [ConfiguracionController::class, 'envioComidaWhatsapp']);
            // spec tenant/049, RN-59: el agente de ventas del bot, solo AdminCliente.
            Route::put('/configuracion/agente-ventas-whatsapp', [ConfiguracionController::class, 'agenteVentasWhatsapp']);
            // spec tenant/050 (parte 3b): el agente de logística y su tope diario, solo AdminCliente.
            Route::put('/configuracion/agente-logistica', [ConfiguracionController::class, 'agenteLogistica']);
            Route::put('/configuracion/agente-tope', [ConfiguracionController::class, 'agenteTope']);
            // spec tenant/050 §5.8: los avisos por eventos, su tope y sus tiempos (E5-02, E5-06, E5-07).
            Route::put('/configuracion/agente-eventos', [ConfiguracionController::class, 'agenteEventos']);
            Route::put('/configuracion/agente-eventos-ajustes', [ConfiguracionController::class, 'agenteEventosAjustes']);
            // spec tenant/031 v1.17, RN-176: los teléfonos de prueba del agente.
            Route::put('/configuracion/agente-telefonos-prueba', [ConfiguracionController::class, 'agenteTelefonosPrueba']);
            // spec tenant/035, RN-60 y RN-61: logo y banner de la app de clientes.
            Route::post('/configuracion/app-clientes/logo', [MarcaAppController::class, 'subirLogo']);
            Route::delete('/configuracion/app-clientes/logo', [MarcaAppController::class, 'quitarLogo']);
            Route::post('/configuracion/app-clientes/banner', [MarcaAppController::class, 'subirBanner']);
            Route::delete('/configuracion/app-clientes/banner', [MarcaAppController::class, 'quitarBanner']);
            Route::get('/zonas-cobertura', [ZonaCoberturaController::class, 'index']);
            Route::post('/zonas-cobertura', [ZonaCoberturaController::class, 'store']);
            Route::get('/zonas-cobertura/{zona}', [ZonaCoberturaController::class, 'show']);
            Route::put('/zonas-cobertura/{zona}', [ZonaCoberturaController::class, 'update']);
            Route::patch('/zonas-cobertura/{zona}/estado', [ZonaCoberturaController::class, 'cambiarEstado']);
            Route::delete('/zonas-cobertura/{zona}', [ZonaCoberturaController::class, 'destroy']);
        });

        Route::middleware(['throttle:tenant-usuarios', 'rol.tenant:AdminCliente,Despachador'])->group(function () {
            Route::post('/pedidos', [PedidoController::class, 'store']);
            Route::get('/pedidos', [PedidoController::class, 'index']);
            Route::get('/pedidos/{pedido}', [PedidoController::class, 'show']);
            Route::put('/pedidos/{pedido}', [PedidoController::class, 'update']);
            Route::patch('/pedidos/{pedido}/estado', [PedidoController::class, 'cambiarEstado']);
            Route::get('/pedidos/{pedido}/recorrido', [PedidoController::class, 'recorrido']);
            // spec tenant/047 por la 031 v1.9: las notas del cliente quedan vistas al abrir la ficha.
            Route::post('/pedidos/{pedido}/notas/vistas', [PedidoController::class, 'verNotas']);
            // spec tenant/050 §5.8, E5-05: los avisos del agente por eventos operativos.
            Route::get('/agente-avisos', [AgenteAvisoController::class, 'index']);
            Route::patch('/agente-avisos/{aviso}/atender', [AgenteAvisoController::class, 'atender']);
            // spec tenant/047 v1.1, RN-MD-01: el despachador le escribe al repartidor del envío.
            Route::post('/pedidos/{pedido}/notas', [PedidoController::class, 'escribirNota']);
            // spec tenant/047 v1.10, RN-MD-22 a RN-MD-25: escribirle al repartidor desde su globo.
            Route::post('/conductores/{conductor}/mensajes', [ConductorMensajeController::class, 'store']);
            Route::post('/conductores/{conductor}/mensajes/leidos', [ConductorMensajeController::class, 'leidos']);

            // spec tenant/046: modificar la ruta con autorización del cliente y sus pendientes.
            Route::get('/pedidos/{pedido}/modificaciones', [ModificacionRutaController::class, 'index']);
            Route::post('/pedidos/{pedido}/modificaciones/calcular', [ModificacionRutaController::class, 'calcular']);
            Route::post('/pedidos/{pedido}/modificaciones', [ModificacionRutaController::class, 'store']);
            Route::post('/modificaciones/{uuid}/confirmar-acuerdo', [ModificacionRutaController::class, 'confirmarAcuerdo'])->whereUuid('uuid');
            Route::delete('/modificaciones/{uuid}', [ModificacionRutaController::class, 'destroy'])->whereUuid('uuid');
            Route::get('/cambio-ruta/pendientes', [CambioRutaPendienteController::class, 'index']);
            Route::patch('/cambio-ruta/pendientes/{pendiente}/resolver', [CambioRutaPendienteController::class, 'resolver']);

            Route::get('/clientes', [ClienteController::class, 'index']);
            Route::get('/clientes/{cliente}', [ClienteController::class, 'show']);
            Route::get('/clientes/{cliente}/direcciones', [DireccionClienteController::class, 'index']);
            Route::get('/clientes/{cliente}/direcciones/{direccion}', [DireccionClienteController::class, 'show']);

            Route::get('/configuracion', [ConfiguracionController::class, 'show']);
            Route::get('/automatico/bitacora', [ConfiguracionController::class, 'bitacoraAutomatico']);

            Route::post('/whatsapp/conversaciones/{conversacion}/mensajes', [WhatsappBandejaController::class, 'responder']);
            Route::post('/whatsapp/conversaciones/{conversacion}/devolver-al-bot', [WhatsappBandejaController::class, 'devolverAlBot']);
        });
    });

    // App de clientes (spec tenant/035). Token propio (`cliente-token`), nunca la sesión del Panel.
    Route::prefix('cliente')->group(function () {
        Route::get('/marca', [ClienteMarcaController::class, 'show'])->middleware('throttle:cliente-publico');
        // spec tenant/035 v1.9: las horas de hoy y mañana para programar, con la hora del servidor.
        Route::get('/horas-programables', [ClienteMarcaController::class, 'horasProgramables'])->middleware('throttle:cliente-publico');
        Route::get('/marca/archivos/{archivo}', [ClienteMarcaArchivoController::class, 'show'])
            ->middleware('throttle:cliente-marca')
            ->name('cliente.marca.archivo');
        Route::get('/manifest.webmanifest', [ClienteManifiestoController::class, 'show'])->middleware('throttle:cliente-publico');
        Route::post('/codigo', [ClienteAccesoController::class, 'codigo'])->middleware('throttle:cliente-publico');
        Route::post('/verificar', [ClienteAccesoController::class, 'verificar'])->middleware('throttle:cliente-publico');

        Route::middleware(['auth:cliente-token', 'cliente.app', 'throttle:cliente-app'])->group(function () {
            Route::post('/salir', [ClienteAccesoController::class, 'salir']);
            Route::get('/perfil', [ClientePerfilController::class, 'show']);
            Route::put('/perfil', [ClientePerfilController::class, 'update']);

            // Fase 4: zona, dirección de un punto, cotización y direcciones favoritas.
            Route::post('/zona', [ClienteCotizacionController::class, 'zona']);
            // Cada una cuesta una consulta a Google: límite propio, más bajo (RN-48).
            Route::post('/direccion', [ClienteCotizacionController::class, 'direccion'])->middleware('throttle:cliente-google');
            Route::post('/cotizar', [ClienteCotizacionController::class, 'cotizar'])->middleware('throttle:cliente-google');
            Route::get('/direcciones', [ClienteDireccionController::class, 'index']);
            Route::post('/direcciones', [ClienteDireccionController::class, 'store']);
            Route::put('/direcciones/{direccion}', [ClienteDireccionController::class, 'update'])->whereNumber('direccion');
            Route::delete('/direcciones/{direccion}', [ClienteDireccionController::class, 'destroy'])->whereNumber('direccion');

            // Fase 5: pedidos (creación con llave anti-duplicados, lista, detalle y cancelación).
            Route::get('/pedidos', [ClientePedidoController::class, 'index']);
            Route::post('/pedidos', [ClientePedidoController::class, 'store'])->middleware('throttle:cliente-google');
            Route::get('/pedidos/{pedido}', [ClientePedidoController::class, 'show'])->whereNumber('pedido');
            Route::post('/pedidos/{pedido}/cancelar', [ClientePedidoController::class, 'cancelar'])->whereNumber('pedido');
        });
    });

    // spec tenant/037, RN-10: autorregistro desde la app. Público; el código se vuelve a validar
    // contra la flotilla de la ruta.
    Route::post('/conductor/registro', [ConductorRegistroController::class, 'store'])
        ->middleware('throttle:registro-conductor');
    // spec tenant/037 v1.1, RN-30: con el límite del código, para no servir de buscador de correos.
    Route::post('/conductor/registro/revisar-correo', [ConductorRegistroController::class, 'revisarCorreo'])
        ->middleware('throttle:codigo-flotilla');

    Route::prefix('conductor')->middleware(['conductor.version', 'auth:conductor-token'])->group(function () {
        // Sin `conductor.activo` (spec tenant/037, D5): un pendiente o rechazado también los usa.
        Route::post('/logout', [ConductorAuthController::class, 'logout']);
        Route::get('/me', [ConductorAuthController::class, 'me']);
        Route::get('/solicitud', [ConductorRegistroController::class, 'show']);
    });

    // spec tenant/037, D4 y RN-20: todo lo operativo exige cuenta y perfil activos, en cada petición.
    Route::prefix('conductor')->middleware(['conductor.version', 'auth:conductor-token', 'conductor.activo'])->group(function () {

        Route::post('/estado', [ConductorEstadoController::class, 'actualizar']);
        // spec tenant/028: permiso para mandar la posición al microservicio GPS. `/ubicacion` se
        // conserva como respaldo mientras dura la migración y para cuando el servicio no responde
        // (RN-19).
        Route::post('/gps-token', [ConductorGpsTokenController::class, 'emitir']);
        Route::post('/ubicacion', [ConductorUbicacionController::class, 'actualizar']);
        Route::post('/pedidos/{pedido}/ubicaciones/lote', [ConductorUbicacionController::class, 'lote']);

        Route::get('/pedidos/disponibles', [ConductorPedidoController::class, 'disponibles']);
        Route::get('/pedidos/activo', [ConductorPedidoController::class, 'activo']);
        Route::post('/pedidos/{pedido}/aceptar', [ConductorPedidoController::class, 'aceptar']);
        Route::post('/pedidos/{pedido}/rechazar', [ConductorPedidoController::class, 'rechazar']);
        Route::post('/pedidos/{pedido}/estado', [ConductorPedidoController::class, 'cambiarEstado']);
        Route::post('/pedidos/{pedido}/cancelar', [ConductorPedidoController::class, 'cancelar']);
        Route::post('/pedidos/{pedido}/notificado', [ConductorPedidoController::class, 'notificado']);
        // spec tenant/020, versión 2026-12-18 (b), RN-MD-12: el repartidor contesta a despacho.
        Route::post('/pedidos/{pedido}/notas', [ConductorPedidoController::class, 'responderNota']);
        // spec tenant/020, versión 2026-12-23: la conversación general con despacho, sin envío.
        Route::get('/mensajes', [ConductorMensajeAppController::class, 'index']);
        Route::post('/mensajes', [ConductorMensajeAppController::class, 'store']);
        Route::post('/mensajes/vistos', [ConductorMensajeAppController::class, 'vistos']);

        // spec tenant/041, §11.4: la app pregunta antes de pedir cada ruta del mapa integrado.
        Route::post('/navegacion/solicitudes', [ConductorNavegacionController::class, 'solicitar']);
        Route::patch('/navegacion/solicitudes/{solicitud}', [ConductorNavegacionController::class, 'resultado']);

        Route::get('/saldo-viajes', [ConductorSaldoController::class, 'show']);
        Route::get('/saldo', [ConductorSaldoController::class, 'dinero']);
        Route::get('/movimientos-saldo', [ConductorSaldoController::class, 'movimientos']);
        Route::get('/monedero', [ConductorSaldoController::class, 'monedero']);
        // spec tenant/046, RN-34: "Mis ajustes" por cambios de ruta.
        Route::get('/ajustes-cambio-ruta', [ConductorAjusteCambioRutaController::class, 'index']);

        // Registro del token de push (FCM, spec tenant/018) y endpoint de sincronización al
        // reconectar (RN-02/RN-07): junta pedido activo + pool + saldo en una sola respuesta.
        Route::post('/dispositivo', [ConductorDispositivoController::class, 'registrar']);
        Route::get('/sync', [ConductorSyncController::class, 'show']);

        // Autenticación del canal privado de tiempo real (Reverb, spec tenant/013), scoped al
        // tenant y al guard del conductor — el /broadcasting/auth global (guard "web") no aplica.
        Route::post('/broadcasting/auth', [BroadcastController::class, 'authenticate']);
    });
});

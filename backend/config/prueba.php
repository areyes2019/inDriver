<?php

/**
 * "Quiero una prueba" (spec 051).
 */
return [

    // D-03: el número de WhatsApp que manda los códigos. Hoy el de moto-celaya (56 3919 4419). Es el
    // `phone_number_id` de Meta, tal como está en `whatsapp_numeros`.
    'whatsapp_phone_number_id' => env('PRUEBA_WHATSAPP_PHONE_NUMBER_ID'),

    // D-07: WhatsApp de soporte del dueño, solo dígitos con lada de país. Vacío: no se muestran los
    // enlaces (RN-26 a RN-29).
    'soporte_whatsapp' => env('PRUEBA_SOPORTE_WHATSAPP', '524613581090'),

    // A-21 y D-01: el enlace para instalar la app de repartidores. Por defecto el mismo de los
    // correos de credenciales del conductor; mientras la app siga en prueba cerrada, solo sirve a
    // quien esté en la lista de testers.
    'enlace_app' => env('PRUEBA_ENLACE_APP', env('PANDA_EXPRESS_PLAY_STORE_URL', 'https://play.google.com/store/apps/details?id=com.pandaconnect.delivery')),

    // D-04: con saldo <= 0 no se crean envíos. Se puede apagar por si hiciera falta un respiro en
    // producción; las pruebas automáticas lo apagan salvo las del bloqueo.
    'bloquear_sin_saldo' => (bool) env('BLOQUEAR_SIN_SALDO', true),

    // T-01: Cloudflare Turnstile. Sin clave secreta (desarrollo local) no se verifica.
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret' => env('TURNSTILE_SECRET'),
    ],

    // T-02 y RN-08.
    'codigo' => [
        'vence_minutos' => 10,
        'intentos' => 5,
        'reenviar_segundos' => 60,
        'por_dia' => 3,
    ],

    // RN-15.
    'tope_repartidores' => 10,

    // RN-16.
    'paquete' => 'PRUEBA-100',

    // §11.4 y PD-05: las ciudades que se pueden elegir. Las coordenadas y los límites son los de la
    // mancha urbana; `place_id` es la llave con la que se guarda la ciudad en la flotilla.
    'ciudades' => [
        'celaya' => [
            'nombre' => 'Celaya, Gto., México',
            'place_id' => 'ChIJ5S0_dPdcLIQRUf6yu2sLGLk',
            'lat' => 20.5235,
            'lng' => -100.8157,
            'bounds' => ['north' => 20.5950, 'south' => 20.4600, 'east' => -100.7350, 'west' => -100.8950],
        ],
    ],
];

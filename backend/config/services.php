<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Respaldo de push nativo cuando el socket de Reverb está caído (spec tenant/018). Solo se usa
    // como servicio de envío de mensajes — no implica ninguna base de datos de Firebase, MySQL
    // sigue siendo la única fuente de datos del sistema.
    // Rutas por calles para cotizar envíos. Solo la usa `RutaService`, del lado del servidor: el
    // Panel tiene su propia llave de navegador. Sin ella, la ruta cae a línea recta en vez de
    // romperse.
    // Formulario de contacto de la página pública: a dónde llega el aviso.
    'contacto' => [
        'correo' => env('CONTACTO_CORREO', 'contacto@motopanda.mx'),
    ],

    'google_maps' => [
        'key' => env('GOOGLE_MAPS_API_KEY'),
    ],

    // spec tenant/031. El token de cada número se guarda cifrado en `whatsapp_numeros`.
    'whatsapp' => [
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'graph_version' => env('WHATSAPP_GRAPH_VERSION', 'v23.0'),
    ],

    // spec tenant/031, D5 y RN-33: la IA que lee los pedidos de WhatsApp. El modelo empieza en Haiku
    // y solo sube si no alcanza la precisión acordada.
    'anthropic' => [
        'api_key' => env('ANTHROPIC_API_KEY'),
        'modelo_whatsapp' => env('WHATSAPP_IA_MODELO', 'claude-haiku-5-5'),
        // spec tenant/050, C-02: el agente de logística empieza en Haiku; subir a Sonnet solo con
        // autorización del dueño.
        'modelo_agente' => env('WHATSAPP_AGENTE_MODELO', 'claude-haiku-5-5'),
        'esfuerzo_agente' => env('WHATSAPP_AGENTE_ESFUERZO', 'low'),
    ],

    // spec tenant/031 v1.10, D33: Gemini solo pasa a texto los audios del cliente; la conversación
    // la sigue llevando la IA de arriba. Va en el proyecto de Google Cloud que ya paga Maps y Places.
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'modelo_audio' => env('GEMINI_MODELO_AUDIO', 'gemini-3.5-flash-lite'),
        // RN-145: si tarda más, cuenta como fallo y se pasa a una persona.
        'timeout' => (int) env('GEMINI_TIMEOUT', 20),
    ],

    'fcm' => [
        'project_id' => env('FIREBASE_PROJECT_ID'),
        'credentials_path' => env('FIREBASE_CREDENTIALS_PATH'),
    ],

    // spec tenant/034, RN-28: el vigilante externo que avisa si el servidor deja de latir. Vacío,
    // no se manda nada.
    'latido' => [
        'url' => env('LATIDO_URL'),
    ],

    // spec tenant/036, D6: la ficha de Google Play de panda_express, para el correo de bienvenida
    // del conductor. Vacía mientras la ficha no esté publicada: el correo sale sin botón.
    'panda_express' => [
        'play_store_url' => env('PANDA_EXPRESS_PLAY_STORE_URL'),
    ],

    // spec tenant/037 v1.1, D16: la licencia del conductor está suspendida "por ahora". Apagado,
    // ningún formulario la exige y el Panel la muestra deshabilitada; encendido, se vuelve a pedir.
    'conductores' => [
        'pedir_licencia' => (bool) env('CONDUCTORES_PEDIR_LICENCIA', false),
    ],

];

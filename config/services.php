<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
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

    'brevo' => [
        'key' => env('BREVO_API_KEY'),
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

    // Inicio de sesión con Google (app móvil). Es el "Web client ID" de Google Cloud:
    // el mismo valor que VITE_GOOGLE_CLIENT_ID en localservice-movil.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
    ],

    // Verificación de proveedores con el agente de IA (Gemini), aún no conectado.
    // Con puntuación >= umbral_aprobacion se aprobará sola; por debajo de umbral_revision se
    // rechazará la lectura y entre ambos irá al administrador.
    'verificacion' => [
        'umbral_aprobacion' => (float) env('VERIFICACION_UMBRAL_APROBACION', 85),
        'umbral_revision' => (float) env('VERIFICACION_UMBRAL_REVISION', 50),
        // apagado = sin IA (como antes) · sombra = la IA evalúa y el administrador decide todo ·
        // automatico = la IA decide (los rechazos solo si VERIFICACION_RECHAZO_AUTOMATICO=true)
        'modo' => env('VERIFICACION_MODO', 'sombra'),
        'rechazo_automatico' => (bool) env('VERIFICACION_RECHAZO_AUTOMATICO', false),
    ],

    // Gemini (agente de verificación). Las llamadas rotan entre las claves configuradas y, si una
    // se queda sin cuota o falla, se reintenta con la siguiente. Ver App\Services\VerificacionIA\ClienteGemini.
    'gemini' => [
        'claves' => array_values(array_unique(array_filter(array_map('trim', [
            env('GEMINI_API_KEY'),
            env('GEMINI_API_KEY_2'),
            ...explode(',', (string) env('GEMINI_API_KEYS', '')),
        ])))),
        'modelo' => env('GEMINI_MODELO') ?: 'gemini-3.8-flash',
        // Si el principal está saturado o retirado, se usan estos en orden (separados por comas)
        'respaldos' => array_values(array_filter(array_map('trim', explode(',', (string) env('GEMINI_MODELOS_RESPALDO', 'gemini-3.5-flash'))))),
        'timeout' => (int) env('GEMINI_TIMEOUT', 60),
    ],

    // Ruta del proveedor hasta el cliente (openrouteservice, de HeiGIT). Clave gratuita: https://account.heigit.org
    'openrouteservice' => [
        'clave' => env('OPENROUTESERVICE_API_KEY'),
        'url' => env('OPENROUTESERVICE_URL') ?: 'https://api.heigit.org/openrouteservice',
    ],

    // Notificaciones push (Firebase Cloud Messaging). Ver App\Services\PushFirebase.
    'firebase' => [
        'credentials_json' => env('FIREBASE_CREDENTIALS_JSON'),
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

];

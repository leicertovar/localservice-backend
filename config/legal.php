<?php

/*
 * Términos y Condiciones y Política de Tratamiento de Datos Personales (Ley 1581 de 2012).
 * Los textos están en resources/legal/*.md. Al cambiar un documento de forma sustancial, sube su
 * versión: a los usuarios que aceptaron la anterior se les pide aceptar la nueva al entrar.
 */
return [
    'versiones' => [
        'terminos' => env('LEGAL_VERSION_TERMINOS', '2026-12-07'),
        'privacidad' => env('LEGAL_VERSION_PRIVACIDAD', '2026-12-07'),
    ],

    // Responsable del tratamiento (art. 13, Decreto 1377 de 2013). Completar en .env antes de publicar.
    'responsable' => env('LEGAL_RESPONSABLE', 'LocalService'),
    'nit' => env('LEGAL_NIT'),
    'domicilio' => env('LEGAL_DOMICILIO', 'Buenaventura, Valle del Cauca, Colombia'),
    'correo' => env('LEGAL_CORREO', env('MAIL_FROM_ADDRESS')),
    'telefono' => env('LEGAL_TELEFONO'),
];

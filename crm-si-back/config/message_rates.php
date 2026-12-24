<?php

/*
| Tarifas de referencia de WhatsApp (US$ por mensaje de plantilla entregado),
| por país del destinatario y categoría. Son valores aproximados de la tabla
| de precios por mensaje de Meta (julio 2025) y sólo sirven para ESTIMAR:
| cada workspace los corrige en Ajustes › Tarifas de mensajes con la tabla
| vigente de su cuenta. "*" = resto de los países.
|
| Marketing y autenticación se cobran siempre; utility sólo fuera de la ventana
| de 24 h; los mensajes de servicio (dentro de la ventana) no se cobran.
*/

return [
    'categories' => ['marketing', 'utility', 'authentication'],

    'defaults' => [
        // Argentina: tarifa real que cobra Meta (marketing y utility, confirmadas por Luigi el 22.12.26; sin cambios desde que se usa).
        'AR' => ['marketing' => 0.0650, 'utility' => 0.0240, 'authentication' => 0.0260],
        'BR' => ['marketing' => 0.0625, 'utility' => 0.0068, 'authentication' => 0.0068],
        'CL' => ['marketing' => 0.0889, 'utility' => 0.0200, 'authentication' => 0.0200],
        'CO' => ['marketing' => 0.0125, 'utility' => 0.0008, 'authentication' => 0.0008],
        'MX' => ['marketing' => 0.0305, 'utility' => 0.0085, 'authentication' => 0.0085],
        'PE' => ['marketing' => 0.0703, 'utility' => 0.0200, 'authentication' => 0.0200],
        'UY' => ['marketing' => 0.0740, 'utility' => 0.0113, 'authentication' => 0.0113],
        'ES' => ['marketing' => 0.0615, 'utility' => 0.0200, 'authentication' => 0.0200],
        'US' => ['marketing' => 0.0250, 'utility' => 0.0040, 'authentication' => 0.0135],
        '*' => ['marketing' => 0.0604, 'utility' => 0.0077, 'authentication' => 0.0077],
    ],
];

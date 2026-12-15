<?php

namespace App\Services\ZonaProp;

use RuntimeException;

/**
 * Error del sync de ZonaProp con un mensaje listo para mostrarle al tenant.
 * retryable: falla pasajera (5xx, rate limit) que el job puede reintentar.
 *
 * Los mensajes son para inmobiliarias con usuarios no técnicos: sin detalles
 * internos (Apify, corridas, códigos).
 */
class ZonaPropSyncException extends RuntimeException
{
    public const NOT_FOUND = 'No encontramos propiedades en esa dirección. Revisá que sea la página de tu inmobiliaria.';

    public const UNREACHABLE = 'No pudimos conectarnos con ZonaProp. Probá de nuevo en un rato.';

    public const EXPIRED = 'La búsqueda venció. Buscá tus propiedades de nuevo.';

    public const UNAVAILABLE = 'Esta función no está disponible por el momento.';

    public function __construct(string $message, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}

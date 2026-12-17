<?php

namespace App\Services\Shipping;

/**
 * Destino de una cotización: código postal normalizado y provincia en el
 * formato de la tienda (código si la tienda define provincias, texto si no).
 */
final class ShippingDestination
{
    public function __construct(
        public readonly string $country,
        public readonly string $postalCode,
        public readonly string $state,
        public readonly string $stateName,
        public readonly string $city,
    ) {}

    /**
     * Código postal sin espacios y en mayúsculas. En Argentina el CPA
     * (C1425ABC) se reduce a los 4 dígitos que usan las tarifas.
     */
    public static function normalizePostalCode(string $country, string $postalCode): string
    {
        $postalCode = strtoupper((string) preg_replace('/\s+/', '', $postalCode));

        if (strtoupper($country) === 'AR' && preg_match('/^[A-Z]?(\d{4})[A-Z]{0,3}$/', $postalCode, $match)) {
            return $match[1];
        }

        return $postalCode;
    }
}

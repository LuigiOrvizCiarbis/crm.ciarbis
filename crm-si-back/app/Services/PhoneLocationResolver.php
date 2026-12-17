<?php

namespace App\Services;

use libphonenumber\geocoding\PhoneNumberOfflineGeocoder;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberUtil;

/**
 * Deduce de dónde es un teléfono por su código de país y su característica
 * (p. ej. 549223… → "Mar del Plata, Buenos Aires, Argentina"). Los datos son
 * los de libphonenumber de Google: se actualizan con la dependencia.
 *
 * Es la zona donde se dio de alta la línea, no dónde está hoy la persona: un
 * móvil conserva su característica aunque el titular se mude.
 */
class PhoneLocationResolver
{
    private const LOCALE = 'es';

    /** Región que no es la de ningún número: así el geocoder devuelve el nombre del país. */
    private const UNKNOWN_REGION = 'ZZ';

    private readonly PhoneNumberUtil $phoneUtil;

    private readonly PhoneNumberOfflineGeocoder $geocoder;

    public function __construct()
    {
        $this->phoneUtil = PhoneNumberUtil::getInstance();
        $this->geocoder = PhoneNumberOfflineGeocoder::getInstance();
    }

    /**
     * Ciudad, provincia y país si la característica los identifica; solo el
     * país si no; null si el número no es válido. Espera el número en formato
     * internacional, como lo guarda WhatsApp (con o sin "+" y separadores).
     */
    public function locate(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if ($digits === '') {
            return null;
        }

        try {
            $number = $this->phoneUtil->parse('+'.$digits);
        } catch (NumberParseException) {
            return null;
        }
        if (! $this->phoneUtil->isValidNumber($number)) {
            return null;
        }

        $area = $this->geocoder->getDescriptionForNumber($number, self::LOCALE);
        $country = $this->geocoder->getDescriptionForNumber($number, self::LOCALE, self::UNKNOWN_REGION);
        $location = implode(', ', array_unique(array_filter([$area, $country])));

        return $location === '' ? null : $location;
    }
}

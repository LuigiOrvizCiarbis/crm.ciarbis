<?php

namespace Tests\Feature;

use App\Services\PhoneLocationResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhoneLocationResolverTest extends TestCase
{
    #[DataProvider('locatedNumbers')]
    public function test_locates_the_number_by_its_area_code(string $phone, string $location): void
    {
        $this->assertSame($location, (new PhoneLocationResolver)->locate($phone));
    }

    /** @return array<string, array{string, string}> */
    public static function locatedNumbers(): array
    {
        return [
            // Móviles argentinos como los manda WhatsApp: 54 + 9 + característica + número.
            'AMBA 11' => ['5491123456789', 'Buenos Aires, Argentina'],
            'Mar del Plata 223' => ['5492235550101', 'Mar del Plata, Buenos Aires, Argentina'],
            'Córdoba 351' => ['5493515551234', 'Córdoba, Córdoba, Argentina'],
            'Bahía Blanca 291' => ['5492914551234', 'Bahía Blanca, Buenos Aires, Argentina'],
            'característica de 4 dígitos: Lincoln 2355' => ['5492355551234', 'Lincoln, Buenos Aires, Argentina'],
            'fijo sin el 9' => ['542234951234', 'Mar del Plata, Buenos Aires, Argentina'],
            'con + y separadores' => ['+54 9 351 555-1234', 'Córdoba, Córdoba, Argentina'],
            // Fuera de Argentina: algunos países solo dan el país.
            'Uruguay' => ['59899123456', 'Uruguay'],
            'España' => ['34612345678', 'España'],
            'Estados Unidos' => ['14155551234', 'San Francisco, CA, Estados Unidos'],
        ];
    }

    #[DataProvider('unlocatableNumbers')]
    public function test_returns_null_without_a_valid_number(?string $phone): void
    {
        $this->assertNull((new PhoneLocationResolver)->locate($phone));
    }

    /** @return array<string, array{?string}> */
    public static function unlocatableNumbers(): array
    {
        return [
            'sin teléfono (Instagram, Messenger)' => [null],
            'vacío' => [''],
            'característica inexistente' => ['5491555512345'],
            'demasiado corto' => ['5491'],
        ];
    }
}

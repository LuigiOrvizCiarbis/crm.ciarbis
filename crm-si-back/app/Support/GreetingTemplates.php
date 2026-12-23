<?php

namespace App\Support;

use Carbon\CarbonInterface;

/**
 * Plantillas de saludo que el CRM manda solo cuando un vendedor escribe a un
 * cliente de WhatsApp fuera de las 24 h. Hay una por turno (mañana, tarde,
 * noche) y una general que sirve de respaldo a cualquier hora.
 *
 * Se dan de alta por cuenta de WhatsApp (WABA) desde el aviso del chat
 * (owner/admin) con categoría UTILITY: retoman una consulta que el cliente
 * inició. Si Meta las recategoriza a MARKETING igual quedan aprobadas y el CRM
 * guarda la categoría que devuelve Meta.
 *
 * Usan la variable nombrada {{nombre}}; si el contacto no tiene nombre va
 * "de nuevo" ("Hola de nuevo, buenas tardes 👋").
 */
final class GreetingTemplates
{
    public const LANGUAGE = 'es_AR';

    public const CATEGORY = 'UTILITY';

    public const TURN_MORNING = 'manana';

    public const TURN_AFTERNOON = 'tarde';

    public const TURN_NIGHT = 'noche';

    public const GENERAL = 'general';

    public const NAME_FALLBACK = 'de nuevo';

    /** @var array<string, array{name: string, label: string, body: string}> */
    public const DEFINITIONS = [
        self::TURN_MORNING => [
            'name' => 'bims_saludo_manana',
            'label' => 'Saludo de la mañana',
            'body' => 'Hola {{nombre}}, buenos días 👋 ¿Seguimos con tu consulta?',
        ],
        self::TURN_AFTERNOON => [
            'name' => 'bims_saludo_tarde',
            'label' => 'Saludo de la tarde',
            'body' => 'Hola {{nombre}}, buenas tardes 👋 ¿Seguimos con tu consulta?',
        ],
        self::TURN_NIGHT => [
            'name' => 'bims_saludo_noche',
            'label' => 'Saludo de la noche',
            'body' => 'Hola {{nombre}}, buenas noches 👋 ¿Seguimos con tu consulta?',
        ],
        self::GENERAL => [
            'name' => 'bims_saludo',
            'label' => 'Saludo general',
            'body' => 'Hola {{nombre}} 👋 ¿Seguimos con tu consulta?',
        ],
    ];

    /** Mañana de 5 a 12, tarde de 12 a 20, noche de 20 a 5 (hora local del tenant). */
    public static function turnFor(CarbonInterface $localTime): string
    {
        $hour = (int) $localTime->format('G');

        return match (true) {
            $hour >= 5 && $hour < 12 => self::TURN_MORNING,
            $hour >= 12 && $hour < 20 => self::TURN_AFTERNOON,
            default => self::TURN_NIGHT,
        };
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_values(array_map(fn (array $definition) => $definition['name'], self::DEFINITIONS));
    }

    public static function isGreeting(string $name): bool
    {
        return in_array($name, self::names(), true);
    }

    public static function labelFor(string $name): ?string
    {
        foreach (self::DEFINITIONS as $definition) {
            if ($definition['name'] === $name) {
                return $definition['label'];
            }
        }

        return null;
    }

    /**
     * Componentes para crear la plantilla en Meta (parameter_format named).
     *
     * @return list<array<string, mixed>>
     */
    public static function components(string $key): array
    {
        return [[
            'type' => 'BODY',
            'text' => self::DEFINITIONS[$key]['body'],
            'example' => ['body_text_named_params' => [['param_name' => 'nombre', 'example' => 'Marta']]],
        ]];
    }

    /** Nombre de pila del contacto, o "de nuevo" si no hay. */
    public static function firstName(?string $name): string
    {
        $first = trim((string) preg_split('/\s+/u', trim((string) $name))[0]);

        return $first !== '' && ! preg_match('/^\+?\d[\d\s-]*$/', $first) ? $first : self::NAME_FALLBACK;
    }
}

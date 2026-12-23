<?php

namespace App\Support;

use App\Enums\ContactFieldType;
use App\Models\ContactField;
use Illuminate\Validation\ValidationException;

/**
 * Opciones de fábrica de un campo fijo de opciones (hoy Tipo de cliente).
 *
 * - Las de fábrica no se borran ni se renombran: se desactivan
 *   (options.disabled_choices). Una opción desactivada no se ofrece al cargar
 *   un contacto, pero los contactos que ya la tienen la conservan.
 * - Las que suma el tenant se renombran y se borran como en cualquier campo.
 * - Se comparan sin distinguir mayúsculas ni espacios de los bordes: si el
 *   tenant ya tenía "Consumidor Final", esa cuenta como la de fábrica.
 */
class FixedFieldChoices
{
    public static function key(string $choice): string
    {
        return mb_strtolower(trim($choice));
    }

    /**
     * Opciones de fábrica del campo fijo con esa clave (vacío si no tiene).
     *
     * @return list<string>
     */
    public static function factoryFor(string $key): array
    {
        foreach (ContactFieldRegistry::fixed() as $definition) {
            if ($definition['key'] === $key) {
                return array_values((array) ($definition['options']['choices'] ?? []));
            }
        }

        return [];
    }

    public static function appliesTo(ContactField $field): bool
    {
        return (bool) $field->is_system
            && in_array($field->type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true)
            && self::factoryFor($field->key) !== [];
    }

    /**
     * De `$choices`, las de fábrica que faltan (con el texto de fábrica).
     *
     * @param  list<string>  $choices
     * @param  list<string>  $factory
     * @return list<string>
     */
    public static function missing(array $choices, array $factory): array
    {
        $present = array_map(fn ($choice) => self::key((string) $choice), $choices);

        return array_values(array_filter($factory, fn (string $choice) => ! in_array(self::key($choice), $present, true)));
    }

    /**
     * Opciones del campo que cuentan como de fábrica, con el texto que tienen
     * en el campo (pueden diferir en mayúsculas de las de fábrica).
     *
     * @return list<string>
     */
    public static function locked(ContactField $field): array
    {
        if (! self::appliesTo($field)) {
            return [];
        }

        $factory = array_map(fn (string $choice) => self::key($choice), self::factoryFor($field->key));

        return array_values(array_filter(
            (array) ($field->options['choices'] ?? []),
            fn ($choice) => in_array(self::key((string) $choice), $factory, true),
        ));
    }

    /**
     * Valida y completa las opciones pedidas para un campo fijo con opciones de
     * fábrica: ninguna de fábrica puede faltar ni cambiar de nombre, y solo
     * esas se desactivan. Lo que no venga en el pedido (selector, opciones
     * desactivadas) se conserva.
     *
     * @param  array<string, mixed>  $requested
     * @return array<string, mixed>
     */
    public static function normalizeUpdate(ContactField $field, array $requested): array
    {
        $current = $field->options ?? [];
        $options = [...$current, ...$requested];
        $locked = self::locked($field);
        $choices = array_map('strval', (array) ($options['choices'] ?? []));

        $removed = array_values(array_filter($locked, fn (string $choice) => ! in_array($choice, $choices, true)));
        if ($removed !== []) {
            throw ValidationException::withMessages([
                'options.choices' => 'Las opciones de fábrica no se pueden borrar ni renombrar; se pueden desactivar: '.implode(', ', $removed).'.',
            ]);
        }

        $options['disabled_choices'] = array_values(array_filter(
            array_unique(array_map('strval', (array) ($options['disabled_choices'] ?? []))),
            fn (string $choice) => in_array($choice, $locked, true),
        ));

        return $options;
    }

    /**
     * Opciones que se ofrecen al cargar un contacto (sin las desactivadas).
     *
     * @return list<string>
     */
    public static function active(ContactField $field): array
    {
        $disabled = (array) ($field->options['disabled_choices'] ?? []);

        return array_values(array_filter(
            (array) ($field->options['choices'] ?? []),
            fn ($choice) => ! in_array($choice, $disabled, true),
        ));
    }
}

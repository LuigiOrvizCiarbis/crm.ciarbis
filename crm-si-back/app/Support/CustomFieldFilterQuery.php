<?php

namespace App\Support;

use App\Enums\ContactFieldType;
use App\Models\ContactField;
use App\Models\ProductField;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Filtros de listado sobre `custom_data`, uno por operador:
 * - `custom[key]`: igualdad (en Boolean, "false" incluye a quien no lo cargó).
 * - `custom_any[key][]`: Select es alguno de / Multi-select contiene alguno de.
 * - `custom_contains[key]`: Text, Email, URL y Teléfono contienen el texto.
 * - `custom_range[key][from|to]`: Date, Number y Currency dentro del rango.
 * - `custom_empty[key]=1`: el campo está sin dato (cualquier tipo).
 *
 * Cada key se valida contra los campos que recibe y cada operador solo aplica
 * a los tipos que lo admiten: lo que no encaja se descarta en vez de fallar,
 * igual que el resto de los filtros de un listado. El modelo consultado tiene
 * que usar FiltersByCustomData.
 */
class CustomFieldFilterQuery
{
    public const PARAMS = ['custom', 'custom_any', 'custom_contains', 'custom_range', 'custom_empty'];

    private const TEXT_TYPES = [ContactFieldType::Text, ContactFieldType::Email, ContactFieldType::Url, ContactFieldType::Phone];

    private const RANGE_TYPES = [ContactFieldType::Date, ContactFieldType::Number, ContactFieldType::Currency];

    /**
     * @param  Closure(): Collection<int, ContactField|ProductField>  $fields  campos filtrables; se cargan solo si hay filtros
     */
    public static function apply(Builder $query, Request $request, Closure $fields): void
    {
        $filters = array_filter(
            array_map(fn (string $param) => $request->query($param), array_combine(self::PARAMS, self::PARAMS)),
            fn ($values) => is_array($values) && $values !== [],
        );
        if ($filters === []) {
            return;
        }

        $fieldsByKey = $fields()->keyBy('key');

        foreach ($filters as $param => $values) {
            foreach ($values as $key => $value) {
                $field = is_string($key) ? $fieldsByKey->get($key) : null;
                if ($field === null) {
                    continue;
                }

                match ($param) {
                    'custom' => self::applyEquals($query, $field, $value),
                    'custom_any' => self::applyAny($query, $field, $value),
                    'custom_contains' => self::applyContains($query, $field, $value),
                    'custom_range' => self::applyRange($query, $field, $value),
                    'custom_empty' => self::applyEmpty($query, $field, $value),
                };
            }
        }
    }

    /**
     * Extremos de un rango numérico (`[from, to]`), descartando lo que no es un
     * número: sirve también para columnas nativas como el precio.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public static function numericBounds(mixed $range): array
    {
        if (! is_array($range)) {
            return [null, null];
        }

        $bound = fn (string $name) => isset($range[$name]) && is_numeric($range[$name]) ? (string) $range[$name] : null;

        return [$bound('from'), $bound('to')];
    }

    public static function isTruthyFlag(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    private static function applyEquals(Builder $query, ContactField|ProductField $field, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if ($field->type !== ContactFieldType::Boolean) {
            $query->whereCustomField($field->key, $value);

            return;
        }

        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($boolean !== null) {
            $query->whereCustomBoolean($field->key, $boolean);
        }
    }

    private static function applyAny(Builder $query, ContactField|ProductField $field, mixed $value): void
    {
        if (! in_array($field->type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true)) {
            return;
        }

        $choices = array_values(array_filter(
            is_array($value) ? $value : [$value],
            fn ($choice) => is_string($choice) && $choice !== '',
        ));
        if ($choices === []) {
            return;
        }

        $query->whereCustomFieldAny($field->key, $field->type, $choices);
    }

    private static function applyContains(Builder $query, ContactField|ProductField $field, mixed $value): void
    {
        if (! in_array($field->type, self::TEXT_TYPES, true) || ! is_string($value) || trim($value) === '') {
            return;
        }

        $query->whereLike("custom_data->{$field->key}", '%'.trim($value).'%', caseSensitive: false);
    }

    private static function applyRange(Builder $query, ContactField|ProductField $field, mixed $range): void
    {
        if (! is_array($range) || ! in_array($field->type, self::RANGE_TYPES, true)) {
            return;
        }

        if ($field->type === ContactFieldType::Date) {
            $bound = fn (string $name) => isset($range[$name]) && is_string($range[$name]) && $range[$name] !== '' ? $range[$name] : null;
            [$from, $to] = [$bound('from'), $bound('to')];
        } else {
            [$from, $to] = self::numericBounds($range);
        }

        $query->whereCustomFieldRange($field->key, $field->type, $from, $to);
    }

    private static function applyEmpty(Builder $query, ContactField|ProductField $field, mixed $value): void
    {
        if (self::isTruthyFlag($value)) {
            $query->whereCustomFieldEmpty($field->key);
        }
    }
}

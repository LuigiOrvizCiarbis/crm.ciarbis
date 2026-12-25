<?php

namespace App\Models\Concerns;

use App\Enums\ContactFieldType;
use Illuminate\Database\Eloquent\Builder;

/**
 * Filtros sobre la columna JSON `custom_data`, compartidos por los modelos con
 * campos custom (contactos y productos). El SQL corre igual en el SQLite de los
 * tests y el Postgres de producción.
 */
trait FiltersByCustomData
{
    public function scopeWhereCustomField(Builder $query, string $key, mixed $value): Builder
    {
        if (is_array($value)) {
            return $query->whereJsonContains("custom_data->{$key}", $value);
        }

        if ($value === null) {
            return $query->whereRaw('custom_data ->> ? IS NULL', [$key]);
        }

        $stringValue = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;

        return $query->whereRaw('custom_data ->> ? = ?', [$key, $stringValue]);
    }

    /**
     * Select: el valor es alguno de `$choices`. Multi-select: la lista guardada
     * contiene al menos uno de `$choices`.
     *
     * @param  list<string>  $choices
     */
    public function scopeWhereCustomFieldAny(Builder $query, string $key, ContactFieldType $type, array $choices): Builder
    {
        if ($type === ContactFieldType::MultiSelect) {
            return $query->where(function (Builder $any) use ($key, $choices) {
                foreach ($choices as $choice) {
                    $any->orWhereJsonContains("custom_data->{$key}", [$choice]);
                }
            });
        }

        $placeholders = implode(', ', array_fill(0, count($choices), '?'));

        return $query->whereRaw("custom_data ->> ? IN ({$placeholders})", [$key, ...$choices]);
    }

    /**
     * `false` incluye a los registros que nunca cargaron el campo: en la ficha
     * se ven igual que un "No", y filtrar por "No" sin ellos los escondería.
     * ->> devuelve 'true' en Postgres y 1 en SQLite; comparar contra el texto
     * cubre los dos motores.
     */
    public function scopeWhereCustomBoolean(Builder $query, string $key, bool $value): Builder
    {
        if ($value) {
            return $query->whereRaw("CAST(custom_data ->> ? AS TEXT) IN ('true', '1')", [$key]);
        }

        return $query->whereRaw(
            "(custom_data ->> ? IS NULL OR CAST(custom_data ->> ? AS TEXT) NOT IN ('true', '1'))",
            [$key, $key]
        );
    }

    /**
     * Filtra por un campo custom de tipo Date, Number o Currency dentro de un
     * rango inclusivo. `$type` decide el cast: los campos Date se comparan como
     * texto ISO (ya normalizados en escritura); los Number y Currency se
     * castean porque se guardan como número real en el JSON y comparar como
     * texto ordenaría "9" > "10".
     */
    public function scopeWhereCustomFieldRange(Builder $query, string $key, ContactFieldType $type, ?string $from, ?string $to): Builder
    {
        if ($from === null && $to === null) {
            return $query;
        }

        if (in_array($type, [ContactFieldType::Number, ContactFieldType::Currency], true)) {
            // CAST(x AS REAL) es portable entre SQLite y Postgres (::numeric
            // es solo Postgres). Postgres explota con un valor no numérico
            // ("N/A" cargado a mano), así que se excluye antes del cast;
            // SQLite castea a 0 en silencio y no hace falta.
            if ($query->getConnection()->getDriverName() === 'pgsql') {
                $query->whereRaw("custom_data ->> ? ~ '^-?[0-9]+(\\.[0-9]+)?$'", [$key]);
            }
            $column = 'CAST(custom_data ->> ? AS REAL)';
        } else {
            $column = 'custom_data ->> ?';
        }

        if ($from !== null) {
            $query->whereRaw("{$column} >= ?", [$key, $from]);
        }
        if ($to !== null) {
            $query->whereRaw("{$column} <= ?", [$key, $to]);
        }

        return $query;
    }

    /**
     * "Sin dato": la clave no existe, es null, texto vacío o una lista vacía.
     * Es lo mismo que la ficha muestra como "—". Un booleano `false` o un 0
     * son datos cargados y no entran.
     */
    public function scopeWhereCustomFieldEmpty(Builder $query, string $key): Builder
    {
        return $query->whereRaw(
            "(custom_data ->> ? IS NULL OR CAST(custom_data ->> ? AS TEXT) IN ('', '[]'))",
            [$key, $key]
        );
    }
}

<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Cumpleaños de contactos: el campo fijo `cumpleanos` (ContactFieldRegistry)
 * vive en custom_data como texto. El selector de fecha lo guarda AAAA-MM-DD;
 * las importaciones viejas pueden traer DD/MM/AAAA. Se compara sólo mes y día.
 */
final class Birthdays
{
    public const KEY = 'cumpleanos';

    private const VALUE = "(custom_data ->> 'cumpleanos')";

    /**
     * Contactos que cumplen años en alguno de los días dados.
     *
     * @param  iterable<CarbonImmutable>  $days
     */
    public static function onDays(Builder $query, iterable $days): Builder
    {
        $iso = [];
        $local = [];
        foreach ($days as $day) {
            $iso[] = $day->format('m-d');
            $local[] = $day->format('d/m');
            // Los del 29/2 festejan el 28 en años no bisiestos.
            if ($day->month === 2 && $day->day === 28 && ! $day->isLeapYear()) {
                $iso[] = '02-29';
                $local[] = '29/02';
            }
        }

        $value = self::VALUE;
        $isoIn = implode(',', array_fill(0, count($iso), '?'));
        $localIn = implode(',', array_fill(0, count($local), '?'));

        return $query->where(fn (Builder $q) => $q
            ->whereRaw("(SUBSTR({$value}, 5, 1) = '-' AND SUBSTR({$value}, 6, 5) IN ({$isoIn}))", $iso)
            ->orWhereRaw("(SUBSTR({$value}, 3, 1) = '/' AND SUBSTR({$value}, 1, 5) IN ({$localIn}))", $local));
    }

    /** Próximo cumpleaños (hoy incluido) a partir del valor guardado, o null si no se entiende. */
    public static function next(?string $stored, CarbonImmutable $today): ?CarbonImmutable
    {
        $stored = trim((string) $stored);
        if (preg_match('/^\d{4}-(\d{2})-(\d{2})/', $stored, $m)) {
            [$month, $day] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(\d{2})\/(\d{2})/', $stored, $m)) {
            [$day, $month] = [(int) $m[1], (int) $m[2]];
        } else {
            return null;
        }
        if (! checkdate($month, $day, 2000)) {
            return null;
        }

        $year = $today->year;
        // 29/2 en año no bisiesto: se festeja el 28.
        $make = fn (int $y) => CarbonImmutable::create($y, $month, checkdate($month, $day, $y) ? $day : 28, 0, 0, 0, $today->getTimezone());
        $candidate = $make($year);

        return $candidate->lt($today->startOfDay()) ? $make($year + 1) : $candidate;
    }

    /** Años que cumple, si el valor guardado trae el año. */
    public static function age(?string $stored, CarbonImmutable $on): ?int
    {
        $stored = trim((string) $stored);
        if (preg_match('/^(\d{4})-\d{2}-\d{2}/', $stored, $m) || preg_match('/^\d{2}\/\d{2}\/(\d{4})/', $stored, $m)) {
            $age = $on->year - (int) $m[1];

            return $age > 0 && $age < 130 ? $age : null;
        }

        return null;
    }
}

<?php

namespace Database\Seeders\Staging;

/**
 * Asigna horarios realistas a un guion y lo ubica en los últimos 60 días.
 *
 * Primero arma tiempos relativos (segundos desde la medianoche de un "día 0")
 * respetando horarios humanos: el cliente escribe de 8 a 24, el vendedor
 * contesta de 9 a 20. Después corre todo por días enteros (así se conserva la
 * hora del día) para que el último mensaje caiga `lastDaysAgo` días atrás.
 */
final class Timeline
{
    private const DAY = 86400;

    public const WINDOW_DAYS = 59;

    /**
     * @param  list<array<string, mixed>>  $turns
     * @return list<array<string, mixed>> turnos con 'at' (timestamp unix), los que no entran se descartan
     */
    public static function place(array $turns, int $lastDaysAgo, int $now): array
    {
        if ($turns === []) {
            return [];
        }

        $times = self::relativeTimes($turns);

        // Más de 59 días de historia: se descartan los turnos más viejos.
        $last = end($times);
        $from = 0;
        while ($last - $times[$from] > self::WINDOW_DAYS * self::DAY) {
            $from++;
        }
        $turns = array_slice($turns, $from);
        $times = array_slice($times, $from);
        $firstDay = intdiv($times[0], self::DAY);
        $lastDay = intdiv($last, self::DAY);
        $spanDays = $lastDay - $firstDay;
        $lastDaysAgo = max(0, min($lastDaysAgo, self::WINDOW_DAYS - $spanDays));

        $today = strtotime('today', $now);
        $dayZero = $today - ($lastDay + $lastDaysAgo) * self::DAY;
        // Si el último mensaje quedaría en el futuro, se corre un día más atrás.
        while ($dayZero + $last > $now - 120 && ($lastDay + $lastDaysAgo) - $firstDay < self::WINDOW_DAYS) {
            $lastDaysAgo++;
            $dayZero -= self::DAY;
        }

        $placed = [];
        foreach ($turns as $i => $turn) {
            $at = $dayZero + $times[$i];
            if ($at > $now - 60) {
                break;
            }
            $turn['at'] = $at;
            $placed[] = $turn;
        }

        return $placed;
    }

    /** @return list<int> */
    private static function relativeTimes(array $turns): array
    {
        $times = [];
        $t = 0;
        $prevDir = null;
        foreach ($turns as $i => $turn) {
            $dir = $turn['dir'];
            $gap = $i === 0 ? 'start' : $turn['gap'];

            $t = match ($gap) {
                'start' => $dir === 'in' ? mt_rand(8, 22) * 3600 + mt_rand(0, 3599) : mt_rand(9, 18) * 3600 + mt_rand(0, 3599),
                'same' => $t + mt_rand(4, 90),
                'reply' => $dir === 'out'
                    ? $t + mt_rand(60, 2400)
                    : $t + match (Catalog::weighted(['fast' => 60, 'mid' => 30, 'slow' => 10])) {
                        'fast' => mt_rand(30, 900),
                        'mid' => mt_rand(900, 7200),
                        default => mt_rand(7200, 21600),
                    },
                'later' => $t + mt_rand(3 * 3600, 30 * 3600),
                default => (intdiv($t, self::DAY) + mt_rand(1, 9)) * self::DAY
                    + ($dir === 'in' ? mt_rand(8, 22) : mt_rand(9, 18)) * 3600 + mt_rand(0, 3599),
            };

            $t = $dir === 'out' ? self::businessHours($t) : self::awakeHours($t);
            if ($prevDir !== null && $times !== [] && $t <= end($times)) {
                $t = end($times) + mt_rand(5, 60);
            }
            $times[] = $t;
            $prevDir = $dir;
        }

        return $times;
    }

    /** El vendedor contesta de 9 a 20. */
    private static function businessHours(int $t): int
    {
        $day = intdiv($t, self::DAY);
        $sec = $t % self::DAY;
        if ($sec < 9 * 3600) {
            return $day * self::DAY + 9 * 3600 + mt_rand(0, 2400);
        }
        if ($sec >= 20 * 3600) {
            return ($day + 1) * self::DAY + 9 * 3600 + mt_rand(0, 2400);
        }

        return $t;
    }

    /** El cliente no escribe entre las 0:30 y las 8. */
    private static function awakeHours(int $t): int
    {
        $day = intdiv($t, self::DAY);
        $sec = $t % self::DAY;
        if ($sec > 1800 && $sec < 8 * 3600) {
            return $day * self::DAY + 8 * 3600 + mt_rand(0, 7200);
        }

        return $t;
    }
}

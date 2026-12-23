<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Selector estándar de períodos de los reportes del CRM. "mes" navega mes a
 * mes (‹ Dic. 2026 ›) con `mes=AAAA-MM`; "historico" no tiene límite inferior.
 */
final class ReportPeriod
{
    public const MONTH = 'mes';

    public const PERIODS = [
        self::MONTH,
        'hoy',
        'ayer',
        'esta-semana',
        'semana-pasada',
        'quincena',
        'este-mes',
        'mes-pasado',
        'ultimos-3-meses',
        'ultimos-6-meses',
        'este-ano',
        'ano-pasado',
        'historico',
        'personalizado',
    ];

    /**
     * @return array{0: ?CarbonImmutable, 1: CarbonImmutable} [desde (null = sin límite), hasta]
     */
    public static function range(string $periodo, ?string $mes = null, ?string $desde = null, ?string $hasta = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();

        return match ($periodo) {
            'hoy' => [$now->startOfDay(), $now->endOfDay()],
            'ayer' => [$now->subDay()->startOfDay(), $now->subDay()->endOfDay()],
            'esta-semana' => [$now->startOfWeek(), $now->endOfWeek()],
            'semana-pasada' => [$now->subWeek()->startOfWeek(), $now->subWeek()->endOfWeek()],
            'quincena' => $now->day <= 15
                ? [$now->startOfMonth(), $now->setDay(15)->endOfDay()]
                : [$now->setDay(16)->startOfDay(), $now->endOfMonth()],
            'este-mes' => [$now->startOfMonth(), $now->endOfMonth()],
            'mes-pasado' => [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()],
            'ultimos-3-meses' => [$now->subMonthsNoOverflow(3)->startOfDay(), $now->endOfDay()],
            'ultimos-6-meses' => [$now->subMonthsNoOverflow(6)->startOfDay(), $now->endOfDay()],
            'este-ano' => [$now->startOfYear(), $now->endOfYear()],
            'ano-pasado' => [$now->subYear()->startOfYear(), $now->subYear()->endOfYear()],
            'historico' => [null, $now->endOfDay()],
            'personalizado' => [
                CarbonImmutable::parse((string) $desde)->startOfDay(),
                CarbonImmutable::parse((string) $hasta)->endOfDay(),
            ],
            default => self::month($mes, $now),
        };
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private static function month(?string $mes, CarbonImmutable $now): array
    {
        $start = $mes !== null && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $mes) === 1
            ? CarbonImmutable::createFromFormat('!Y-m', $mes, $now->getTimezone())
            : $now->startOfMonth();

        return [$start->startOfMonth(), $start->endOfMonth()];
    }
}

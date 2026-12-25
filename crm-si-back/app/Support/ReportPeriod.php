<?php

namespace App\Support;

use App\Models\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/**
 * Selector estándar de "Períodos" del CRM (V5.27). Lo usan Métricas, Embudo,
 * Notificaciones y Mensajes y costos; el front tiene la misma lista en
 * lib/report-periods.ts. La semana arranca el lunes y todo se calcula en la
 * zona horaria del tenant (ver timezone()).
 *
 * "mes" navega mes a mes (‹ Dic. 2026 ›) con `mes=AAAA-MM`; "historico" no
 * tiene límite inferior y "vencidas" no tiene límite inferior y termina ahora.
 */
final class ReportPeriod
{
    public const MONTH = 'mes';

    /** Fechas pasadas, en el orden de la grilla. */
    public const PAST = [
        'hoy',
        'ayer',
        'ultimos-7-dias',
        'ultimos-15-dias',
        'ultimos-30-dias',
        'esta-semana',
        'semana-pasada',
        'esta-quincena',
        'quincena-anterior',
        'este-mes',
        'mes-pasado',
        'ultimos-3-meses',
        'ultimos-6-meses',
        'este-ano',
        'ano-pasado',
        'historico',
        'personalizado',
    ];

    /** Sólo donde hay fechas futuras (tareas, cumpleaños, recordatorios). */
    public const FUTURE = ['manana', 'proxima-semana', 'proximo-mes', 'vencidas'];

    /**
     * Valores viejos que pueden venir de un cliente sin actualizar o de filtros
     * guardados: el del selector V5.21 ("quincena") y los del Embudo V5.11.
     * "este-trimestre" sigue existiendo (Panel e IA) aunque la grilla ya no lo muestre.
     */
    public const LEGACY = [
        'quincena' => 'esta-quincena',
        'all' => 'historico',
        'today' => 'hoy',
        'week' => 'esta-semana',
        'last_week' => 'semana-pasada',
        'month' => 'este-mes',
        'last_month' => 'mes-pasado',
        'last_3_months' => 'ultimos-3-meses',
        'last_6_months' => 'ultimos-6-meses',
        'year' => 'este-ano',
        'last_year' => 'ano-pasado',
        'custom' => 'personalizado',
    ];

    public const QUARTER = 'este-trimestre';

    /** Todo lo que se acepta en un request de reportes de fechas pasadas. */
    public const PERIODS = [self::MONTH, ...self::PAST, self::QUARTER, 'quincena'];

    public static function normalize(?string $periodo): ?string
    {
        if ($periodo === null || $periodo === '') {
            return null;
        }

        return self::LEGACY[$periodo] ?? $periodo;
    }

    /**
     * Zona del tenant, la que elige el Owner en Ajustes › Workspace (V5.27.2:
     * los que seguían en el 'UTC' de fábrica pasaron a Buenos Aires). Vacía o
     * inválida, cae a la de la app.
     */
    public static function timezone(?Tenant $tenant): string
    {
        $timezone = (string) ($tenant?->timezone ?? '');

        return $timezone !== '' && in_array($timezone, timezone_identifiers_list(), true)
            ? $timezone
            : (string) config('app.timezone');
    }

    /**
     * Rango calculado en la zona del tenant y devuelto en la de la app (la de
     * las columnas de la base), listo para consultar.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable} [desde, hasta]; null = sin límite
     */
    public static function resolve(string $periodo, ?Tenant $tenant, ?string $mes = null, ?string $desde = null, ?string $hasta = null, ?CarbonImmutable $now = null): array
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone(self::timezone($tenant));
        [$from, $to] = self::range((string) self::normalize($periodo), $mes, $desde, $hasta, $now);
        $app = (string) config('app.timezone');

        return [$from?->setTimezone($app), $to?->setTimezone($app)];
    }

    /**
     * Rango en la zona de `$now`. Personalizado admite un solo lado.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    public static function range(string $periodo, ?string $mes = null, ?string $desde = null, ?string $hasta = null, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $tz = $now->getTimezone();
        $today = $now->startOfDay();
        $week = $now->startOfWeek(CarbonImmutable::MONDAY);
        $monthStart = $now->startOfMonth();
        $lastMonth = $monthStart->subMonthNoOverflow();
        $nextMonth = $monthStart->addMonthNoOverflow();

        return match (self::normalize($periodo)) {
            'hoy' => [$today, $now->endOfDay()],
            'ayer' => [$today->subDay(), $today->subDay()->endOfDay()],
            'ultimos-7-dias' => [$today->subDays(6), $now->endOfDay()],
            'ultimos-15-dias' => [$today->subDays(14), $now->endOfDay()],
            'ultimos-30-dias' => [$today->subDays(29), $now->endOfDay()],
            'esta-semana' => [$week, $week->addDays(6)->endOfDay()],
            'semana-pasada' => [$week->subWeek(), $week->subDay()->endOfDay()],
            'esta-quincena' => $now->day <= 15
                ? [$monthStart, $monthStart->setDay(15)->endOfDay()]
                : [$monthStart->setDay(16), $now->endOfMonth()],
            'quincena-anterior' => $now->day <= 15
                ? [$lastMonth->setDay(16), $lastMonth->endOfMonth()]
                : [$monthStart, $monthStart->setDay(15)->endOfDay()],
            'este-mes' => [$monthStart, $now->endOfMonth()],
            'mes-pasado' => [$lastMonth, $lastMonth->endOfMonth()],
            'ultimos-3-meses' => [$today->subMonthsNoOverflow(3), $now->endOfDay()],
            'ultimos-6-meses' => [$today->subMonthsNoOverflow(6), $now->endOfDay()],
            self::QUARTER => [$now->firstOfQuarter()->startOfDay(), $now->lastOfQuarter()->endOfDay()],
            'este-ano' => [$now->startOfYear(), $now->endOfYear()],
            'ano-pasado' => [$now->startOfYear()->subYear(), $now->startOfYear()->subYear()->endOfYear()],
            'historico' => [null, $now->endOfDay()],
            'manana' => [$today->addDay(), $today->addDay()->endOfDay()],
            'proxima-semana' => [$week->addWeek(), $week->addWeek()->addDays(6)->endOfDay()],
            'proximo-mes' => [$nextMonth, $nextMonth->endOfMonth()],
            'vencidas' => [null, $now],
            'personalizado' => [
                self::validDate($desde) ? CarbonImmutable::parse((string) $desde, $tz)->startOfDay() : null,
                self::validDate($hasta) ? CarbonImmutable::parse((string) $hasta, $tz)->endOfDay() : null,
            ],
            default => self::month($mes, $now),
        };
    }

    /**
     * Valores que acepta el filtro de fecha de un listado (Contactos, Chats,
     * Difusiones, Mi día), con los legados. `$future` suma Mañana, Próxima
     * semana, Próximo mes y Vencidas.
     *
     * @return list<string>
     */
    public static function listValues(bool $future = false): array
    {
        return [...self::PAST, ...($future ? self::FUTURE : []), ...array_keys(self::LEGACY)];
    }

    /**
     * Reglas de validación del filtro de fecha de un listado (`periodo`,
     * `desde`, `hasta`), con prefijo opcional (p. ej. `matching.`).
     *
     * @return array<string, mixed>
     */
    public static function listRules(bool $future = false, string $prefix = ''): array
    {
        return [
            $prefix.'periodo' => ['sometimes', 'nullable', 'string', Rule::in(self::listValues($future))],
            $prefix.'desde' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            $prefix.'hasta' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Rango para filtrar un listado, en la hora de la app. null = sin filtro:
     * vacío, Histórico, un valor desconocido o Personalizado sin fechas.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}|null
     */
    public static function listRange(?string $periodo, ?Tenant $tenant, ?string $desde = null, ?string $hasta = null, ?CarbonImmutable $now = null): ?array
    {
        $periodo = self::normalize($periodo);
        if ($periodo === null || $periodo === 'historico' || ! in_array($periodo, [...self::PAST, ...self::FUTURE], true)) {
            return null;
        }

        [$from, $to] = self::resolve($periodo, $tenant, null, $desde, $hasta, $now);

        return $from === null && $to === null ? null : [$from, $to];
    }

    /**
     * Aplica el rango a una columna o expresión SQL de confianza (nunca un
     * valor del request). Las fechas viajan como texto en la hora de la app,
     * igual que se guardan.
     *
     * @param  \Illuminate\Contracts\Database\Query\Builder  $query
     * @param  array{0: ?CarbonImmutable, 1: ?CarbonImmutable}|null  $range
     */
    public static function applyRange($query, string $expression, ?array $range): void
    {
        if ($range === null) {
            return;
        }

        [$from, $to] = $range;
        if ($from !== null) {
            $query->whereRaw("{$expression} >= ?", [$from->toDateTimeString()]);
        }
        if ($to !== null) {
            $query->whereRaw("{$expression} <= ?", [$to->toDateTimeString()]);
        }
    }

    private static function validDate(?string $value): bool
    {
        return $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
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

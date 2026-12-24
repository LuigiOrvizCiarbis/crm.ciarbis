<?php

namespace Tests\Unit;

use App\Models\Tenant;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/** Selector estándar de Períodos (V5.27): rangos, semana desde el lunes, alias viejos y zona del tenant. */
class ReportPeriodTest extends TestCase
{
    /** @return array{0: ?string, 1: ?string} */
    private function days(string $periodo, string $now, ?string $desde = null, ?string $hasta = null): array
    {
        [$from, $to] = ReportPeriod::range($periodo, null, $desde, $hasta, CarbonImmutable::parse($now));

        return [$from?->toDateString(), $to?->toDateString()];
    }

    #[Test]
    public function it_resolves_every_past_period(): void
    {
        // Miércoles 23/12/2026.
        $now = '2026-12-23 10:00:00';

        $this->assertSame(['2026-12-23', '2026-12-23'], $this->days('hoy', $now));
        $this->assertSame(['2026-12-22', '2026-12-22'], $this->days('ayer', $now));
        $this->assertSame(['2026-12-17', '2026-12-23'], $this->days('ultimos-7-dias', $now));
        $this->assertSame(['2026-12-09', '2026-12-23'], $this->days('ultimos-15-dias', $now));
        $this->assertSame(['2026-11-24', '2026-12-23'], $this->days('ultimos-30-dias', $now));
        $this->assertSame(['2026-12-21', '2026-12-27'], $this->days('esta-semana', $now));
        $this->assertSame(['2026-12-14', '2026-12-20'], $this->days('semana-pasada', $now));
        $this->assertSame(['2026-12-16', '2026-12-31'], $this->days('esta-quincena', $now));
        $this->assertSame(['2026-12-01', '2026-12-15'], $this->days('quincena-anterior', $now));
        $this->assertSame(['2026-12-01', '2026-12-31'], $this->days('este-mes', $now));
        $this->assertSame(['2026-11-01', '2026-11-30'], $this->days('mes-pasado', $now));
        $this->assertSame(['2026-09-23', '2026-12-23'], $this->days('ultimos-3-meses', $now));
        $this->assertSame(['2026-06-23', '2026-12-23'], $this->days('ultimos-6-meses', $now));
        $this->assertSame(['2026-01-01', '2026-12-31'], $this->days('este-ano', $now));
        $this->assertSame(['2025-01-01', '2025-12-31'], $this->days('ano-pasado', $now));
        $this->assertSame([null, '2026-12-23'], $this->days('historico', $now));
        $this->assertSame(['2026-12-01', '2026-12-10'], $this->days('personalizado', $now, '2026-12-01', '2026-12-10'));
        $this->assertSame(['2026-12-01', null], $this->days('personalizado', $now, '2026-12-01'));
    }

    #[Test]
    public function it_resolves_future_periods(): void
    {
        $now = '2026-12-23 10:00:00';

        $this->assertSame(['2026-12-24', '2026-12-24'], $this->days('manana', $now));
        $this->assertSame(['2026-12-28', '2027-01-03'], $this->days('proxima-semana', $now));
        $this->assertSame(['2027-01-01', '2027-01-31'], $this->days('proximo-mes', $now));
        $this->assertSame([null, '2026-12-23'], $this->days('vencidas', $now));
    }

    #[Test]
    public function the_week_starts_on_monday_even_on_sunday(): void
    {
        $this->assertSame(['2026-12-21', '2026-12-27'], $this->days('esta-semana', '2026-12-27 23:00:00'));
        $this->assertSame(['2026-12-28', '2027-01-03'], $this->days('esta-semana', '2026-12-28 00:30:00'));
    }

    #[Test]
    public function the_previous_fortnight_crosses_months(): void
    {
        // 1 al 15 → la anterior es del 16 a fin del mes pasado (febrero corto incluido).
        $this->assertSame(['2027-02-16', '2027-02-28'], $this->days('quincena-anterior', '2027-03-05 09:00:00'));
        $this->assertSame(['2027-03-01', '2027-03-15'], $this->days('esta-quincena', '2027-03-15 23:59:00'));
    }

    #[Test]
    public function it_maps_legacy_values(): void
    {
        $this->assertSame('esta-quincena', ReportPeriod::normalize('quincena'));
        $this->assertSame('historico', ReportPeriod::normalize('all'));
        $this->assertSame('semana-pasada', ReportPeriod::normalize('last_week'));
        $this->assertSame('personalizado', ReportPeriod::normalize('custom'));
        $this->assertSame('hoy', ReportPeriod::normalize('hoy'));
        $this->assertNull(ReportPeriod::normalize(''));
    }

    #[Test]
    public function it_computes_in_the_tenant_timezone_and_returns_app_time(): void
    {
        config(['app.timezone' => 'America/Argentina/Buenos_Aires']);
        // 23/12 01:00 en Buenos Aires = 22/12 20:00 en Ciudad de México.
        $now = CarbonImmutable::parse('2026-12-23 01:00:00', 'America/Argentina/Buenos_Aires');

        $mexico = new Tenant(['timezone' => 'America/Mexico_City']);
        [$from, $to] = ReportPeriod::resolve('hoy', $mexico, now: $now);
        $this->assertSame('2026-12-22 03:00:00', $from->format('Y-m-d H:i:s'));
        $this->assertSame('America/Argentina/Buenos_Aires', $from->getTimezone()->getName());
        $this->assertSame('2026-12-23 02:59:59', $to->format('Y-m-d H:i:s'));

        // UTC elegido a propósito se respeta: el "hoy" UTC (23/12 04:00 BA) arranca 22/12 21:00 en BA.
        $utc = new Tenant(['timezone' => 'UTC']);
        [$from] = ReportPeriod::resolve('hoy', $utc, now: $now);
        $this->assertSame('2026-12-22 21:00:00', $from->format('Y-m-d H:i:s'));

        // Vacía o inválida: la de la app.
        $this->assertSame('America/Argentina/Buenos_Aires', ReportPeriod::timezone(null));
        $this->assertSame('America/Argentina/Buenos_Aires', ReportPeriod::timezone(new Tenant(['timezone' => 'Marte/Olympus'])));
    }
}

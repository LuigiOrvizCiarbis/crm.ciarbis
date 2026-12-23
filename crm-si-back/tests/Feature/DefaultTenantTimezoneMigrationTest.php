<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DefaultTenantTimezoneMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_tenants_left_on_utc_move_to_buenos_aires_and_explicit_zones_stay(): void
    {
        $utc = $this->createTenantWithRoles('Sin zona');
        $utc->forceFill(['timezone' => 'UTC'])->save();
        $mexico = $this->createTenantWithRoles('Con zona');
        $mexico->forceFill(['timezone' => 'America/Mexico_City'])->save();

        $migration = require database_path('migrations/2026_12_23_200000_default_tenant_timezone_to_buenos_aires.php');
        $migration->up();

        $this->assertSame('America/Argentina/Buenos_Aires', $utc->fresh()->timezone);
        $this->assertSame('America/Mexico_City', $mexico->fresh()->timezone);
        $this->assertSame('America/Argentina/Buenos_Aires', $this->createTenantWithRoles('Nuevo')->fresh()->timezone);
    }
}

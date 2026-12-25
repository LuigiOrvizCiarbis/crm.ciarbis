<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Mercado Pago y Mercado Libre tienen permisos propios, separados de los de WooCommerce.
 */
class CommerceIntegrationPermissionsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenantWithRoles();
    }

    public function test_woocommerce_permissions_no_longer_grant_mercado_pago_or_mercado_libre(): void
    {
        // Owner pasa todo por Gate::before: se prueba con un Admin.
        Role::query()->where('tenant_id', $this->tenant->id)->where('name', 'Admin')->firstOrFail()
            ->revokePermissionTo(['mercadopago.view', 'mercadopago.manage', 'mercadolibre.view', 'mercadolibre.manage']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $admin = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::ADMIN]);
        $admin->assignRole('Admin');
        $this->assertTrue($admin->can('woocommerce.manage'));
        Sanctum::actingAs($admin);

        $this->getJson('/api/mercadopago-config')->assertForbidden();
        $this->putJson('/api/mercadopago-config', ['access_token' => 'APP_USR-x'])->assertForbidden();
        $this->getJson('/api/mercadolibre/connection')->assertForbidden();
        $this->postJson('/api/mercadolibre/sync')->assertForbidden();
    }

    public function test_migration_keeps_the_access_roles_had_through_woocommerce(): void
    {
        $sales = $this->customRole('Ventas', ['woocommerce.view', 'woocommerce.manage']);
        $viewer = $this->customRole('Solo lectura', ['woocommerce.view']);
        $unrelated = $this->customRole('Atención', ['contacts.view']);

        $migration = require database_path('migrations/2026_12_15_000002_split_mercadopago_mercadolibre_permissions.php');
        $migration->up();

        $this->assertEqualsCanonicalizing(
            ['woocommerce.view', 'woocommerce.manage', 'mercadopago.view', 'mercadopago.manage', 'mercadolibre.view', 'mercadolibre.manage'],
            $sales->fresh()->permissions->pluck('name')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['woocommerce.view', 'mercadopago.view', 'mercadolibre.view'],
            $viewer->fresh()->permissions->pluck('name')->all(),
        );
        $this->assertSame(['contacts.view'], $unrelated->fresh()->permissions->pluck('name')->all());
    }

    /**
     * @param  list<string>  $permissions
     */
    private function customRole(string $name, array $permissions): Role
    {
        $role = Role::create(['name' => $name, 'guard_name' => 'web', 'tenant_id' => $this->tenant->id]);
        $role->syncPermissions($permissions);

        return $role;
    }
}

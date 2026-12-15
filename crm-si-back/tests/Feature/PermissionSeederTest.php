<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PermissionSeederTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Deploy: una migración creó un permiso, pero un request reconstruyó la
     * caché antes de su commit y la dejó sin él. El seeder no debe intentar
     * insertarlo de nuevo.
     */
    public function test_seeding_with_a_stale_permission_cache_does_not_duplicate_permissions(): void
    {
        $this->seed(PermissionSeeder::class);
        $registrar = app(PermissionRegistrar::class);

        Permission::query()->where('name', 'zonaprop.view')->delete();
        $registrar->getPermissions();
        // Insert sin eventos del modelo: la caché queda sin zonaprop.view.
        DB::table('permissions')->insert(['name' => 'zonaprop.view', 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);

        $this->seed(PermissionSeeder::class);

        $this->assertSame(1, Permission::query()->where('name', 'zonaprop.view')->count());
    }
}

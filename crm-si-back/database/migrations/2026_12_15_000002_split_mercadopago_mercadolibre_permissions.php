<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Mercado Pago y Mercado Libre dejan de usar woocommerce.view/manage y pasan a
 * tener sus propios permisos. Para que nadie pierda acceso, cada rol existente
 * (de sistema o personalizado) recibe los nuevos según los de WooCommerce que
 * ya tenía: woocommerce.view → *.view, woocommerce.manage → *.manage.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> permiso de WooCommerce => permisos que lo reemplazan */
    private const SPLIT = [
        'woocommerce.view' => ['mercadopago.view', 'mercadolibre.view'],
        'woocommerce.manage' => ['mercadopago.manage', 'mercadolibre.manage'],
    ];

    public function up(): void
    {
        /** @var PermissionRegistrar $registrar */
        $registrar = app(PermissionRegistrar::class);
        // Los permisos son globales; los pivots role/permission son por team.
        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();

        foreach (array_merge(...array_values(self::SPLIT)) as $name) {
            Permission::findOrCreate($name, 'web');
        }

        Tenant::query()->select(['id'])->each(function (Tenant $tenant) use ($registrar): void {
            $registrar->setPermissionsTeamId($tenant->id);

            Role::query()
                ->where('tenant_id', $tenant->id)
                ->with('permissions:id,name')
                ->get()
                ->each(function (Role $role): void {
                    $owned = $role->permissions->pluck('name')->all();
                    foreach (self::SPLIT as $source => $targets) {
                        if (in_array($source, $owned, true)) {
                            $role->givePermissionTo($targets);
                        }
                    }
                });
        });

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        /** @var PermissionRegistrar $registrar */
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);

        $ids = Permission::query()
            ->whereIn('name', array_merge(...array_values(self::SPLIT)))
            ->where('guard_name', 'web')
            ->pluck('id');

        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        Permission::query()->whereKey($ids)->delete();
        $registrar->forgetCachedPermissions();
    }
};

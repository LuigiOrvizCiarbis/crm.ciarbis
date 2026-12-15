<?php

use App\Models\Tenant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Provisiona zonaprop.view/zonaprop.manage en los roles Owner y Admin de los
 * tenants existentes (los nuevos los reciben del PermissionCatalog). Los roles
 * personalizados no los reciben: se asignan a mano desde Roles.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['zonaprop.view', 'zonaprop.manage'];

    private const ROLES = ['Admin'];

    public function up(): void
    {
        /** @var PermissionRegistrar $registrar */
        $registrar = app(PermissionRegistrar::class);
        // Los permisos son globales; los pivots role/permission son por team.
        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();

        $permissions = array_map(fn (string $name) => Permission::findOrCreate($name, 'web'), self::PERMISSIONS);

        Tenant::query()->select(['id', 'owner_role_id'])->each(function (Tenant $tenant) use ($permissions, $registrar): void {
            $registrar->setPermissionsTeamId($tenant->id);

            $this->roles($tenant)->each(fn (Role $role) => $role->givePermissionTo($permissions));
        });

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        /** @var PermissionRegistrar $registrar */
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);

        $permissions = Permission::query()
            ->whereIn('name', self::PERMISSIONS)
            ->where('guard_name', 'web')
            ->get();

        if ($permissions->isEmpty()) {
            return;
        }

        Tenant::query()->select(['id', 'owner_role_id'])->each(function (Tenant $tenant) use ($permissions, $registrar): void {
            $registrar->setPermissionsTeamId($tenant->id);
            $this->roles($tenant)->each(fn (Role $role) => $role->revokePermissionTo($permissions));
        });

        $registrar->setPermissionsTeamId(null);
        foreach ($permissions as $permission) {
            if (! DB::table('role_has_permissions')->where('permission_id', $permission->id)->exists()) {
                $permission->delete();
            }
        }
        $registrar->forgetCachedPermissions();
    }

    /**
     * @return Collection<int, Role>
     */
    private function roles(Tenant $tenant)
    {
        return Role::query()
            ->where('tenant_id', $tenant->id)
            ->where(function ($query) use ($tenant): void {
                $query->whereIn('name', self::ROLES)
                    ->orWhere('id', $tenant->owner_role_id);
            })
            ->get();
    }
};

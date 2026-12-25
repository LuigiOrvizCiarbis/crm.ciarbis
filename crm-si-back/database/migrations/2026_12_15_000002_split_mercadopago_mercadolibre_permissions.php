<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Mercado Pago y Mercado Libre dejan de usar woocommerce.view/manage y pasan a
 * tener sus propios permisos. Para que nadie pierda acceso, cada rol existente
 * (de sistema o personalizado) recibe los nuevos según los de WooCommerce que
 * ya tenía: woocommerce.view → *.view, woocommerce.manage → *.manage.
 *
 * Una sentencia SQL por permiso, sin cargar roles ni recorrer tenants: corre en
 * el contenedor de la app (512M) junto con Apache, y la versión que iteraba
 * roles con Eloquent se quedó sin memoria en producción. role_has_permissions
 * no depende del team (el tenant está en el rol), así que copiar las filas
 * alcanza para todos los tenants. Idempotente: se puede volver a correr.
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
        $registrar->setPermissionsTeamId(null);

        foreach (self::SPLIT as $source => $targets) {
            $sourceId = Permission::query()->where('name', $source)->where('guard_name', 'web')->value('id');

            foreach ($targets as $target) {
                $targetId = Permission::findOrCreate($target, 'web')->id;

                if ($sourceId === null) {
                    continue;
                }

                DB::statement(
                    'INSERT INTO role_has_permissions (permission_id, role_id)
                     SELECT ?, source.role_id
                     FROM role_has_permissions AS source
                     WHERE source.permission_id = ?
                       AND NOT EXISTS (
                           SELECT 1 FROM role_has_permissions AS existing
                           WHERE existing.role_id = source.role_id AND existing.permission_id = ?
                       )',
                    [$targetId, $sourceId, $targetId],
                );
            }
        }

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

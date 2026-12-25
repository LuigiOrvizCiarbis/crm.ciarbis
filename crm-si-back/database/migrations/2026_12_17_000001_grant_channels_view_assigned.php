<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Quien ve los chats de sus canales (conversations.view_assigned) también
 * necesita listar esos canales en Chats: cada rol existente con ese permiso,
 * de sistema o personalizado, recibe channels.view_assigned. Sin esto un
 * Member recibe 403 en /api/channels.
 *
 * Una sola sentencia SQL, sin recorrer roles (ver
 * 2026_12_15_000002_split_mercadopago_mercadolibre_permissions). Idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        /** @var PermissionRegistrar $registrar */
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);

        $sourceId = Permission::query()->where('name', 'conversations.view_assigned')->where('guard_name', 'web')->value('id');
        $targetId = Permission::findOrCreate('channels.view_assigned', 'web')->id;

        if ($sourceId !== null) {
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

        $registrar->forgetCachedPermissions();
    }

    public function down(): void
    {
        // No se revoca: no se distingue de los roles que ya lo tenían.
    }
};

<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Permisos por canal: cada canal tiene un responsable (recibe los chats
 * nuevos y las derivaciones de la IA) y `channel_user` pasa a ser la única
 * fuente de quién ve el canal (antes quien lo conectó lo veía implícitamente).
 *
 * El responsable de derivaciones elegido pasa a ser el responsable del canal;
 * los demás canales quedan con el owner de la cuenta (o quien lo conectó, si
 * el workspace no tiene owner activo).
 *
 * Para que nadie pierda chats al deployar se tilda, para cada canal, a quien
 * lo conectó, a su responsable y a quien tiene chats asignados ahí. Sólo
 * miembros activos del workspace. Sentencias SQL sin cargar modelos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->foreignId('responsible_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });

        DB::table('channels')
            ->whereNotNull('handoff_responsible_user_id')
            ->update(['responsible_user_id' => DB::raw('handoff_responsible_user_id')]);

        DB::statement(
            'UPDATE channels SET responsible_user_id = (
                SELECT MIN(roles_of_user.model_id)
                FROM model_has_roles AS roles_of_user
                JOIN tenants ON tenants.id = channels.tenant_id AND tenants.owner_role_id = roles_of_user.role_id
                JOIN tenant_memberships AS membership
                    ON membership.user_id = roles_of_user.model_id
                    AND membership.tenant_id = channels.tenant_id
                    AND membership.removed_at IS NULL
                WHERE roles_of_user.tenant_id = channels.tenant_id AND roles_of_user.model_type = ?
            )
            WHERE responsible_user_id IS NULL',
            [User::class],
        );

        DB::table('channels')
            ->whereNull('responsible_user_id')
            ->update(['responsible_user_id' => DB::raw('user_id')]);

        Schema::table('channels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('handoff_responsible_user_id');
        });

        DB::statement(
            'INSERT INTO channel_user (channel_id, user_id, created_at, updated_at)
            SELECT DISTINCT access.channel_id, access.user_id, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP
            FROM (
                SELECT id AS channel_id, user_id FROM channels
                UNION SELECT id, responsible_user_id FROM channels WHERE responsible_user_id IS NOT NULL
                UNION SELECT channel_id, assigned_to FROM conversations WHERE assigned_to IS NOT NULL
                UNION SELECT conversations.channel_id, conversation_user.user_id
                    FROM conversation_user JOIN conversations ON conversations.id = conversation_user.conversation_id
            ) AS access
            JOIN channels ON channels.id = access.channel_id
            JOIN tenant_memberships AS membership
                ON membership.user_id = access.user_id
                AND membership.tenant_id = channels.tenant_id
                AND membership.removed_at IS NULL
            WHERE NOT EXISTS (
                SELECT 1 FROM channel_user AS existing
                WHERE existing.channel_id = access.channel_id AND existing.user_id = access.user_id
            )',
        );
    }

    public function down(): void
    {
        Schema::table('channels', function (Blueprint $table) {
            $table->foreignId('handoff_responsible_user_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
        });

        DB::table('channels')->update(['handoff_responsible_user_id' => DB::raw('responsible_user_id')]);

        Schema::table('channels', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsible_user_id');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * last_activity_at sólo se grababa al crear la oportunidad: las abiertas toman
 * el último mensaje de su chat cuando es posterior.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            UPDATE opportunities
            SET last_activity_at = (
                SELECT conversations.last_message_at FROM conversations
                WHERE conversations.id = opportunities.conversation_id
            )
            WHERE status = 'open'
              AND EXISTS (
                SELECT 1 FROM conversations
                WHERE conversations.id = opportunities.conversation_id
                  AND conversations.last_message_at IS NOT NULL
                  AND (opportunities.last_activity_at IS NULL OR conversations.last_message_at > opportunities.last_activity_at)
              )
            SQL);
    }

    public function down(): void
    {
        // Corrección de datos: no hay valor previo que restaurar.
    }
};

<?php

namespace App\Services;

use App\Models\Conversation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Estado de espera/respuesta de cada chat, que alimenta las pestañas
 * "Prioritarios" y "Demorados".
 *
 * Mensajes que cuentan (excluye hijos de mail y borrados):
 * - entrante: direction=inbound y sender_type=contact (lo escribió el cliente);
 * - respuesta: direction=outbound que no falló (failed_at null), lo mande quien
 *   lo mande: operador, IA/bot, template, difusión o el celular (coexistence).
 *
 * Columnas de conversations:
 * - awaiting_reply_since: primer entrante posterior a la última respuesta;
 * - last_replied_at: última respuesta;
 * - last_reply_wait_started_at: el awaiting_reply_since que había al llegar
 *   esa respuesta (primer entrante sin responder antes de ella).
 *
 * Se recalcula todo desde los mensajes (no incremental): así un mensaje
 * borrado, fallido o importado fuera de orden deja el estado bien.
 */
class ConversationReplyState
{
    public const DEFAULT_DELAY_MINUTES = 8;

    /** Minuto que el chat sigue en la pestaña después de responder. */
    public const GRACE_SECONDS = 60;

    private const INBOUND = "direction = 'inbound' AND sender_type = 'contact' AND mail_parent_message_id IS NULL AND deleted_at IS NULL";

    private const REPLY = "direction = 'outbound' AND failed_at IS NULL AND mail_parent_message_id IS NULL AND deleted_at IS NULL";

    public function recompute(Conversation $conversation): void
    {
        $this->run(fn ($query) => $query->where('id', $conversation->id));

        $values = (array) DB::table('conversations')
            ->where('id', $conversation->id)
            ->first(['awaiting_reply_since', 'last_replied_at', 'last_reply_wait_started_at']);

        $conversation->forceFill($values)->syncOriginalAttributes(array_keys($values));
    }

    /** Recalcula todos los chats (o los de un tenant). Lo usan la migración y el seeder de staging. */
    public function recomputeAll(?int $tenantId = null): void
    {
        $this->run(fn ($query) => $tenantId === null ? $query : $query->where('tenant_id', $tenantId));
    }

    private function run(\Closure $scope): void
    {
        $inbound = $this->prefixed(self::INBOUND, 'i');
        $reply = $this->prefixed(self::REPLY, 'r');

        // Dos pasos: el segundo lee el last_replied_at ya actualizado.
        $scope(DB::table('conversations'))->update([
            'last_replied_at' => DB::raw("(SELECT MAX(r.created_at) FROM messages r WHERE r.conversation_id = conversations.id AND {$reply})"),
        ]);

        $scope(DB::table('conversations'))->update([
            'awaiting_reply_since' => DB::raw(
                "(SELECT MIN(i.created_at) FROM messages i WHERE i.conversation_id = conversations.id AND {$inbound}"
                .' AND (conversations.last_replied_at IS NULL OR i.created_at > conversations.last_replied_at))'
            ),
            // Entrantes que llegaron antes de la última respuesta sin otra respuesta en el medio.
            'last_reply_wait_started_at' => DB::raw(
                "(SELECT MIN(i.created_at) FROM messages i WHERE i.conversation_id = conversations.id AND {$inbound}"
                .' AND i.created_at <= conversations.last_replied_at'
                .' AND NOT EXISTS (SELECT 1 FROM messages r WHERE r.conversation_id = conversations.id'
                ." AND {$reply} AND r.created_at >= i.created_at AND r.created_at < conversations.last_replied_at))"
            ),
        ]);
    }

    private function prefixed(string $condition, string $alias): string
    {
        return preg_replace('/\b(direction|sender_type|failed_at|mail_parent_message_id|deleted_at)\b/', "{$alias}.$1", $condition);
    }

    /**
     * Prioritarios: el contacto tiene una prioridad que va a Prioritarios y
     * el cliente espera respuesta, o se le respondió hace menos de un minuto.
     */
    public function applyPriorityFilter(Builder $query, ?Carbon $now = null): void
    {
        $graceStart = ($now ?? now())->copy()->subSeconds(self::GRACE_SECONDS);

        $query->whereNull('conversations.archived_at')
            ->whereHas('contact.priority', fn (Builder $priority) => $priority->where('goes_to_priority', true))
            ->where(fn (Builder $inner) => $inner
                ->whereNotNull('conversations.awaiting_reply_since')
                ->orWhere('conversations.last_replied_at', '>', $graceStart));
    }

    /**
     * Demorados: el cliente espera hace más de X minutos desde su primer
     * mensaje sin responder, o se le respondió hace menos de un minuto y
     * esa espera había llegado a X. Los grupos no tienen un cliente que espere.
     */
    public function applyDelayedFilter(Builder $query, int $delayMinutes, ?Carbon $now = null): void
    {
        $now = ($now ?? now())->copy();
        $graceStart = $now->copy()->subSeconds(self::GRACE_SECONDS);
        $delaySeconds = $delayMinutes * 60;
        $driver = $query->getConnection()->getDriverName();
        $waitReachedDelay = $driver === 'pgsql'
            ? 'conversations.last_reply_wait_started_at <= conversations.last_replied_at - make_interval(secs => ?)'
            : "conversations.last_reply_wait_started_at <= datetime(conversations.last_replied_at, '-' || ? || ' seconds')";

        $query->whereNull('conversations.archived_at')
            ->where('conversations.kind', '!=', 'group')
            ->where(fn (Builder $inner) => $inner
                ->where('conversations.awaiting_reply_since', '<=', $now->copy()->subSeconds($delaySeconds))
                ->orWhere(fn (Builder $grace) => $grace
                    ->where('conversations.last_replied_at', '>', $graceStart)
                    ->whereNotNull('conversations.last_reply_wait_started_at')
                    ->whereRaw($waitReachedDelay, [$delaySeconds])));
    }
}

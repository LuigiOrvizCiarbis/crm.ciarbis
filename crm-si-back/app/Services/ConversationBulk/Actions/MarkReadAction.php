<?php

namespace App\Services\ConversationBulk\Actions;

use App\Enums\MessageDirection;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Services\WhatsAppMessageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class MarkReadAction extends BaseBulkAction
{
    /**
     * Máximo de conversaciones a sincronizar como "visto" en Meta por acción.
     * El throughput de Cloud API (80 mps por número, inbound + outbound) es compartido
     * con los mensajes reales, así que se acota para no consumir esa cuota.
     */
    private const META_SYNC_CAP = 20;

    /**
     * Ventana en la que Meta acepta marcar un mensaje entrante como leído.
     * Fuera de ella la API responde "(#100) Message ID does not exist".
     */
    private const META_READ_WINDOW_HOURS = 24;

    public function __construct(private WhatsAppMessageService $whatsapp) {}

    public function rules(User $user): array
    {
        return ['read' => ['required', 'boolean']];
    }

    public function prepare(Builder $conversations): void
    {
        $conversations->with('channel');
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('view', $conversation));

        if ($params['read']) {
            $this->markRead($authorized, $state);
        } elseif ($authorized->isNotEmpty()) {
            // El flag manual funciona en cualquier conversación, incluso sin mensajes entrantes.
            Conversation::query()->whereIn('id', $authorized->pluck('id'))->update(['manual_unread' => true]);
        }

        return $authorized->count();
    }

    public function summarize(array $params, array $state): array
    {
        return ['read' => (bool) $params['read']];
    }

    /**
     * Sincroniza el "visto" con Meta sólo para un subconjunto acotado de
     * conversaciones recientes, para evitar errores por message IDs expirados
     * y no agotar el throughput de la Cloud API.
     *
     * @param  Collection<int, Conversation>  $conversations
     * @param  array<string, mixed>  $state
     */
    private function markRead(Collection $conversations, array &$state): void
    {
        $conversationIds = $conversations->pluck('id');
        if ($conversationIds->isEmpty()) {
            return;
        }

        $withUnread = Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('direction', MessageDirection::INBOUND)
            ->whereNull('read_at')
            ->distinct()
            ->pluck('conversation_id');
        $manuallyUnreadIds = $conversations->filter(fn (Conversation $conversation) => $conversation->manual_unread)->pluck('id');

        if ($withUnread->isEmpty() && $manuallyUnreadIds->isEmpty()) {
            return;
        }

        $metaSynced = $state['meta_synced'] ?? 0;
        $metaTargets = $this->recentMetaReadTargets($withUnread, self::META_SYNC_CAP - $metaSynced);

        if ($withUnread->isNotEmpty()) {
            Message::query()
                ->whereIn('conversation_id', $withUnread)
                ->where('direction', MessageDirection::INBOUND)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        }

        if ($manuallyUnreadIds->isNotEmpty()) {
            Conversation::query()->whereIn('id', $manuallyUnreadIds)->update(['manual_unread' => false]);
        }

        foreach ($conversations as $conversation) {
            $externalId = $metaTargets->get($conversation->id);
            if ($externalId) {
                $this->whatsapp->markIncomingAsReadOnMeta($conversation, $externalId);
            }
        }

        $state['meta_synced'] = $metaSynced + $metaTargets->count();
    }

    /**
     * Hasta `$limit` conversaciones cuyo último mensaje entrante sin leer está
     * dentro de la ventana aceptada por Meta, con su external_id.
     *
     * @param  Collection<int, int>  $conversationIds
     * @return Collection<int, string> conversation_id => external_id
     */
    private function recentMetaReadTargets(Collection $conversationIds, int $limit): Collection
    {
        if ($limit <= 0 || $conversationIds->isEmpty()) {
            return collect();
        }

        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('direction', MessageDirection::INBOUND)
            ->whereNull('read_at')
            ->whereNotNull('external_id')
            ->where('created_at', '>=', now()->subHours(self::META_READ_WINDOW_HOURS))
            ->orderBy('created_at')
            ->get(['conversation_id', 'external_id'])
            ->groupBy('conversation_id')
            ->map(fn ($messages) => $messages->last()->external_id)
            ->take($limit);
    }
}

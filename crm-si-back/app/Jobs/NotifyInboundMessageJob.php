<?php

namespace App\Jobs;

use App\Enums\MessageDirection;
use App\Enums\NotificationType;
use App\Enums\SenderType;
use App\Models\Message;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Notifications\NotificationService;
use App\Support\WorkspaceMembers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;

/**
 * Notifica un mensaje entrante de un contacto a los asignados de la
 * conversación (o a quienes pueden verla si no tiene asignados). Agrupa por
 * conversación: una ráfaga de mensajes deja una sola notificación con count.
 */
class NotifyInboundMessageJob implements ShouldQueue
{
    use Queueable;

    /**
     * Mensajes con fecha real más vieja que esto no notifican: cubre la
     * importación de historial de coexistencia (delivered_at = fecha original)
     * y reintentos de webhooks muy demorados.
     */
    public const MAX_AGE_MINUTES = 30;

    public int $tries = 3;

    public function __construct(public int $messageId) {}

    public function handle(NotificationService $notifications, NotificationRecipients $recipients, WorkspaceMembers $members): void
    {
        $message = Message::withoutGlobalScopes()
            ->with(['conversation' => fn ($query) => $query->withoutGlobalScopes()->with(['contact', 'channel', 'whatsappGroup'])])
            ->find($this->messageId);
        $conversation = $message?->conversation;

        if (! $message || ! $conversation
            || $message->direction !== MessageDirection::INBOUND
            || $message->sender_type !== SenderType::CONTACT
            || ($message->delivered_at ?? $message->created_at)->lt(now()->subMinutes(self::MAX_AGE_MINUTES))) {
            return;
        }

        $data = [
            'conversation_id' => $conversation->id,
            'message_id' => $message->id,
            'contact_name' => $conversation->isGroup()
                ? ($conversation->whatsappGroup?->subject ?? $conversation->contact?->name)
                : ($conversation->contact?->name ?? $conversation->contact?->phone),
            'channel_type' => $conversation->channel?->type?->value,
            'channel_name' => $conversation->channel?->name,
            'message_type' => $message->message_type?->value,
            'preview' => Str::limit(trim((string) $message->content), 140),
            'url' => '/chats?chat='.$conversation->id,
        ];

        $notifications->notify(
            $recipients->forConversation($conversation),
            $conversation->tenant_id,
            NotificationType::MESSAGE_RECEIVED,
            $data,
            'conversation:'.$conversation->id,
        );

        if ($this->opensConversation($message)) {
            // El default de este aviso depende del rol: se evalúa en el team del workspace.
            $members->withinTeam($conversation->tenant_id, fn () => $notifications->notify(
                $recipients->watchersOf($conversation),
                $conversation->tenant_id,
                NotificationType::CONVERSATION_CREATED,
                $data,
            ));
        }
    }

    /** Lead nuevo: el chat no tenía ningún mensaje antes de éste. */
    private function opensConversation(Message $message): bool
    {
        return Message::withoutGlobalScopes()
            ->where('conversation_id', $message->conversation_id)
            ->where('id', '<', $message->id)
            ->doesntExist();
    }
}

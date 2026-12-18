<?php

namespace App\Events;

use App\Models\Conversation;
use App\Models\Message;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Mensaje nuevo para las bandejas: va al canal del CRM del chat, así sólo lo
 * reciben quienes ven ese canal (el payload trae el mensaje completo).
 */
class TenantMessageReceived implements ShouldBroadcastNow
{
    public function __construct(
        public Message $message,
        public int $tenantId,
    ) {}

    public function broadcastOn(): array
    {
        $channelId = Conversation::withoutGlobalScopes()->whereKey($this->message->conversation_id)->value('channel_id');

        return [new PrivateChannel(self::channelName($this->tenantId, (int) $channelId))];
    }

    public function broadcastAs(): string
    {
        return 'message.received';
    }

    public function broadcastWith(): array
    {
        return $this->message->toArray();
    }

    /** Canal de websocket de un canal del CRM (ver routes/channels.php). */
    public static function channelName(int $tenantId, int $channelId): string
    {
        return 'tenant.'.$tenantId.'.channel.'.$channelId;
    }
}

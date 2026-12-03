<?php

namespace App\Events;

use App\Models\Message;
use App\Support\MessageSenderNames;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class MessageSent implements ShouldBroadcastNow
{
    public function __construct(public Message $message) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('conversations.'.$this->message->conversation_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    public function broadcastWith(): array
    {
        $quoted = $this->message->relationLoaded('replyTo') ? $this->message->replyTo : null;
        MessageSenderNames::attach(collect([$this->message, $quoted])->filter(), includeContacts: false);

        return $this->message->toArray();
    }
}

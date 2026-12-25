<?php

namespace App\Events;

use App\Models\ConversationBulkOperation;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** Avance o fin de una acción en lote encolada; sólo lo escucha quien la pidió. */
class ConversationBulkOperationUpdated implements ShouldBroadcastNow
{
    public function __construct(public ConversationBulkOperation $operation) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->operation->user_id)];
    }

    public function broadcastAs(): string
    {
        return 'conversation-bulk-operation.updated';
    }

    public function broadcastWith(): array
    {
        return ['operation' => $this->operation->payload()];
    }
}

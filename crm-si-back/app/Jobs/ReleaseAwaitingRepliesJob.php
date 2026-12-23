<?php

namespace App\Jobs;

use App\Services\OutsideWindowService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * El cliente respondió: los mensajes que esperaban (fuera de las 24 h) salen
 * en el orden en que se escribieron.
 *
 * - tries=1 y sin reintento: el claim awaiting_reply → queued es por id y
 *   condicional, así que otro entrante o el barrido del dispatcher no los
 *   vuelve a tomar; cada envío además tiene su propio claim queued → sending.
 * - Si el worker se cae a mitad, los que quedaron en queued los reencola
 *   messages:dispatch-scheduled (reclaimStaleQueued) a los pocos minutos.
 */
class ReleaseAwaitingRepliesJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $conversationId) {}

    public function handle(OutsideWindowService $outsideWindow): void
    {
        foreach ($outsideWindow->release($this->conversationId) as $scheduledMessageId) {
            // En el mismo proceso y en orden: el cliente recibe los mensajes como se escribieron.
            SendScheduledMessageJob::dispatchSync($scheduledMessageId);
        }
    }
}

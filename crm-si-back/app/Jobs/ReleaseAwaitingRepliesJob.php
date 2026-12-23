<?php

namespace App\Jobs;

use App\Enums\ScheduledMessageStatus;
use App\Models\Conversation;
use App\Models\ScheduledMessage;
use App\Services\Notifications\DomainNotifier;
use App\Services\OutsideWindowService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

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

    public function handle(OutsideWindowService $outsideWindow, DomainNotifier $notifier): void
    {
        $released = $outsideWindow->release($this->conversationId);
        foreach ($released as $scheduledMessageId) {
            // En el mismo proceso y en orden: el cliente recibe los mensajes como se escribieron.
            SendScheduledMessageJob::dispatchSync($scheduledMessageId);
        }

        if ($released !== []) {
            $this->notifyAuthors($released, $notifier);
        }
    }

    /**
     * "El cliente respondió y salió tu mensaje en cola": sólo por los que
     * efectivamente salieron (los fallidos ya avisan por su lado).
     *
     * @param  list<int>  $ids
     */
    private function notifyAuthors(array $ids, DomainNotifier $notifier): void
    {
        try {
            $sent = ScheduledMessage::withoutGlobalScopes()
                ->whereKey($ids)
                ->where('status', ScheduledMessageStatus::Sent)
                ->whereNotNull('user_id')
                ->pluck('user_id');
            if ($sent->isEmpty()) {
                return;
            }

            $conversation = Conversation::withoutGlobalScopes()->with('contact')->find($this->conversationId);
            if ($conversation === null) {
                return;
            }

            $notifier->scheduledMessagesReleased(
                $conversation,
                $sent->map(fn ($id) => (int) $id)->unique()->values()->all(),
                $sent->count(),
            );
        } catch (Throwable $e) {
            // Los mensajes ya salieron: un aviso fallido no puede reabrir nada.
            report($e);
        }
    }
}

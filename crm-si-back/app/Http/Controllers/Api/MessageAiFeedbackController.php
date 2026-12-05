<?php

namespace App\Http\Controllers\Api;

use App\Enums\AiInterventionReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiMessageFeedbackRequest;
use App\Jobs\SendLangfuseScoreJob;
use App\Jobs\SyncAiFeedbackReasonScoreJob;
use App\Models\AiMessageFeedback;
use App\Models\Message;
use Illuminate\Http\Response;

/**
 * Valoración 👍/👎 del operador sobre un mensaje generado por la IA; se envía a Langfuse como score.
 * Un 👎 puede traer qué salió mal, que va como un score aparte y se borra si el voto pasa a 👍.
 */
class MessageAiFeedbackController extends Controller
{
    public function __invoke(AiMessageFeedbackRequest $request, Message $message): Response
    {
        $this->authorize('view', $message);

        if ($message->ai_trace_id === null) {
            abort(422, 'Este mensaje no fue generado por la IA.');
        }

        $rating = (int) $request->validated('rating');
        $reason = $request->enum('reason', AiInterventionReason::class);

        $attributes = ['tenant_id' => $message->tenant_id, 'rating' => $rating];
        if ($rating === AiMessageFeedback::UP) {
            $attributes += ['reason' => null, 'comment' => null];
        } elseif ($reason !== null) {
            $attributes += ['reason' => $reason, 'comment' => $request->validated('comment')];
        }
        // Un 👎 sin motivo (volver a tocarlo) conserva el que ya había elegido.

        $feedback = AiMessageFeedback::query()->updateOrCreate(
            ['user_id' => $request->user()->id, 'message_id' => $message->id],
            $attributes,
        );

        SendLangfuseScoreJob::dispatch($feedback, 'ai-msg-'.$message->id, $message->ai_trace_id, $message->ai_observation_id);

        if ($reason !== null || $feedback->wasChanged('reason')) {
            SyncAiFeedbackReasonScoreJob::dispatch($feedback);
        }

        return response()->noContent();
    }
}

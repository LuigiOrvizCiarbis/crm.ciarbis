<?php

namespace App\Http\Controllers\Api;

use App\Enums\AiInterventionReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiMessageFeedbackRequest;
use App\Jobs\SendLangfuseScoreJob;
use App\Models\AiMessageFeedback;
use App\Models\Message;
use App\Services\Observability\Langfuse\AiQualitySignals;
use Illuminate\Http\Response;

/**
 * Valoración 👍/👎 del operador sobre un mensaje generado por la IA; se envía a Langfuse como score.
 * Un 👎 puede traer qué salió mal, que va como un score aparte.
 */
class MessageAiFeedbackController extends Controller
{
    public function __invoke(AiMessageFeedbackRequest $request, Message $message, AiQualitySignals $signals): Response
    {
        $this->authorize('view', $message);

        if ($message->ai_trace_id === null) {
            abort(422, 'Este mensaje no fue generado por la IA.');
        }

        $userId = $request->user()->id;

        $feedback = AiMessageFeedback::query()->updateOrCreate(
            ['user_id' => $userId, 'message_id' => $message->id],
            ['tenant_id' => $message->tenant_id, 'rating' => (int) $request->validated('rating')],
        );

        SendLangfuseScoreJob::dispatch($feedback, 'ai-msg-'.$message->id, $message->ai_trace_id, $message->ai_observation_id);

        $reason = $request->enum('reason', AiInterventionReason::class);
        if ($reason !== null) {
            $signals->feedbackReason($message, $reason, $request->validated('comment'));
        }

        return response()->noContent();
    }
}

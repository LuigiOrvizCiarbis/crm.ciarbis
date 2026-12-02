<?php

namespace App\Http\Controllers\Api;

use App\Enums\AiInterventionReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\AiInterventionReasonRequest;
use App\Models\Message;
use App\Services\Observability\Langfuse\AiQualitySignals;
use Illuminate\Http\Response;

/**
 * Motivo que elige el operador al tomar una conversación que venía
 * atendiendo la IA; se envía a Langfuse como score de esa respuesta.
 */
class MessageAiInterventionReasonController extends Controller
{
    public function __invoke(AiInterventionReasonRequest $request, Message $message, AiQualitySignals $signals): Response
    {
        $this->authorize('view', $message);

        if ($message->ai_trace_id === null || $message->ai_observation_id === null) {
            abort(422, 'Este mensaje no fue generado por la IA.');
        }

        $signals->interventionReason(
            $message,
            $request->enum('reason', AiInterventionReason::class),
            $request->validated('comment'),
        );

        return response()->noContent();
    }
}

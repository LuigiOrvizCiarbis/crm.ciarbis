<?php

namespace App\Jobs;

use App\Models\AiMessageFeedback;
use App\Services\Observability\Langfuse\LangfuseNames;

/**
 * Lleva a Langfuse qué salió mal según el operador que calificó con 👎, como
 * score de la respuesta. Uno por operador, como el voto. Lee la fila al
 * ejecutar: si el voto ya no es 👎 o no tiene motivo, borra el score, así un
 * job atrasado nunca deja un motivo que el operador ya retiró.
 */
class SyncAiFeedbackReasonScoreJob extends LangfuseScoreJob
{
    // Si la calificación ya no existe no hay nada que sincronizar.
    public bool $deleteWhenMissingModels = true;

    public function __construct(public AiMessageFeedback $feedback)
    {
        $this->onQueue('default');
    }

    public function scoreId(): string
    {
        return self::environmentScoreId('ai-msg-'.$this->feedback->message_id.'-u'.$this->feedback->user_id.'-'.LangfuseNames::FEEDBACK_REASON);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function payload(): ?array
    {
        $message = $this->feedback->message;
        if ($this->feedback->rating !== AiMessageFeedback::DOWN || $this->feedback->reason === null || $message?->ai_trace_id === null) {
            return null;
        }

        return array_filter([
            'id' => $this->scoreId(),
            'traceId' => $message->ai_trace_id,
            'observationId' => $message->ai_observation_id,
            'name' => LangfuseNames::FEEDBACK_REASON,
            'value' => $this->feedback->reason->value,
            'dataType' => 'CATEGORICAL',
            'comment' => $this->feedback->comment,
            // Fijo por voto: con el mismo id, cambiar de motivo lo sobrescribe.
            'timestamp' => $this->feedback->created_at->toIso8601ZuluString(),
            'environment' => config('langfuse.environment'),
        ], fn ($value) => $value !== null);
    }
}

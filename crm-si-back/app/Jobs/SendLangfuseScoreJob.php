<?php

namespace App\Jobs;

use App\Models\AiMessageFeedback;
use App\Models\AssistantMessageFeedback;
use App\Services\Observability\Langfuse\LangfuseNames;

/**
 * Envía a Langfuse la calificación 👍/👎 de un operador como score booleano.
 *
 * El timestamp es el de la primera calificación: con el mismo id, un cambio
 * de voto sobrescribe el score en vez de duplicarlo.
 * El voto se lee al ejecutar (el modelo se recarga al deserializar), no al
 * encolar: un reintento atrasado nunca pisa un voto más nuevo.
 */
class SendLangfuseScoreJob extends LangfuseScoreJob
{
    // Si la calificación ya no existe no hay nada que enviar.
    public bool $deleteWhenMissingModels = true;

    /**
     * @param  string  $subject  Lo calificado (p. ej. "ai-msg-15"); forma el id del score.
     */
    public function __construct(
        public AiMessageFeedback|AssistantMessageFeedback $feedback,
        public string $subject,
        public string $traceId,
        public ?string $observationId,
    ) {
        $this->onQueue('default');
    }

    public function scoreId(): string
    {
        return self::environmentScoreId($this->subject.'-u'.$this->feedback->user_id);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        $payload = [
            'id' => $this->scoreId(),
            'traceId' => $this->traceId,
            'observationId' => $this->observationId,
            'name' => LangfuseNames::USER_FEEDBACK,
            'value' => $this->feedback->rating === $this->feedback::UP ? 1 : 0,
            'dataType' => 'BOOLEAN',
            'timestamp' => $this->feedback->created_at->toIso8601ZuluString(),
            // El mismo entorno que los traces, para filtrar scores por entorno.
            'environment' => config('langfuse.environment'),
        ];

        // Sin observación el score queda a nivel trace.
        if ($this->observationId === null) {
            unset($payload['observationId']);
        }

        return $payload;
    }
}

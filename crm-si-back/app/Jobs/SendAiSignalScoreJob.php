<?php

namespace App\Jobs;

use App\Services\Observability\Langfuse\TraceReference;
use Carbon\CarbonInterface;

/**
 * Envía a Langfuse una señal automática sobre una respuesta de la IA (una
 * derivación, un operador que intervino, el resultado de la venta). A
 * diferencia del 👍/👎, el valor queda fijo al encolar: el hecho ya ocurrió.
 */
class SendAiSignalScoreJob extends LangfuseScoreJob
{
    /**
     * @param  string  $subject  Lo que identifica a la señal (p. ej. "ai-msg-15-bot_disabled"); forma el id del score.
     * @param  bool|string  $value  Booleano, o categoría (p. ej. "won").
     * @param  CarbonInterface  $timestamp  Fijo por señal: un reenvío con el mismo id la sobrescribe.
     */
    public function __construct(
        public string $subject,
        public TraceReference $trace,
        public string $name,
        public bool|string $value,
        public CarbonInterface $timestamp,
        public ?string $comment = null,
    ) {
        $this->onQueue('default');
    }

    public function scoreId(): string
    {
        return self::environmentScoreId($this->subject);
    }

    /**
     * @return array<string, mixed>
     */
    protected function payload(): array
    {
        return array_filter([
            'id' => $this->scoreId(),
            'traceId' => $this->trace->traceId,
            'observationId' => $this->trace->observationId,
            'name' => $this->name,
            'value' => is_bool($this->value) ? (int) $this->value : $this->value,
            'dataType' => is_bool($this->value) ? 'BOOLEAN' : 'CATEGORICAL',
            'comment' => $this->comment,
            'timestamp' => $this->timestamp->toIso8601ZuluString(),
            'environment' => config('langfuse.environment'),
        ], fn ($value) => $value !== null);
    }
}

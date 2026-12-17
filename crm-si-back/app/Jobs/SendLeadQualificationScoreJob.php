<?php

namespace App\Jobs;

use App\Models\LeadQualification;
use App\Services\Observability\Langfuse\LangfuseNames;

/**
 * Lleva a Langfuse lo que una persona hizo con una decisión del calificador:
 * aceptó (1) o rechazó (0) una sugerencia, o corrigió un movimiento automático
 * (0). Es la medición del acierto de la IA.
 *
 * El estado se lee al ejecutar: un reintento atrasado nunca pisa uno más nuevo.
 */
class SendLeadQualificationScoreJob extends LangfuseScoreJob
{
    public bool $deleteWhenMissingModels = true;

    public function __construct(public LeadQualification $qualification)
    {
        $this->onQueue('default');
    }

    public function scoreId(): string
    {
        return self::environmentScoreId('lead-qualification-'.$this->qualification->id);
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function payload(): ?array
    {
        $q = $this->qualification;
        if ($q->ai_trace_id === null) {
            return null;
        }

        [$name, $value, $at] = match (true) {
            in_array($q->suggestion_status, [LeadQualification::SUGGESTION_ACCEPTED, LeadQualification::SUGGESTION_REJECTED], true) => [
                LangfuseNames::LEAD_STAGE_SUGGESTION,
                $q->suggestion_status === LeadQualification::SUGGESTION_ACCEPTED ? 1 : 0,
                $q->reviewed_at,
            ],
            $q->corrected_at !== null => [LangfuseNames::LEAD_STAGE_AUTO_CORRECT, 0, $q->corrected_at],
            default => [null, null, null],
        };

        if ($name === null) {
            return null;
        }

        return array_filter([
            'id' => $this->scoreId(),
            'traceId' => $q->ai_trace_id,
            'observationId' => $q->ai_observation_id,
            'name' => $name,
            'value' => $value,
            'dataType' => 'BOOLEAN',
            'timestamp' => $at->toIso8601ZuluString(),
            'environment' => config('langfuse.environment'),
            'comment' => $q->suggest_reason,
        ], fn ($field) => $field !== null);
    }
}

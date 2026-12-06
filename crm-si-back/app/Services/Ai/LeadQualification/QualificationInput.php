<?php

namespace App\Services\Ai\LeadQualification;

/**
 * Todo lo que el modelo necesita para decidir la etapa de una oportunidad.
 * Es serializable: el examen de referencia guarda estos inputs en Langfuse y
 * los vuelve a correr sin tocar la base.
 */
final readonly class QualificationInput
{
    /**
     * @param  list<TranscriptLine>  $lines  De la más vieja a la más nueva.
     * @param  array<string, string>  $facts  Hechos del sistema por id ("F1" => "Turno confirmado ...").
     * @param  list<QualificationStage>  $stages  En orden del embudo.
     */
    public function __construct(
        public array $lines,
        public array $facts,
        public array $stages,
        public int $currentStageId,
        public string $pipelineName,
        public ?string $pipelineContext,
        public ?string $opportunityTitle,
        public ?float $opportunityValue,
    ) {}

    public function stage(int $id): ?QualificationStage
    {
        foreach ($this->stages as $stage) {
            if ($stage->id === $id) {
                return $stage;
            }
        }

        return null;
    }

    public function currentStage(): ?QualificationStage
    {
        return $this->stage($this->currentStageId);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'lines' => array_map(fn (TranscriptLine $line) => $line->toArray(), $this->lines),
            'facts' => $this->facts,
            'stages' => array_map(fn (QualificationStage $stage) => $stage->toArray(), $this->stages),
            'current_stage_id' => $this->currentStageId,
            'pipeline_name' => $this->pipelineName,
            'pipeline_context' => $this->pipelineContext,
            'opportunity_title' => $this->opportunityTitle,
            'opportunity_value' => $this->opportunityValue,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            lines: array_map(fn (array $line) => TranscriptLine::fromArray($line), $data['lines']),
            facts: (array) $data['facts'],
            stages: array_map(fn (array $stage) => QualificationStage::fromArray($stage), $data['stages']),
            currentStageId: (int) $data['current_stage_id'],
            pipelineName: (string) $data['pipeline_name'],
            pipelineContext: $data['pipeline_context'] ?? null,
            opportunityTitle: $data['opportunity_title'] ?? null,
            opportunityValue: isset($data['opportunity_value']) ? (float) $data['opportunity_value'] : null,
        );
    }
}

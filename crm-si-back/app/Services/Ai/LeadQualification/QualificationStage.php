<?php

namespace App\Services\Ai\LeadQualification;

use App\Models\PipelineStage;

/** Una etapa del embudo tal como la ve el calificador. */
final readonly class QualificationStage
{
    public function __construct(
        public int $id,
        public int $order,
        public string $name,
        public ?string $criteria,
        public bool $locked,
        public ?string $outcome,
    ) {}

    public static function fromModel(PipelineStage $stage): self
    {
        $criteria = trim((string) $stage->ai_criteria);

        return new self(
            id: (int) $stage->id,
            order: (int) $stage->sort_order,
            name: (string) $stage->name,
            criteria: $criteria === '' ? null : $criteria,
            locked: (bool) $stage->ai_locked,
            outcome: $stage->outcome,
        );
    }

    public function hasCriteria(): bool
    {
        return $this->criteria !== null;
    }

    public function isLost(): bool
    {
        return $this->outcome === PipelineStage::OUTCOME_LOST;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'order' => $this->order,
            'name' => $this->name,
            'criteria' => $this->criteria,
            'locked' => $this->locked,
            'outcome' => $this->outcome,
        ];
    }

    /** @param  array<string, mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (int) $data['id'],
            (int) $data['order'],
            (string) $data['name'],
            $data['criteria'] ?? null,
            (bool) ($data['locked'] ?? false),
            $data['outcome'] ?? null,
        );
    }
}

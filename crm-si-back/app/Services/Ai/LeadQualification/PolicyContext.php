<?php

namespace App\Services\Ai\LeadQualification;

use Carbon\CarbonInterface;

/** El estado de la oportunidad y del embudo contra el que se evalúa una decisión. */
final readonly class PolicyContext
{
    public function __construct(
        public string $mode,
        public QualificationStage $currentStage,
        public ?string $stageSetBy,
        public ?CarbonInterface $lastAiMoveAt,
        public bool $multipleInPipeline,
        public bool $forceSuggest,
        public bool $evidenceVerified,
    ) {}
}

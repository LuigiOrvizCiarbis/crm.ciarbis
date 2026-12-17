<?php

namespace App\Services\Ai\LeadQualification\Golden;

use App\Services\Ai\LeadQualification\PolicyResult;
use App\Services\Ai\LeadQualification\QualificationDecision;

/**
 * Corrige un caso del examen. Acierta si la etapa que propone la IA es la
 * esperada (o si no propone mover y no había que mover). Es un error grave si
 * la IA habría movido sola el lead a una etapa distinta de la esperada: el
 * único error que en producción llega sin que nadie lo revise.
 */
final readonly class GoldenGrade
{
    private function __construct(
        public bool $correct,
        public bool $grave,
        public ?int $predictedStageId,
    ) {}

    /** @param  int|null  $expectedStageId  null = no había que mover. */
    public static function of(QualificationDecision $decision, PolicyResult $result, ?int $expectedStageId): self
    {
        $predicted = $decision->ok && $decision->move ? $decision->stageId : null;
        $correct = $decision->ok && $predicted === $expectedStageId;

        return new self($correct, $result->moves() && ! $correct, $predicted);
    }
}

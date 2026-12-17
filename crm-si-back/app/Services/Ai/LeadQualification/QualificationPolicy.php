<?php

namespace App\Services\Ai\LeadQualification;

use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\Pipeline;

/**
 * Decide qué se hace con lo que propuso el modelo: moverla sola, sugerirlo o
 * dejarla. Sin I/O. Las reglas se evalúan en orden y la primera que frena el
 * movimiento automático da el motivo de la sugerencia.
 */
class QualificationPolicy
{
    public const REASON_LOCKED = 'locked';

    public const REASON_NO_CRITERIA = 'no_criteria';

    public const REASON_MODE_SUGGEST = 'mode_suggest';

    public const REASON_BACKFILL = 'backfill';

    public const REASON_HUMAN_OWNED = 'human_owned';

    public const REASON_MULTIPLE_OPPORTUNITIES = 'multiple_opportunities';

    public const REASON_UNVERIFIED_EVIDENCE = 'unverified_evidence';

    public const REASON_NEEDS_HIGH_CONFIDENCE = 'needs_high_confidence';

    public const REASON_RECENT_AI_MOVE = 'recent_ai_move';

    /** La IA no deshace un movimiento propio tan reciente salvo con confianza alta. */
    public const RECENT_AI_MOVE_HOURS = 24;

    public function resolve(QualificationDecision $decision, QualificationStage $target, PolicyContext $context): PolicyResult
    {
        $current = $context->currentStage;

        if (! $decision->move || $target->id === $current->id) {
            return PolicyResult::of(LeadQualification::OUTCOME_UNCHANGED);
        }

        if ($decision->confidence === QualificationDecision::CONFIDENCE_LOW) {
            return PolicyResult::of(LeadQualification::OUTCOME_LOW_CONFIDENCE);
        }

        $highConfidence = $decision->isHighConfidence();
        $backward = $target->order < $current->order || $current->isLost();
        $recentAiMove = $context->lastAiMoveAt !== null
            && $context->lastAiMoveAt->greaterThan(now()->subHours(self::RECENT_AI_MOVE_HOURS));

        $reason = match (true) {
            $current->locked || $target->locked => self::REASON_LOCKED,
            ! $target->hasCriteria() => self::REASON_NO_CRITERIA,
            $context->forceSuggest => self::REASON_BACKFILL,
            $context->mode !== Pipeline::QUALIFIER_AUTO => self::REASON_MODE_SUGGEST,
            $context->stageSetBy === Opportunity::STAGE_SET_BY_USER => self::REASON_HUMAN_OWNED,
            $context->multipleInPipeline => self::REASON_MULTIPLE_OPPORTUNITIES,
            ! $context->evidenceVerified => self::REASON_UNVERIFIED_EVIDENCE,
            $backward && ! $highConfidence => self::REASON_NEEDS_HIGH_CONFIDENCE,
            $recentAiMove && ! $highConfidence => self::REASON_RECENT_AI_MOVE,
            default => null,
        };

        return $reason === null
            ? PolicyResult::of(LeadQualification::OUTCOME_MOVED)
            : PolicyResult::of(LeadQualification::OUTCOME_SUGGESTED, $reason);
    }
}

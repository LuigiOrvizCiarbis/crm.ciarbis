<?php

namespace App\Services\Ai\LeadQualification;

use App\Events\LeadQualificationUpdated;
use App\Jobs\SendLeadQualificationScoreJob;
use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lo que pasa con las decisiones de la IA después de tomarlas: una persona
 * acepta o rechaza una sugerencia, o corrige un movimiento automático, y
 * cada caso vuelve a Langfuse como score para medir el acierto.
 */
class LeadQualificationReview
{
    /**
     * Hook de Opportunity::saved cuando cambió la etapa: las sugerencias
     * pendientes quedan viejas, y si una persona revierte un movimiento de la
     * IA dentro de la ventana, ese movimiento cuenta como error.
     */
    public function stageChanged(Opportunity $opportunity): void
    {
        LeadQualification::withoutGlobalScopes()->where('opportunity_id', $opportunity->id)->pending()
            ->update(['suggestion_status' => LeadQualification::SUGGESTION_EXPIRED]);

        $previousSetAt = $opportunity->getOriginal('stage_set_at');
        $correctsAi = $opportunity->stage_set_by === Opportunity::STAGE_SET_BY_USER
            && $opportunity->getOriginal('stage_set_by') === Opportunity::STAGE_SET_BY_AI
            && $previousSetAt !== null
            && $previousSetAt->greaterThan(now()->subHours(LeadQualification::CORRECTION_WINDOW_HOURS));

        if (! $correctsAi) {
            return;
        }

        $moved = LeadQualification::withoutGlobalScopes()
            ->where('opportunity_id', $opportunity->id)
            ->where('outcome', LeadQualification::OUTCOME_MOVED)
            ->whereNull('corrected_at')
            ->latest('id')
            ->first();

        if ($moved !== null) {
            $moved->update(['corrected_at' => now()]);
            SendLeadQualificationScoreJob::dispatch($moved)->afterCommit();
        }
    }

    /** `$saleValue`: el monto que pidió el front al aceptar hacia una etapa Ganado, como al mover a mano. */
    public function accept(LeadQualification $qualification, User $user, ?float $saleValue = null): void
    {
        DB::transaction(function () use ($qualification, $user, $saleValue): void {
            $qualification->update([
                'suggestion_status' => LeadQualification::SUGGESTION_ACCEPTED,
                'reviewed_by' => $user->id,
                'reviewed_at' => now(),
            ]);

            $qualification->opportunity->moveToStage(
                PipelineStage::findOrFail($qualification->to_stage_id),
                $saleValue,
                Opportunity::STAGE_SET_BY_AI_ACCEPTED,
            );
        });

        SendLeadQualificationScoreJob::dispatch($qualification)->afterCommit();
        broadcast(new LeadQualificationUpdated($qualification->opportunity->fresh(), null));
    }

    public function reject(LeadQualification $qualification, User $user): void
    {
        $qualification->update([
            'suggestion_status' => LeadQualification::SUGGESTION_REJECTED,
            'reviewed_by' => $user->id,
            'reviewed_at' => now(),
        ]);

        SendLeadQualificationScoreJob::dispatch($qualification)->afterCommit();
        broadcast(new LeadQualificationUpdated($qualification->opportunity, null));
    }

    public function expireForPipeline(int $pipelineId): int
    {
        return LeadQualification::withoutGlobalScopes()->where('pipeline_id', $pipelineId)->pending()
            ->update(['suggestion_status' => LeadQualification::SUGGESTION_EXPIRED]);
    }

    public function expireForStage(int $stageId): int
    {
        return LeadQualification::withoutGlobalScopes()->where('to_stage_id', $stageId)->pending()
            ->update(['suggestion_status' => LeadQualification::SUGGESTION_EXPIRED]);
    }

    public function expireStale(): int
    {
        return LeadQualification::withoutGlobalScopes()->pending()
            ->where('created_at', '<', now()->subDays(LeadQualification::SUGGESTION_TTL_DAYS))
            ->update(['suggestion_status' => LeadQualification::SUGGESTION_EXPIRED]);
    }
}

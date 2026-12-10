<?php

namespace App\Services\Ai\LeadQualification;

use App\Models\LeadQualification;
use Illuminate\Support\Facades\DB;

/**
 * Cuánto acierta la IA en un embudo: sugerencias aceptadas sobre revisadas y
 * movimientos automáticos que una persona tuvo que corregir.
 */
class LeadQualifierStats
{
    private const WINDOW_DAYS = 90;

    /** @return array{reviewed: int, accepted: int, rejected: int, pending: int, auto_moves: int, corrected: int, accept_rate: ?float, auto_min_reviewed: int, auto_min_accept_rate: float, ready_for_auto: bool} */
    public function forPipeline(int $pipelineId): array
    {
        $row = LeadQualification::withoutGlobalScopes()
            ->where('pipeline_id', $pipelineId)
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->select([
                DB::raw("SUM(CASE WHEN suggestion_status = 'accepted' THEN 1 ELSE 0 END) AS accepted"),
                DB::raw("SUM(CASE WHEN suggestion_status = 'rejected' THEN 1 ELSE 0 END) AS rejected"),
                DB::raw("SUM(CASE WHEN suggestion_status = 'pending' THEN 1 ELSE 0 END) AS pending"),
                DB::raw("SUM(CASE WHEN outcome = 'moved' THEN 1 ELSE 0 END) AS auto_moves"),
                DB::raw('SUM(CASE WHEN corrected_at IS NOT NULL THEN 1 ELSE 0 END) AS corrected'),
            ])
            ->first();

        $accepted = (int) $row?->accepted;
        $rejected = (int) $row?->rejected;
        $reviewed = $accepted + $rejected;
        $acceptRate = $reviewed > 0 ? round($accepted / $reviewed, 3) : null;
        // El front muestra cuánto falta para Automático con los mismos umbrales.
        $minReviewed = (int) config('services.ai.qualifier.auto_min_reviewed', 40);
        $minAcceptRate = (float) config('services.ai.qualifier.auto_min_accept_rate', 0.9);

        return [
            'reviewed' => $reviewed,
            'accepted' => $accepted,
            'rejected' => $rejected,
            'pending' => (int) $row?->pending,
            'auto_moves' => (int) $row?->auto_moves,
            'corrected' => (int) $row?->corrected,
            'accept_rate' => $acceptRate,
            'auto_min_reviewed' => $minReviewed,
            'auto_min_accept_rate' => $minAcceptRate,
            'ready_for_auto' => $reviewed >= $minReviewed && $acceptRate !== null && $acceptRate >= $minAcceptRate,
        ];
    }
}

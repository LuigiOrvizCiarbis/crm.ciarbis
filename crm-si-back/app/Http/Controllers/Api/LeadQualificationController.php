<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeadQualification;
use App\Services\Ai\LeadQualification\LeadQualificationReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Una persona acepta o rechaza la etapa que sugirió el calificador de IA. */
class LeadQualificationController extends Controller
{
    public function __construct(private LeadQualificationReview $review) {}

    public function accept(Request $request, string $id): JsonResponse
    {
        $qualification = $this->pendingFor($id);
        if ($qualification instanceof JsonResponse) {
            return $qualification;
        }

        $this->review->accept($qualification, $request->user());

        return $this->opportunityResponse($qualification);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $qualification = $this->pendingFor($id);
        if ($qualification instanceof JsonResponse) {
            return $qualification;
        }

        $this->review->reject($qualification, $request->user());

        return $this->opportunityResponse($qualification);
    }

    private function pendingFor(string $id): LeadQualification|JsonResponse
    {
        $qualification = LeadQualification::with('opportunity')->findOrFail($id);
        $this->authorize('changeStage', $qualification->opportunity);

        if (! $qualification->isPending()) {
            return response()->json([
                'code' => 'suggestion_not_pending',
                'message' => 'La sugerencia ya no está vigente.',
            ], 409);
        }

        return $qualification;
    }

    private function opportunityResponse(LeadQualification $qualification): JsonResponse
    {
        return response()->json(['data' => [
            'opportunity_id' => $qualification->opportunity_id,
            'pipeline_stage_id' => $qualification->opportunity->fresh()->pipeline_stage_id,
            'suggestion_status' => $qualification->suggestion_status,
        ]]);
    }
}

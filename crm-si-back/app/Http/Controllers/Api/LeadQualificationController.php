<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Services\Ai\LeadQualification\LeadQualificationReview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** La cola de sugerencias del calificador de IA y su revisión: aceptar o rechazar. */
class LeadQualificationController extends Controller
{
    private const MAX_PER_PAGE = 100;

    public function __construct(private LeadQualificationReview $review) {}

    /** Sugerencias pendientes de las oportunidades que el usuario ve, las más viejas primero: vencen antes. */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Opportunity::class);
        $validated = $request->validate([
            'pipeline_id' => ['sometimes', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
        ]);

        $page = LeadQualification::query()
            ->pending()
            // Como las listas de contactos y chats: las archivadas no se revisan.
            ->whereHas('opportunity', fn (Builder $query) => $query->listedFor($request->user()))
            ->when(isset($validated['pipeline_id']), fn (Builder $query) => $query->where('pipeline_id', $validated['pipeline_id']))
            ->with([
                'toStage:id,name,outcome',
                'opportunity:id,title,value,status,contact_id,conversation_id,pipeline_id,pipeline_stage_id',
                'opportunity.contact:id,name,avatar_path',
                'opportunity.pipelineStage:id,name,color',
            ])
            ->oldest('id')
            ->paginate($validated['per_page'] ?? self::MAX_PER_PAGE);

        return response()->json([
            'data' => collect($page->items())->map(fn (LeadQualification $suggestion) => [
                ...$suggestion->suggestionPayload(),
                'opportunity' => $suggestion->opportunity,
            ]),
            'meta' => ['total' => $page->total()],
        ]);
    }

    public function accept(Request $request, string $id): JsonResponse
    {
        $qualification = $this->pendingFor($id);
        if ($qualification instanceof JsonResponse) {
            return $qualification;
        }

        // Como al mover a mano hacia Ganado: el monto entra en el mismo guardado y sólo si falta.
        $validated = $request->validate(['sale_value' => ['sometimes', 'nullable', 'numeric', 'min:0']]);
        $saleValue = isset($validated['sale_value']) ? (float) $validated['sale_value'] : null;
        if ($saleValue !== null) {
            $this->authorize('update', $qualification->opportunity);
        }

        $this->review->accept($qualification, $request->user(), $saleValue);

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
        $opportunity = $qualification->opportunity->fresh();

        return response()->json(['data' => [
            'opportunity_id' => $qualification->opportunity_id,
            'pipeline_stage_id' => $opportunity->pipeline_stage_id,
            // Aceptar hacia una etapa Ganado/Perdido cierra la oportunidad.
            'status' => $opportunity->status,
            'value' => $opportunity->value,
            'suggestion_status' => $qualification->suggestion_status,
        ]]);
    }
}

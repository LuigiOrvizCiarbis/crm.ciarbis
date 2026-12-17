<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Services\Ai\LeadQualification\LeadQualificationReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class PipelineStageController extends Controller
{
    public function index(Request $request): Collection
    {
        $this->authorize('viewAny', PipelineStage::class);

        $query = PipelineStage::query()->orderBy('sort_order', 'asc');
        if ($request->filled('pipeline_id')) {
            $query->where('pipeline_id', $request->integer('pipeline_id'));
        } else {
            $query->whereHas('pipeline', fn ($builder) => $builder->where('is_default', true));
        }

        return $query->get();
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', PipelineStage::class);

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'pipeline_id' => ['sometimes', 'integer', Rule::exists('pipelines', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'color' => ['sometimes', 'string', 'regex:/^#([0-9A-Fa-f]{6})$/'],
            'win_probability' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'outcome' => ['sometimes', 'nullable', Rule::in([PipelineStage::OUTCOME_WON, PipelineStage::OUTCOME_LOST])],
            'ai_criteria' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'ai_locked' => ['sometimes', 'boolean'],
        ]);

        // Sin pipeline_id explícito la etapa va al pipeline predeterminado.
        $pipelineId = $validated['pipeline_id'] ?? Pipeline::defaultFor($request->user()->tenant_id)->id;
        $maxOrder = PipelineStage::where('pipeline_id', $pipelineId)->max('sort_order') ?? 0;

        $stage = PipelineStage::create([
            'name' => $validated['name'],
            'pipeline_id' => $pipelineId,
            'color' => $validated['color'] ?? '#3B82F6',
            'sort_order' => $maxOrder + 1,
            'win_probability' => $validated['win_probability'] ?? null,
            'outcome' => $validated['outcome'] ?? null,
            'ai_criteria' => $validated['ai_criteria'] ?? null,
            // Sin valor explícito decide el modelo (una etapa ganada nace bloqueada).
            ...array_key_exists('ai_locked', $validated) ? ['ai_locked' => $validated['ai_locked']] : [],
        ]);

        return response()->json($stage, 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $stage = PipelineStage::findOrFail($id);

        $this->authorize('update', $stage);

        $validated = $request->validate([
            'name' => 'sometimes|string|max:255',
            'color' => ['sometimes', 'string', 'regex:/^#([0-9A-Fa-f]{6})$/'],
            'sort_order' => 'sometimes|integer',
            'win_probability' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'outcome' => ['sometimes', 'nullable', Rule::in([PipelineStage::OUTCOME_WON, PipelineStage::OUTCOME_LOST])],
            'ai_criteria' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'ai_locked' => ['sometimes', 'boolean'],
        ]);

        // Un nombre elegido por el usuario gana sobre la plantilla mensual. El
        // frontend manda solo los campos que cambiaron, así que un cambio de
        // color no arrastra un nombre viejo que corte la plantilla.
        if (array_key_exists('name', $validated) && $validated['name'] !== $stage->name) {
            $validated['name_template'] = null;
        }

        // Pasar a ganada bloquea la etapa para la IA, salvo que el mismo
        // pedido diga explícitamente lo contrario.
        $becomesWon = ($validated['outcome'] ?? null) === PipelineStage::OUTCOME_WON && $stage->outcome !== PipelineStage::OUTCOME_WON;
        if ($becomesWon && ! array_key_exists('ai_locked', $validated)) {
            $validated['ai_locked'] = true;
        }

        $stage->update($validated);

        return response()->json($stage);
    }

    public function destroy(string $id): Response|JsonResponse
    {
        $stage = PipelineStage::findOrFail($id);

        $this->authorize('delete', $stage);

        // El predeterminado no puede quedar sin etapas: los chats nuevos entran en la primera.
        if ($stage->pipeline?->is_default && $stage->pipeline->stages()->count() <= 1) {
            return response()->json(['message' => 'El pipeline predeterminado necesita al menos una etapa.'], 422);
        }

        app(LeadQualificationReview::class)->expireForStage($stage->id);
        $stage->delete();

        return response()->noContent();
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->authorize('reorder', PipelineStage::class);

        $request->validate([
            'pipeline_id' => ['sometimes', 'integer', Rule::exists('pipelines', 'id')->where('tenant_id', $request->user()->tenant_id)],
            'stages' => 'required|array',
            'stages.*.id' => ['required', Rule::exists('pipeline_stages', 'id')->where(fn ($query) => $query
                ->where('tenant_id', $request->user()->tenant_id)
                ->when($request->filled('pipeline_id'), fn ($query) => $query->where('pipeline_id', $request->integer('pipeline_id'))))],
            'stages.*.sort_order' => 'required|integer',
        ]);

        foreach ($request->stages as $item) {
            PipelineStage::where('id', $item['id'])->update(['sort_order' => $item['sort_order']]);
        }

        return response()->json(['message' => 'Orden actualizado']);
    }
}

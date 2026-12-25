<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Ai\LeadQualification\LeadQualificationReview;
use App\Services\Ai\LeadQualification\LeadQualifierEligibility;
use App\Services\Ai\LeadQualification\LeadQualifierStats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PipelineController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Pipeline::class);

        return response()->json(Pipeline::withCount($this->counts())->orderByDesc('is_default')->orderBy('id')->get());
    }

    /**
     * won_stages_count: sin etapa Ganado ninguna oportunidad del embudo se
     * cierra como ganada (ni convierte en cliente); la configuración lo avisa.
     *
     * @return array<int|string, mixed>
     */
    private function counts(): array
    {
        return [
            'opportunities',
            'stages as won_stages_count' => fn ($query) => $query->where('outcome', PipelineStage::OUTCOME_WON),
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Pipeline::class);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('pipelines')->where('tenant_id', $request->user()->tenant_id)],
            'is_default' => ['sometimes', 'boolean'],
            'converts_to_customer' => ['sometimes', 'boolean'],
            // Etapas iniciales (copia de otro pipeline o plantilla), en orden.
            'stages' => ['sometimes', 'array', 'max:30'],
            'stages.*.name' => ['required', 'string', 'max:255', 'distinct'],
            'stages.*.color' => ['sometimes', 'string', 'regex:/^#([0-9A-Fa-f]{6})$/'],
            'stages.*.outcome' => ['sometimes', 'nullable', Rule::in([PipelineStage::OUTCOME_WON, PipelineStage::OUTCOME_LOST])],
        ], [
            'name.unique' => 'Ya existe un pipeline con ese nombre.',
            'stages.*.name.distinct' => 'Hay etapas con el mismo nombre.',
        ]);

        if (($validated['is_default'] ?? false) === true && empty($validated['stages'])) {
            return response()->json(['message' => 'Agregale al menos una etapa antes de hacerlo predeterminado: los chats nuevos entran en su primera etapa.'], 422);
        }

        if (($validated['is_default'] ?? false) === true && ($blocked = $this->blockDefaultSwitch())) {
            return $blocked;
        }

        $pipeline = DB::transaction(function () use ($validated): Pipeline {
            $isDefault = $validated['is_default'] ?? ! Pipeline::exists();
            if ($isDefault) {
                Pipeline::query()->update(['is_default' => false]);
            }

            // Sin indicación, solo el predeterminado convierte en cliente: un
            // embudo nuevo suele ser de reclamos o postventa.
            $pipeline = Pipeline::create([
                'name' => $validated['name'],
                'is_default' => $isDefault,
                'converts_to_customer' => $validated['converts_to_customer'] ?? $isDefault,
            ]);

            // El resultado viaja con la copia: sin él, copiar un embudo dejaba
            // al nuevo sin etapa Ganado. Una etapa ganada queda bloqueada para
            // la IA, igual que al marcarla en PipelineStageController.
            foreach (array_values($validated['stages'] ?? []) as $index => $stage) {
                $outcome = $stage['outcome'] ?? null;
                $pipeline->stages()->create([
                    'tenant_id' => $pipeline->tenant_id,
                    'name' => $stage['name'],
                    'color' => $stage['color'] ?? '#3B82F6',
                    'sort_order' => $index + 1,
                    'is_default' => $index === 0,
                    'outcome' => $outcome,
                    'ai_locked' => $outcome === PipelineStage::OUTCOME_WON,
                ]);
            }

            return $pipeline;
        });

        // fresh(): create() no trae los defaults de la base (post_sale_days, modo de IA) y el front tipa la respuesta con ellos.
        return response()->json($pipeline->fresh()->loadCount([...$this->counts(), 'stages']), 201);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $this->authorize('update', $pipeline);
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('pipelines')->where('tenant_id', $request->user()->tenant_id)->ignore($pipeline->id)],
            'is_default' => ['sometimes', 'boolean'],
            'converts_to_customer' => ['sometimes', 'boolean'],
            'post_sale_days' => ['sometimes', 'integer', 'min:0', 'max:365'],
            'ai_qualifier_mode' => ['sometimes', 'nullable', Rule::in([Pipeline::QUALIFIER_SUGGEST, Pipeline::QUALIFIER_AUTO])],
            'ai_qualifier_context' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'acknowledge_unvalidated' => ['sometimes', 'boolean'],
        ], [
            'name.unique' => 'Ya existe un pipeline con ese nombre.',
        ]);

        if ($pipeline->is_default && ($validated['is_default'] ?? true) === false) {
            return response()->json(['message' => 'Elegí otro pipeline como predeterminado en lugar de desmarcar este.'], 422);
        }

        $promoting = ! $pipeline->is_default && ($validated['is_default'] ?? false) === true;

        if ($promoting && $pipeline->stages()->doesntExist()) {
            return response()->json(['message' => 'Agregale al menos una etapa antes de hacerlo predeterminado: los chats nuevos entran en su primera etapa.'], 422);
        }

        if ($promoting && ($blocked = $this->blockDefaultSwitch())) {
            return $blocked;
        }

        $qualifier = $this->qualifierChanges($pipeline, $validated, $request->user());
        if ($qualifier instanceof JsonResponse) {
            return $qualifier;
        }
        unset($validated['acknowledge_unvalidated']);

        // Igual que al crearlo: sin indicación, el predeterminado convierte en
        // cliente. El anterior conserva su opción: puede seguir siendo de ventas.
        if ($promoting) {
            $validated['converts_to_customer'] ??= true;
        }

        DB::transaction(function () use ($pipeline, $validated, $qualifier): void {
            if (($validated['is_default'] ?? false) === true) {
                Pipeline::query()->whereKeyNot($pipeline->id)->update(['is_default' => false]);
                if (! $pipeline->is_default) {
                    $this->reconcileChatStages($pipeline);
                }
            }
            $pipeline->update([...$validated, ...$qualifier]);

            // Apagar la IA deja sin efecto lo que había sugerido.
            if ($pipeline->wasChanged('ai_qualifier_mode') && $pipeline->ai_qualifier_mode === null) {
                app(LeadQualificationReview::class)->expireForPipeline($pipeline->id);
            }
        });

        return response()->json($pipeline->fresh()->loadCount($this->counts()));
    }

    /**
     * Activar el calificador exige que esté disponible para el tenant. Pasar a
     * automático sin haber cumplido la meta de acierto exige que el admin lo
     * confirme explícitamente; quién lo activó y si estaba validado queda
     * registrado.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>|JsonResponse Columnas extra a guardar.
     */
    private function qualifierChanges(Pipeline $pipeline, array $validated, User $user): array|JsonResponse
    {
        $mode = $validated['ai_qualifier_mode'] ?? null;
        if (! array_key_exists('ai_qualifier_mode', $validated) || $mode === null || $mode === $pipeline->ai_qualifier_mode) {
            return [];
        }

        if (! app(LeadQualifierEligibility::class)->available((int) $pipeline->tenant_id)) {
            return response()->json(['code' => 'qualifier_unavailable', 'message' => 'La calificación con IA todavía no está disponible para este espacio.'], 422);
        }

        if ($mode !== Pipeline::QUALIFIER_AUTO) {
            return [];
        }

        $validatedByStats = app(LeadQualifierStats::class)->forPipeline($pipeline->id)['ready_for_auto'];
        if (! $validatedByStats && ! ($validated['acknowledge_unvalidated'] ?? false)) {
            return response()->json([
                'code' => 'qualifier_not_validated',
                'message' => 'La IA todavía no fue validada en este embudo: va a mover leads sin revisión. Confirmá para activarlo igual.',
            ], 422);
        }

        return [
            'ai_qualifier_auto_enabled_by' => $user->id,
            'ai_qualifier_auto_enabled_at' => now(),
            'ai_qualifier_auto_validated' => $validatedByStats,
        ];
    }

    public function destroy(string $id): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $this->authorize('delete', $pipeline);

        if ($pipeline->opportunities()->exists()) {
            return response()->json(['message' => 'Mové las oportunidades a otro pipeline antes de eliminarlo.'], 422);
        }

        if ($pipeline->is_default) {
            return response()->json(['message' => 'Elegí otro pipeline predeterminado antes de eliminar este.'], 422);
        }

        // Borrar el pipeline borra sus etapas, y los chats que estaban en
        // ellas quedarían sin etapa (nullOnDelete).
        $chats = $this->conversationsInStagesOf($pipeline);
        if ($chats > 0) {
            return response()->json(['message' => "Hay {$chats} chats en etapas de este pipeline. Cambiales la etapa antes de eliminarlo."], 422);
        }

        $pipeline->delete();

        return response()->json(['message' => 'Pipeline eliminado']);
    }

    private function conversationsInStagesOf(Pipeline $pipeline): int
    {
        return Conversation::whereIn('pipeline_stage_id', $pipeline->stages()->select('id'))->count();
    }

    /**
     * La etapa del chat siempre es del pipeline predeterminado: cambiarlo con
     * chats ya ubicados los dejaría apuntando a etapas de otro pipeline (fuera
     * del selector, del dashboard y de la sincronización con oportunidades).
     */
    private function blockDefaultSwitch(): ?JsonResponse
    {
        $current = Pipeline::where('is_default', true)->first();
        $chats = $current ? $this->conversationsInStagesOf($current) : 0;

        if ($chats === 0) {
            return null;
        }

        return response()->json([
            'message' => "No se puede cambiar el pipeline predeterminado: {$chats} chats tienen su etapa en «{$current->name}», y la etapa de un chat siempre pertenece al predeterminado.",
        ], 422);
    }

    /**
     * Al pasar a predeterminado, los chats sin etapa con oportunidades en este
     * pipeline toman la etapa de la más reciente (misma regla que el hook de
     * Opportunity). Update masivo a propósito: no dispara stage_changed, es
     * una reconciliación de datos y no debe lanzar automatizaciones en masa.
     */
    private function reconcileChatStages(Pipeline $pipeline): void
    {
        $latestByConversation = Opportunity::query()
            ->where('pipeline_id', $pipeline->id)
            ->whereNotNull('pipeline_stage_id')
            ->whereIn('conversation_id', Conversation::whereNull('pipeline_stage_id')->select('id'))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->get(['conversation_id', 'pipeline_stage_id'])
            ->keyBy('conversation_id');

        foreach ($latestByConversation->groupBy('pipeline_stage_id') as $stageId => $opportunities) {
            Conversation::whereIn('id', $opportunities->pluck('conversation_id'))
                ->whereNull('pipeline_stage_id')
                ->update(['pipeline_stage_id' => $stageId]);
        }
    }
}

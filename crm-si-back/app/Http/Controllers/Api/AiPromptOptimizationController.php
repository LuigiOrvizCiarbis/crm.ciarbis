<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\PromptOptimizationException;
use App\Http\Controllers\Controller;
use App\Models\PromptOptimizationRun;
use App\Services\Ai\PromptOptimization\PromptOptimizationEvidence;
use App\Services\Ai\PromptOptimization\PromptOptimizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Optimizar prompt" en Configuración IA: estado del botón, pedido de
 * sugerencias y aplicación de las que el cliente acepta.
 */
class AiPromptOptimizationController extends Controller
{
    public function show(Request $request, PromptOptimizationService $service): JsonResponse
    {
        $user = $request->user();
        if (! $user?->can('ai_config.view') && ! $user?->can('ai_config.manage')) {
            abort(403);
        }

        $status = $service->status((int) $user->tenant_id);

        return response()->json(['data' => [
            'min_replies_with_signals' => PromptOptimizationEvidence::MIN_REPLIES_WITH_SIGNALS,
            'window_days' => PromptOptimizationEvidence::WINDOW_DAYS,
            'replies_with_signals' => $status['replies_with_signals'],
            'blocked_reason' => $status['blocked_reason'],
            'next_available_at' => $status['next_available_at'],
            'latest_run' => $status['latest_run'] ? $this->transform($status['latest_run']) : null,
        ]]);
    }

    public function store(Request $request, PromptOptimizationService $service): JsonResponse
    {
        $user = $request->user();
        if (! $user?->can('ai_config.manage')) {
            abort(403);
        }

        try {
            $run = $service->start($user);
        } catch (PromptOptimizationException $e) {
            return $this->error($e);
        }

        return response()->json(['data' => $this->transform($run)], 202);
    }

    public function apply(Request $request, PromptOptimizationRun $run, PromptOptimizationService $service): JsonResponse
    {
        $user = $request->user();
        if (! $user?->can('ai_config.manage')) {
            abort(403);
        }

        $validated = $request->validate([
            'accepted' => ['present', 'array', 'max:20'],
            'accepted.*' => ['string', 'max:10'],
        ]);

        try {
            $prompt = $service->apply($run, array_values($validated['accepted']));
        } catch (PromptOptimizationException $e) {
            return $this->error($e);
        }

        return response()->json(['data' => [
            'system_prompt' => $prompt,
            'run' => $this->transform($run->fresh()),
        ]]);
    }

    private function error(PromptOptimizationException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'code' => $e->errorCode], $e->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(PromptOptimizationRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status->value,
            'error' => $run->error,
            'replies_with_signals' => $run->replies_with_signals,
            'suggestions' => $run->suggestions ?? [],
            'created_at' => $run->created_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'reviewed_at' => $run->reviewed_at?->toIso8601String(),
        ];
    }
}

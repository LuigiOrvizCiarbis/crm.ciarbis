<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessConversationBulkOperationJob;
use App\Models\ConversationBulkOperation;
use App\Models\User;
use App\Services\ConversationBulk\ConversationBulkAction;
use App\Services\ConversationBulk\ConversationBulkActions;
use App\Services\ConversationBulk\ConversationBulkRunner;
use App\Services\ConversationBulk\ConversationBulkTarget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;

/**
 * Acciones en lote sobre chats, sobre los tildados o sobre todos los que
 * coinciden con los filtros. Hasta SYNC_LIMIT chats responde con el resultado;
 * más van a un job y responde 202 con la operación para seguir su avance.
 */
class ConversationBulkController extends Controller
{
    public function __construct(
        private ConversationBulkActions $actions,
        private ConversationBulkRunner $runner,
    ) {}

    public function store(Request $request, string $action): JsonResponse
    {
        $user = $request->user();
        $handler = $this->actions->make($action);
        $actionRules = $handler->rules($user);
        $validated = $request->validate([...ConversationBulkTarget::rules(), ...$actionRules]);

        $target = ConversationBulkTarget::fromValidated($validated);
        $params = Arr::only($validated, array_keys($actionRules));
        $count = $this->runner->count($user, $target);

        $rejection = $handler->precheck($user, $target, $this->runner->query($user, $target), $count, $params);
        if ($rejection !== null) {
            return response()->json(['message' => $rejection], 422);
        }

        if ($count > ConversationBulkRunner::SYNC_LIMIT) {
            return $this->enqueue($user, $action, $target, $params, $count);
        }

        return response()->json($this->runNow($user, $handler, $target, $params));
    }

    public function show(Request $request, int $operation): JsonResponse
    {
        $found = ConversationBulkOperation::query()
            ->where('user_id', $request->user()->id)
            ->findOrFail($operation);

        return response()->json(['data' => $found->payload()]);
    }

    /** La operación en curso del usuario, para retomar su avance al recargar. */
    public function active(Request $request): JsonResponse
    {
        ConversationBulkOperation::expireStale($request->user()->id);
        $operation = ConversationBulkOperation::query()
            ->where('user_id', $request->user()->id)
            ->active()
            ->latest('id')
            ->first();

        return response()->json(['data' => $operation?->payload()]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function runNow(User $user, ConversationBulkAction $handler, ConversationBulkTarget $target, array $params): array
    {
        $state = $this->runner->initialState();
        $this->runner->run($user, $target, $handler, $params, $state);

        return $this->runner->summary($target, $handler, $params, $state);
    }

    /**
     * Una sola operación grande a la vez por usuario: dos en paralelo sobre
     * miles de chats competirían por las mismas filas.
     *
     * @param  array<string, mixed>  $params
     */
    private function enqueue(User $user, string $action, ConversationBulkTarget $target, array $params, int $count): JsonResponse
    {
        $operation = Cache::lock("conversation-bulk-operation:{$user->id}", 10)->block(5, function () use ($user, $action, $target, $params, $count) {
            ConversationBulkOperation::expireStale($user->id);
            if (ConversationBulkOperation::query()->where('user_id', $user->id)->active()->exists()) {
                return null;
            }

            return ConversationBulkOperation::create([
                'tenant_id' => $user->tenant_id,
                'user_id' => $user->id,
                'action' => $action,
                'params' => $params,
                'target' => $target->toArray(),
                'status' => 'queued',
                'total' => $count,
                'state' => $this->runner->initialState(),
            ]);
        });

        if ($operation === null) {
            return response()->json(['message' => 'Esperá a que termine la acción anterior.'], 409);
        }

        // Sin el job en la cola nadie la terminaría: queda fallida en vez de bloquear al usuario.
        try {
            Bus::dispatch(new ProcessConversationBulkOperationJob($operation->id));
        } catch (\Throwable $exception) {
            $operation->update(['status' => 'failed', 'error' => 'No se pudo poner en cola la acción.', 'finished_at' => now()]);

            throw $exception;
        }

        return response()->json(['operation' => $operation->refresh()->payload()], 202);
    }
}

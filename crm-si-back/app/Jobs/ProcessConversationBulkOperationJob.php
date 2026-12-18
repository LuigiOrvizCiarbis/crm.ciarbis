<?php

namespace App\Jobs;

use App\Events\ConversationBulkOperationUpdated;
use App\Models\ConversationBulkOperation;
use App\Models\User;
use App\Services\ConversationBulk\ConversationBulkActions;
use App\Services\ConversationBulk\ConversationBulkRunner;
use App\Services\ConversationBulk\ConversationBulkTarget;
use App\Support\WorkspaceMembers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Aplica una acción en lote encolada. Trabaja hasta un tope de tiempo (el
 * worker corta a los 180 s) y, si quedan chats, se vuelve a encolar desde
 * donde quedó.
 */
class ProcessConversationBulkOperationJob implements ShouldQueue
{
    use Queueable;

    private const TIME_BUDGET_SECONDS = 120;

    /** Un reintento aplicaría dos veces lo que ya se hizo antes de fallar. */
    public int $tries = 1;

    public int $timeout = 170;

    public function __construct(public int $operationId) {}

    public function handle(ConversationBulkRunner $runner, ConversationBulkActions $actions, WorkspaceMembers $members): void
    {
        $operation = $this->claim();
        if ($operation === null) {
            return;
        }

        $user = $members->get($operation->tenant_id, [(int) $operation->user_id])->first();
        if ($user === null) {
            $this->finish($operation, 'failed', error: 'Quien pidió la acción ya no pertenece al workspace.');

            return;
        }

        $this->actingAs($user, fn () => $members->withinTeam(
            $operation->tenant_id,
            fn () => $this->process($operation, $user, $runner, $actions),
        ));
    }

    public function failed(\Throwable $exception): void
    {
        $operation = ConversationBulkOperation::withoutGlobalScopes()->active()->find($this->operationId);
        if ($operation !== null) {
            $this->finish($operation, 'failed', error: 'No se pudo completar la acción.');
        }
    }

    /** La primera corrida la toma de la cola; las siguientes siguen la que está en proceso. */
    private function claim(): ?ConversationBulkOperation
    {
        $operation = ConversationBulkOperation::withoutGlobalScopes()->active()->find($this->operationId);
        if ($operation === null || $operation->status === 'processing') {
            return $operation;
        }

        $claimed = ConversationBulkOperation::withoutGlobalScopes()
            ->whereKey($operation->id)
            ->where('status', 'queued')
            ->update(['status' => 'processing', 'started_at' => now(), 'updated_at' => now()]);

        return $claimed === 1 ? $operation->refresh() : null;
    }

    private function process(ConversationBulkOperation $operation, User $user, ConversationBulkRunner $runner, ConversationBulkActions $actions): void
    {
        $target = ConversationBulkTarget::fromArray($operation->target);
        $action = $actions->make($operation->action);
        $state = $operation->state;

        try {
            $finished = $runner->run(
                $user,
                $target,
                $action,
                $operation->params,
                $state,
                onChunk: fn (array $progress) => $this->saveProgress($operation, $progress),
                deadline: microtime(true) + self::TIME_BUDGET_SECONDS,
            );
        } catch (\Throwable $exception) {
            Log::error('Conversation bulk operation failed', ['operation_id' => $operation->id, 'exception' => $exception]);
            $this->finish($operation, 'failed', error: 'No se pudo completar la acción.');

            return;
        }

        if (! $finished) {
            self::dispatch($operation->id);

            return;
        }

        $this->finish($operation, 'completed', result: $runner->summary($target, $action, $operation->params, $state));
    }

    /** @param  array<string, mixed>  $state */
    private function saveProgress(ConversationBulkOperation $operation, array $state): void
    {
        $operation->update(['state' => $state, 'processed' => $state['seen']]);
        $this->notify($operation);
    }

    /** @param  array<string, mixed>|null  $result */
    private function finish(ConversationBulkOperation $operation, string $status, ?array $result = null, ?string $error = null): void
    {
        $operation->update(['status' => $status, 'result' => $result, 'error' => $error, 'finished_at' => now()]);
        $this->notify($operation);
    }

    /**
     * El aviso por websocket sólo adelanta lo que ya quedó guardado (el front
     * también lo consulta): si Reverb no responde, la acción sigue igual.
     * `event()` y no `broadcast()`: este envía al destruirse el objeto, ya
     * fuera de `rescue`.
     */
    private function notify(ConversationBulkOperation $operation): void
    {
        rescue(fn () => event(new ConversationBulkOperationUpdated($operation)));
    }

    /**
     * Las policies y el scope de tenant leen el usuario autenticado, que en un
     * worker no existe; se restaura después para no filtrarlo al próximo job.
     */
    private function actingAs(User $user, callable $callback): void
    {
        $guard = Auth::guard();
        $previous = $guard->hasUser() ? $guard->user() : null;
        $guard->setUser($user);

        try {
            $callback();
        } finally {
            $previous !== null ? $guard->setUser($previous) : $guard->forgetUser();
        }
    }
}

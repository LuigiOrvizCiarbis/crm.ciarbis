<?php

namespace App\Services\ConversationBulk;

use App\Models\User;
use App\Services\ConversationListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Resuelve el objetivo de una acción en lote y la aplica por tramos. */
class ConversationBulkRunner
{
    /** Hasta acá se aplica en el request; más chats van a un job. */
    public const SYNC_LIMIT = 500;

    private const CHUNK = 200;

    public function __construct(private ConversationListQuery $listQuery) {}

    public function query(User $user, ConversationBulkTarget $target): Builder
    {
        return $target->query($user, $this->listQuery);
    }

    /** Los tildados cuentan todos (los ajenos serán fallidos); "todos" son los que coinciden hoy. */
    public function count(User $user, ConversationBulkTarget $target): int
    {
        return $target->ids !== null ? count($target->ids) : $this->query($user, $target)->count();
    }

    /** @return array<string, mixed> */
    public function initialState(): array
    {
        return ['cursor' => 0, 'seen' => 0, 'ok' => 0];
    }

    /**
     * Aplica desde `$state['cursor']` en orden de id. Con `$deadline` corta al
     * pasarlo y deja el cursor donde seguir: los chats que salen del filtro al
     * aplicarse (p. ej. archivar en la bandeja) no corren los tramos.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $state
     * @param  (callable(array<string, mixed>): void)|null  $onChunk
     * @return bool true si no quedan chats
     */
    public function run(
        User $user,
        ConversationBulkTarget $target,
        ConversationBulkAction $action,
        array $params,
        array &$state,
        ?callable $onChunk = null,
        ?float $deadline = null,
    ): bool {
        $query = $this->query($user, $target)->where('conversations.id', '>', $state['cursor']);
        $action->prepare($query);

        $finished = true;
        $query->chunkById(self::CHUNK, function (Collection $conversations) use ($user, $action, $params, &$state, $onChunk, $deadline, &$finished) {
            $state['ok'] += $action->apply($user, $conversations, $params, $state);
            $state['seen'] += $conversations->count();
            $state['cursor'] = $conversations->last()->id;

            if ($onChunk !== null) {
                $onChunk($state);
            }

            // Un tramo incompleto es el último: no queda nada para otra corrida.
            if ($conversations->count() === self::CHUNK && $deadline !== null && microtime(true) >= $deadline) {
                $finished = false;

                return false;
            }
        }, 'conversations.id', 'id');

        return $finished;
    }

    /**
     * La respuesta de la acción. Fallidos: los que no se pudieron aplicar y,
     * entre los tildados, los que no existen o son de otro workspace.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function summary(ConversationBulkTarget $target, ConversationBulkAction $action, array $params, array $state): array
    {
        $missing = $target->ids !== null ? max(0, count($target->ids) - $state['seen']) : 0;

        return [
            $action->successKey() => $state['ok'],
            'failed' => $state['seen'] - $state['ok'] + $missing,
            ...$action->summarize($params, $state),
        ];
    }
}

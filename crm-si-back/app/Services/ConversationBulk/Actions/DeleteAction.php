<?php

namespace App\Services\ConversationBulk\Actions;

use App\Models\Conversation;
use App\Models\User;
use App\Services\ConversationBulk\ConversationBulkTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;

class DeleteAction extends BaseBulkAction
{
    public function successKey(): string
    {
        return 'deleted';
    }

    public function rules(User $user): array
    {
        // Cuántos chats confirmó el usuario: eliminar no se deshace.
        return ['expected_count' => ['required_with:matching', 'integer', 'min:0']];
    }

    /**
     * "Todos los que coinciden" se resuelve al ejecutar: si ya no son los que
     * el usuario confirmó, se le vuelve a preguntar con el número nuevo.
     */
    public function precheck(User $user, ConversationBulkTarget $target, Builder $conversations, int $count, array $params): ?string
    {
        if ($target->isMatching() && $count !== (int) $params['expected_count']) {
            throw new HttpResponseException(response()->json([
                'message' => "La selección cambió: ahora son {$count} conversaciones.",
                'count' => $count,
            ], 409));
        }

        return null;
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('delete', $conversation));

        foreach ($authorized as $conversation) {
            $conversation->delete();
        }

        return $authorized->count();
    }
}

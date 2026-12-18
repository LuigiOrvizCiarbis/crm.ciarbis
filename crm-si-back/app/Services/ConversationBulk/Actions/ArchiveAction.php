<?php

namespace App\Services\ConversationBulk\Actions;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Collection;

class ArchiveAction extends BaseBulkAction
{
    public function rules(User $user): array
    {
        return ['archived' => ['required', 'boolean']];
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('update', $conversation));

        foreach ($authorized as $conversation) {
            $params['archived'] ? $conversation->archive() : $conversation->unarchive();
        }

        return $authorized->count();
    }

    public function summarize(array $params, array $state): array
    {
        return ['archived' => (bool) $params['archived']];
    }
}

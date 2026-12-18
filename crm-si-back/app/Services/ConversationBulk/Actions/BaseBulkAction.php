<?php

namespace App\Services\ConversationBulk\Actions;

use App\Models\User;
use App\Services\ConversationBulk\ConversationBulkAction;
use App\Services\ConversationBulk\ConversationBulkTarget;
use Illuminate\Database\Eloquent\Builder;

/** Lo que la mayoría de las acciones no necesita: sin chequeo previo, relaciones ni campos extra. */
abstract class BaseBulkAction implements ConversationBulkAction
{
    public function successKey(): string
    {
        return 'updated';
    }

    public function precheck(User $user, ConversationBulkTarget $target, Builder $conversations, int $count, array $params): ?string
    {
        return null;
    }

    public function prepare(Builder $conversations): void {}

    public function summarize(array $params, array $state): array
    {
        return [];
    }
}

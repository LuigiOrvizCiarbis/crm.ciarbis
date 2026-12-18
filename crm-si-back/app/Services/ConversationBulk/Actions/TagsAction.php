<?php

namespace App\Services\ConversationBulk\Actions;

use App\Models\Conversation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class TagsAction extends BaseBulkAction
{
    public function rules(User $user): array
    {
        return [
            'action' => ['required', 'in:add,remove,replace'],
            // Reemplazar por nada quita todas; agregar o quitar necesita alguna.
            'tag_ids' => ['present', 'array', 'required_unless:action,replace'],
            'tag_ids.*' => [
                'integer',
                Rule::exists('tags', 'id')->where(fn ($query) => $query->where('tenant_id', $user->tenant_id)),
            ],
        ];
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('update', $conversation));
        $pivotData = collect($params['tag_ids'])->mapWithKeys(fn (int $tagId) => [
            $tagId => ['tenant_id' => $user->tenant_id, 'assigned_by' => $user->id],
        ])->all();

        foreach ($authorized as $conversation) {
            match ($params['action']) {
                'add' => $conversation->tags()->syncWithoutDetaching($pivotData),
                'remove' => $conversation->tags()->detach($params['tag_ids']),
                'replace' => $conversation->tags()->sync($pivotData),
            };
        }

        return $authorized->count();
    }

    public function summarize(array $params, array $state): array
    {
        return ['action' => $params['action']];
    }
}

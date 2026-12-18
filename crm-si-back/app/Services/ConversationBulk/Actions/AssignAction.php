<?php

namespace App\Services\ConversationBulk\Actions;

use App\Models\Channel;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Channels\ChannelAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AssignAction extends BaseBulkAction
{
    public function __construct(private ChannelAccess $access) {}

    public function rules(User $user): array
    {
        return [
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($query) => $query->whereIn('id', DB::table('tenant_memberships')
                    ->select('user_id')
                    ->where('tenant_id', $user->tenant_id)
                    ->whereNull('removed_at'))),
            ],
        ];
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        // Los chats de canales que el usuario elegido no ve cuentan como fallidos.
        $assigneeId = (int) $params['user_id'];
        $seesChannel = Channel::withoutGlobalScopes()
            ->whereKey($conversations->pluck('channel_id')->unique()->values())
            ->get()
            ->mapWithKeys(fn (Channel $channel) => [$channel->id => $this->access->canView($channel, $assigneeId)]);

        [$inSeenChannels, $outsideChannels] = $conversations->partition(fn (Conversation $conversation) => $seesChannel->get($conversation->channel_id, false));
        $authorized = $inSeenChannels->filter(fn (Conversation $conversation) => $user->can('assign', $conversation));

        foreach ($authorized as $conversation) {
            $conversation->update(['assigned_to' => $assigneeId]);
            $conversation->users()->syncWithoutDetaching([$assigneeId => ['assigned_by' => $user->id]]);
        }

        $state['outside_channel_access'] = ($state['outside_channel_access'] ?? 0) + $outsideChannels->count();

        return $authorized->count();
    }

    public function summarize(array $params, array $state): array
    {
        return [
            // Parte de `failed`: chats de canales que la persona elegida no ve.
            'outside_channel_access' => $state['outside_channel_access'] ?? 0,
            'assigned_to' => (int) $params['user_id'],
        ];
    }
}

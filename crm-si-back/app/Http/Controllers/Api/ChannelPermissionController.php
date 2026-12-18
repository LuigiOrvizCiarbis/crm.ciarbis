<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\User;
use App\Services\Channels\ChannelAccess;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Ajustes > Equipo > Permisos por canal: grilla de miembros por canales
 * conectados con quién ve cada canal y su responsable.
 */
class ChannelPermissionController extends Controller
{
    public function __construct(private ChannelAccess $access) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('manageAccess', Channel::class);

        return response()->json($this->payload($request->user()));
    }

    /**
     * Guarda los canales enviados (todos los de la grilla o uno solo, como el
     * diálogo que aparece al conectar un canal nuevo).
     */
    public function update(Request $request): JsonResponse
    {
        $this->authorize('manageAccess', Channel::class);

        $validated = $request->validate([
            'channels' => ['required', 'array', 'min:1', 'max:200'],
            'channels.*.id' => ['required', 'integer', 'distinct'],
            'channels.*.user_ids' => ['present', 'array'],
            'channels.*.user_ids.*' => ['integer'],
            'channels.*.responsible_user_id' => ['required', 'integer'],
        ]);

        $actor = $request->user();
        $channels = $this->editableChannels($actor)
            ->whereIn('id', array_column($validated['channels'], 'id'))
            ->get()
            ->keyBy('id');
        $members = $this->access->members($actor->tenant_id);
        $memberIds = $members->map(fn (array $member) => (int) $member['user']->id)->all();
        $seesAllIds = $members->filter(fn (array $member) => $member['sees_all'])
            ->map(fn (array $member) => (int) $member['user']->id)
            ->all();

        $changes = [];
        foreach ($validated['channels'] as $index => $item) {
            $channel = $channels->get($item['id']);
            if ($channel === null) {
                throw ValidationException::withMessages(["channels.$index.id" => 'El canal no existe o no está conectado.']);
            }

            $userIds = array_values(array_unique(array_map('intval', $item['user_ids'])));
            if (array_diff($userIds, $memberIds) !== []) {
                throw ValidationException::withMessages(["channels.$index.user_ids" => 'Sólo se pueden tildar miembros del equipo.']);
            }

            $responsibleId = (int) $item['responsible_user_id'];
            if (! in_array($responsibleId, [...$userIds, ...$seesAllIds], true)) {
                throw ValidationException::withMessages([
                    "channels.$index.responsible_user_id" => "El responsable de {$channel->name} tiene que poder ver el canal.",
                ]);
            }

            $changes[] = [$channel, $userIds, $responsibleId];
        }

        foreach ($changes as [$channel, $userIds, $responsibleId]) {
            $this->access->update($channel, $userIds, $responsibleId, $members, $actor);
        }

        return response()->json($this->payload($actor, $members));
    }

    /**
     * @param  Collection<int, array{user: User, sees_all: bool}>|null  $members
     * @return array<string, mixed>
     */
    private function payload(User $actor, ?Collection $members = null): array
    {
        $members ??= $this->access->members($actor->tenant_id);
        /** @var EloquentCollection<int, Channel> $channels */
        $channels = $this->editableChannels($actor)->orderBy('name')->get();
        $memberIds = $members->map(fn (array $member) => (int) $member['user']->id)->all();
        // Ex miembros pueden quedar en la pivot hasta que alguien guarde.
        $ticked = DB::table('channel_user')
            ->whereIn('channel_id', $channels->modelKeys())
            ->whereIn('user_id', $memberIds)
            ->get(['channel_id', 'user_id'])
            ->groupBy('channel_id');

        return [
            'users' => $members->map(fn (array $member) => [
                'id' => $member['user']->id,
                'name' => $member['user']->name,
                'email' => $member['user']->email,
                'avatar_url' => $member['user']->avatarUrl(),
                'sees_all' => $member['sees_all'],
            ])->values(),
            'channels' => $channels->map(fn (Channel $channel) => [
                'id' => $channel->id,
                'name' => $channel->name,
                'type' => $channel->type->value,
                'responsible_user_id' => $channel->responsible_user_id,
                'user_ids' => $ticked->get($channel->id, collect())->map(fn ($row) => (int) $row->user_id)->values(),
            ])->values(),
        ];
    }

    private function editableChannels(User $actor)
    {
        return Channel::query()->visibleTo($actor)->active();
    }
}

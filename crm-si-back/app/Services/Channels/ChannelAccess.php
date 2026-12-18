<?php

namespace App\Services\Channels;

use App\Events\ChannelAccessChanged;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notifications\DomainNotifier;
use App\Support\WorkspaceMembers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Quién ve cada canal y quién es su responsable.
 *
 * Un miembro ve un canal si está tildado en `channel_user` o si su rol ve
 * todas las conversaciones (Owner y Admin). El responsable es siempre alguien
 * que ve el canal y recibe cada chat nuevo (ver Conversation::booted).
 */
class ChannelAccess
{
    public function __construct(
        private WorkspaceMembers $members,
        private DomainNotifier $notifier,
    ) {}

    /**
     * Miembros activos del workspace y si su rol ya les muestra todos los canales.
     *
     * @return Collection<int, array{user: User, sees_all: bool}>
     */
    public function members(int $tenantId): Collection
    {
        $members = $this->members->get($tenantId);

        return $this->members->withinTeam($tenantId, fn () => $members
            ->map(fn (User $user) => ['user' => $user, 'sees_all' => $user->can('conversations.view_any')])
            ->sortBy(fn (array $member) => mb_strtolower($member['user']->name))
            ->values());
    }

    /**
     * Miembros activos que ven el canal.
     *
     * @return list<int>
     */
    public function viewerIds(Channel $channel): array
    {
        return $this->viewerIdsAmong($channel, $this->members($channel->tenant_id));
    }

    /** Si un miembro activo ve el canal (tildado o por rol). */
    public function canView(Channel $channel, int $userId): bool
    {
        $member = $this->members->get($channel->tenant_id, [$userId])->first();
        if ($member === null) {
            return false;
        }

        return in_array($userId, $this->tickedIds($channel), true)
            || $this->members->withinTeam($channel->tenant_id, fn () => $member->can('conversations.view_any'));
    }

    /**
     * Cambia quién ve el canal y su responsable. A quien se le saca el canal
     * deja de atender sus chats abiertos ahí: pasan al responsable, para que
     * nadie quede asignado a una conversación que no puede ver.
     *
     * El responsable se entera de los chats que recibe y de que pasó a
     * serlo, salvo que lo haya hecho él mismo.
     *
     * @param  list<int>  $userIds  miembros tildados
     * @param  Collection<int, array{user: User, sees_all: bool}>  $members  de self::members()
     */
    public function update(Channel $channel, array $userIds, int $responsibleId, Collection $members, ?User $actor = null): void
    {
        $previousResponsibleId = $channel->responsible_user_id;
        $seesAll = $members
            ->filter(fn (array $member) => $member['sees_all'])
            ->map(fn (array $member) => (int) $member['user']->id)
            ->all();

        [$changed, $handedOver] = DB::transaction(function () use ($channel, $userIds, $responsibleId, $seesAll) {
            $before = $this->tickedIds($channel);
            // Los tildes de quien ve todo no se editan en la grilla: se
            // conservan para cuando cambie de rol. El responsable queda tildado
            // aunque su rol vea todo, así sigue viendo el canal que atiende.
            $after = array_values(array_unique([
                ...array_map('intval', $userIds),
                ...array_intersect($before, $seesAll),
                $responsibleId,
            ]));

            $channel->users()->sync($after);
            $channel->update(['responsible_user_id' => $responsibleId]);

            $removed = array_values(array_diff($before, $after, $seesAll));
            $handedOver = 0;
            foreach ($removed as $userId) {
                $handedOver += $this->handOverChats($channel, $userId, $responsibleId);
            }

            return [[...$removed, ...array_diff($after, $before, $seesAll)], $handedOver];
        });

        foreach ($changed as $userId) {
            $this->announce($userId, $channel->tenant_id);
        }

        if ((int) $previousResponsibleId !== $responsibleId) {
            $this->notifier->channelResponsibleAssigned($channel, $actor);
        }
        if ($handedOver > 0) {
            $this->notifier->channelChatsHandedOver($channel, $handedOver, $actor);
        }
    }

    /**
     * Avisa al usuario que cambió lo que puede ver, para que el front recargue
     * canales y bandeja sin volver a iniciar sesión.
     */
    public function announce(int $userId, int $tenantId): void
    {
        DB::afterCommit(function () use ($userId, $tenantId) {
            try {
                broadcast(new ChannelAccessChanged($userId, $tenantId));
            } catch (\Throwable $e) {
                Log::warning('ChannelAccessChanged: no se pudo emitir', ['user_id' => $userId, 'error' => $e->getMessage()]);
            }
        });
    }

    /**
     * @param  Collection<int, array{user: User, sees_all: bool}>  $members
     * @return list<int>
     */
    public function viewerIdsAmong(Channel $channel, Collection $members): array
    {
        $ticked = $this->tickedIds($channel);

        return $members
            ->filter(fn (array $member) => $member['sees_all'] || in_array((int) $member['user']->id, $ticked, true))
            ->map(fn (array $member) => (int) $member['user']->id)
            ->values()
            ->all();
    }

    /**
     * Usuarios tildados en el canal. Se lee la pivot directo: la relación
     * `users` filtra por `users.tenant_id`, que es el último workspace que
     * abrió cada persona y dejaría afuera a quien está trabajando en otro.
     *
     * @return list<int>
     */
    public function tickedIds(Channel $channel): array
    {
        return DB::table('channel_user')
            ->where('channel_id', $channel->id)
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return int chats abiertos que pasaron al responsable */
    private function handOverChats(Channel $channel, int $userId, int $responsibleId): int
    {
        $conversationIds = Conversation::withoutGlobalScopes()->where('channel_id', $channel->id)->select('id');

        $handedOver = Conversation::withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->where('assigned_to', $userId)
            ->whereIn('status', ['open', 'pending'])
            ->update(['assigned_to' => $responsibleId]);

        DB::table('conversation_user')
            ->where('user_id', $userId)
            ->whereIn('conversation_id', $conversationIds)
            ->delete();

        $this->forgetNotifications($channel, $userId);

        return $handedOver;
    }

    /**
     * Las notificaciones guardan el chat dentro de `data`: se filtran en PHP
     * para no depender del operador JSON de cada motor. Son pocas por usuario
     * (se podan a los 90 días).
     */
    private function forgetNotifications(Channel $channel, int $userId): void
    {
        $notifications = UserNotification::withoutGlobalScopes()
            ->where('tenant_id', $channel->tenant_id)
            ->where('user_id', $userId)
            ->get(['id', 'data'])
            ->filter(fn (UserNotification $notification) => isset($notification->data['conversation_id']));

        if ($notifications->isEmpty()) {
            return;
        }

        $inChannel = Conversation::withoutGlobalScopes()
            ->where('channel_id', $channel->id)
            ->whereIn('id', $notifications->map(fn (UserNotification $n) => (int) $n->data['conversation_id'])->unique()->values())
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $ids = $notifications
            ->filter(fn (UserNotification $n) => in_array((int) $n->data['conversation_id'], $inChannel, true))
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            UserNotification::withoutGlobalScopes()->whereKey($ids)->delete();
        }
    }
}

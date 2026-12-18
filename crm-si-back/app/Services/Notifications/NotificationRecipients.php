<?php

namespace App\Services\Notifications;

use App\Models\Conversation;
use App\Models\User;
use App\Support\WorkspaceMembers;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * Resuelve qué usuarios de un workspace deben recibir una notificación.
 */
class NotificationRecipients
{
    public function __construct(private WorkspaceMembers $members) {}

    /**
     * Asignados de la conversación (assigned_to + pivot), más los indicados en
     * `$alsoUserIds`, que todavía pueden verla; si no queda ninguno (sin
     * asignar, o el asignado dejó el workspace o perdió acceso), todos los
     * miembros que pueden verla según ConversationPolicy::view.
     *
     * @param  list<int>  $alsoUserIds
     * @return Collection<int, User>
     */
    public function forConversation(Conversation $conversation, array $alsoUserIds = []): Collection
    {
        $assignedIds = $conversation->users()->pluck('users.id')
            ->push($conversation->assigned_to)
            ->merge($alsoUserIds)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $viewers = fn (Collection $members) => $this->members->withinTeam($conversation->tenant_id, fn () => $members
            ->filter(fn (User $user) => Gate::forUser($user)->allows('view', $conversation))
            ->values());

        $assignees = $assignedIds === [] ? collect() : $viewers($this->members->get($conversation->tenant_id, $assignedIds));

        return $assignees->isNotEmpty() ? $assignees : $viewers($this->members->get($conversation->tenant_id));
    }

    /**
     * Quienes ven la conversación sin tenerla asignada: los candidatos al aviso
     * opcional de chat nuevo (su preferencia la filtra NotificationService).
     *
     * @return Collection<int, User>
     */
    public function watchersOf(Conversation $conversation): Collection
    {
        $assignedIds = $conversation->users()->pluck('users.id')
            ->push($conversation->assigned_to)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();
        $members = $this->members->get($conversation->tenant_id)
            ->reject(fn (User $user) => in_array((int) $user->id, $assignedIds, true));

        return $this->members->withinTeam($conversation->tenant_id, fn () => $members
            ->filter(fn (User $user) => Gate::forUser($user)->allows('view', $conversation))
            ->values());
    }

    /**
     * Miembros activos indicados, sin chequeo de permisos (ej. destinatario
     * explícito de una asignación o de un handoff).
     *
     * @param  list<int>  $userIds
     * @return Collection<int, User>
     */
    public function users(int $tenantId, array $userIds): Collection
    {
        return $this->members->get($tenantId, $userIds);
    }

    /** @return Collection<int, User> */
    public function owners(int $tenantId): Collection
    {
        $members = $this->members->get($tenantId);

        return $this->members->withinTeam($tenantId, fn () => $members
            ->filter(fn (User $user) => $user->isTenantOwner())
            ->values());
    }
}

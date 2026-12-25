<?php

namespace App\Support;

use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Support\Collection;
use Spatie\Permission\PermissionRegistrar;

/**
 * Miembros activos de un workspace listos para evaluar permisos fuera del
 * request del propio usuario (jobs, webhooks, pantallas de administración).
 *
 * Replica en memoria lo que hace ResolveWorkspaceContext: tenant/branch de la
 * membresía y team de Spatie, para que las policies evalúen contra el
 * workspace correcto.
 */
class WorkspaceMembers
{
    public function __construct(private PermissionRegistrar $registrar) {}

    /**
     * @param  list<int>|null  $userIds  null = todos los miembros activos
     * @return Collection<int, User>
     */
    public function get(int $tenantId, ?array $userIds = null): Collection
    {
        if ($userIds === []) {
            return collect();
        }

        $memberships = TenantMembership::query()
            ->active()
            ->with(['user', 'tenant'])
            ->where('tenant_id', $tenantId)
            ->when($userIds !== null, fn ($query) => $query->whereIn('user_id', $userIds))
            ->get();

        return $memberships
            ->filter(fn (TenantMembership $membership) => $membership->user !== null)
            ->map(function (TenantMembership $membership) {
                $user = $membership->user;
                $user->setAttribute('tenant_id', $membership->tenant_id);
                $user->setAttribute('branch_id', $membership->branch_id);
                $user->setRelation('tenant', $membership->tenant);
                $user->unsetRelation('roles')->unsetRelation('permissions');
                $user->forgetTenantOwnerCache();

                return $user;
            })
            ->values();
    }

    /**
     * Corre el callback con el team de Spatie apuntando al workspace y lo
     * restaura después.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public function withinTeam(int $tenantId, callable $callback): mixed
    {
        $previous = $this->registrar->getPermissionsTeamId();
        $this->registrar->setPermissionsTeamId($tenantId);

        try {
            return $callback();
        } finally {
            $this->registrar->setPermissionsTeamId($previous);
        }
    }
}

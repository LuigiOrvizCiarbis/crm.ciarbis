<?php

namespace App\Observers;

use App\Jobs\SyncPlatformTenantJob;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\PlatformTenantSyncService;

/** Avisa al workspace de la plataforma cuando un workspace se crea, cambia o se elimina. */
class PlatformTenantObserver
{
    private const SYNCED_COLUMNS = ['name', 'plan_id', 'trial_ends_at', 'status'];

    public function __construct(private readonly PlatformTenantSyncService $service) {}

    public function created(Tenant $tenant): void
    {
        $this->dispatch($tenant);
    }

    public function updated(Tenant $tenant): void
    {
        if ($tenant->wasChanged(self::SYNCED_COLUMNS)) {
            $this->dispatch($tenant, $this->startedPaying($tenant) ? now()->toDateString() : null);
        }
    }

    public function deleted(Tenant $tenant): void
    {
        $this->dispatch($tenant);
    }

    /** Pasó de free a pago; cambiar entre planes pagos no lo hace cliente nuevo. */
    private function startedPaying(Tenant $tenant): bool
    {
        if (! $tenant->wasChanged('plan_id')) {
            return false;
        }

        // Por id y no por la relación `plan`, que puede estar cargada con el plan anterior.
        $freePlanId = Plan::where('key', 'free')->value('id');
        $isFree = fn (?int $planId): bool => $planId === null || $planId === $freePlanId;

        return $isFree($tenant->getOriginal('plan_id')) && ! $isFree($tenant->plan_id);
    }

    private function dispatch(Tenant $tenant, ?string $paidSince = null): void
    {
        if ($this->service->handles($tenant->id)) {
            // Tras el commit: el owner se asigna después de crear el workspace, en la misma transacción.
            SyncPlatformTenantJob::dispatch($tenant->id, $paidSince)->afterCommit();
        }
    }
}

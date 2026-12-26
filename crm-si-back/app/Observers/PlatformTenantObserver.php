<?php

namespace App\Observers;

use App\Jobs\SyncPlatformTenantJob;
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
            $this->dispatch($tenant, $tenant->wasChanged('plan_id'));
        }
    }

    public function deleted(Tenant $tenant): void
    {
        $this->dispatch($tenant);
    }

    private function dispatch(Tenant $tenant, bool $planJustChanged = false): void
    {
        if ($this->service->handles($tenant->id)) {
            // Tras el commit: el owner se asigna después de crear el workspace, en la misma transacción.
            SyncPlatformTenantJob::dispatch($tenant->id, $planJustChanged)->afterCommit();
        }
    }
}

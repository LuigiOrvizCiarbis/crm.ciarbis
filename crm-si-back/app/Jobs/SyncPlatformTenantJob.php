<?php

namespace App\Jobs;

use App\Services\PlatformTenantSyncService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Lee el workspace al ejecutarse, así que el orden de los jobs no importa. La
 * fecha en que empezó a pagar es lo único que no se puede leer después: viaja
 * en el job y completa "Cliente desde" aunque otro job haya corrido antes. Si
 * dos altas del mismo contacto chocan con el índice único, el reintento lo
 * encuentra creado y lo actualiza.
 */
class SyncPlatformTenantJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 60, 300, 900];

    public function __construct(public int $tenantId, public ?string $paidSince = null) {}

    public function handle(PlatformTenantSyncService $service): void
    {
        $service->sync($this->tenantId, $this->paidSince);
    }
}

<?php

namespace App\Console\Commands;

use App\Models\ContactField;
use App\Models\Tenant;
use App\Services\PlatformTenantSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carga inicial de los workspaces como contactos del workspace de la
 * plataforma; después alcanza con los eventos de Tenant. Volver a correrlo
 * corrige diferencias sin duplicar.
 */
class SyncPlatformTenants extends Command
{
    protected $signature = 'platform:sync-tenants {--dry-run : Muestra qué haría sin guardar nada}';

    protected $description = 'Refleja los workspaces registrados como contactos del workspace de la plataforma';

    public function handle(PlatformTenantSyncService $service): int
    {
        $platform = Tenant::find(config('platform.tenant_id'));
        if ($platform === null) {
            $this->error('PLATFORM_TENANT_ID está vacío o no corresponde a un workspace.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $this->info("Destino: #{$platform->id} ({$platform->name})".($dryRun ? ' — simulación' : ''));

        if ($dryRun) {
            // Ejecuta lo mismo que la carga real y lo deshace: el resultado no puede diferir.
            DB::beginTransaction();
            try {
                $this->syncAll($service);
            } finally {
                DB::rollBack();
                ContactField::clearTenantCache($platform->id);
            }

            return self::SUCCESS;
        }

        $this->syncAll($service);

        return self::SUCCESS;
    }

    private function syncAll(PlatformTenantSyncService $service): void
    {
        $service->ensureFields();
        $names = Tenant::query()->pluck('name', 'id');

        $rows = $service->tenantIds()->map(fn (int $id): array => [$id, $names[$id] ?? '(eliminado)', $service->sync($id)]);

        $this->table(['Id', 'Workspace', 'Resultado'], $rows->all());
        foreach ($rows->countBy(2) as $outcome => $total) {
            $this->line("{$outcome}: {$total}");
        }
    }
}

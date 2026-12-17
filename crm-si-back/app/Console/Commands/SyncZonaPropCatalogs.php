<?php

namespace App\Console\Commands;

use App\Models\ZonaPropConfig;
use App\Services\ZonaProp\ApifyZonaPropClient;
use App\Services\ZonaProp\ZonaPropCatalogSync;
use Illuminate\Console\Command;

/**
 * Sync diario de los avisos de ZonaProp de los tenants que lo tienen activado y
 * ya confirmaron su inmobiliaria. Los que ya tienen una corrida en curso (y no
 * trabada) se saltean.
 */
class SyncZonaPropCatalogs extends Command
{
    protected $signature = 'zonaprop:sync';

    protected $description = 'Encola el sync de avisos de ZonaProp de los tenants con sync diario activado';

    public function handle(ZonaPropCatalogSync $sync): int
    {
        if (! ApifyZonaPropClient::available()) {
            $this->warn('APIFY_TOKEN no configurado: no se sincroniza ZonaProp.');

            return self::SUCCESS;
        }

        $started = 0;
        ZonaPropConfig::withoutGlobalScopes()
            ->where('enabled', true)
            ->whereNotNull('confirmed_at')
            ->whereNotNull('profile_url')
            ->each(function (ZonaPropConfig $config) use ($sync, &$started): void {
                $started += (int) $sync->start($config);
            });

        $this->info("Sincronizaciones de ZonaProp encoladas: {$started}");

        return self::SUCCESS;
    }
}

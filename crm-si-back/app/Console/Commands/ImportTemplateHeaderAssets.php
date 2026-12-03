<?php

namespace App\Console\Commands;

use App\Models\Scopes\TenantScope;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsAppTemplateService;
use Illuminate\Console\Command;

/**
 * Las plantillas con encabezado de media creadas en WhatsApp Manager o antes
 * de que el CRM guardara el archivo piden cargarlo en cada difusión. Re-sincroniza
 * sus números: la sincronización copia el ejemplo de Meta como archivo por defecto.
 */
class ImportTemplateHeaderAssets extends Command
{
    /**
     * @var string
     */
    protected $signature = 'whatsapp:import-template-headers
                            {--dry-run : Listar sin llamar a Meta}';

    /**
     * @var string
     */
    protected $description = 'Copia el archivo de encabezado de Meta en las plantillas que no lo tienen guardado';

    public function handle(WhatsAppTemplateService $templates): int
    {
        $missing = WhatsAppTemplate::withoutGlobalScope(TenantScope::class)
            ->with('headerMediaAsset')
            ->orderBy('id')
            ->get()
            ->filter(fn (WhatsAppTemplate $template) => $template->headerMediaFormat() !== null && $template->defaultHeaderAsset() === null);
        $this->info("Plantillas sin archivo de encabezado: {$missing->count()}");

        $failed = 0;
        foreach ($missing->groupBy('whatsapp_config_id') as $configId => $configTemplates) {
            $label = "[config {$configId}] ".$configTemplates->pluck('name')->implode(', ');
            $config = WhatsAppConfig::find($configId);
            if ($this->option('dry-run') || ! $config) {
                $this->line($config ? "{$label}: se sincronizaría" : "{$label}: sin configuración de WhatsApp");

                continue;
            }

            try {
                $templates->syncTemplates($config, (int) $configTemplates->first()->tenant_id);
            } catch (\RuntimeException $e) {
                $this->error("{$label}: {$e->getMessage()}");
                $failed++;

                continue;
            }

            $imported = WhatsAppTemplate::withoutGlobalScope(TenantScope::class)
                ->whereIn('id', $configTemplates->pluck('id'))
                ->whereNotNull('header_media_asset_id')
                ->count();
            $this->line("{$label}: {$imported}/{$configTemplates->count()} con archivo");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}

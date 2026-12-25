<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los nombres por defecto del menú cambiaron ("Panel" → "Métricas", "Comentarios IG" → "Comentarios",
 * "Configuración" → "Ajustes").
 * Los defaults viven en el front (i18n); tenants.navigation_labels sólo guarda los nombres propios.
 * Si un tenant tiene guardado exactamente el default viejo, no es un nombre propio: se borra esa clave
 * para que tome el default nuevo. Cualquier otro nombre personalizado queda como está.
 */
return new class extends Migration
{
    /** @var array<string, string> */
    private const OLD_DEFAULTS = [
        'dashboard' => 'Panel',
        'instagram_comments' => 'Comentarios IG',
        'settings' => 'Configuración',
    ];

    public function up(): void
    {
        DB::table('tenants')
            ->whereNotNull('navigation_labels')
            ->select(['id', 'navigation_labels'])
            ->orderBy('id')
            ->chunkById(200, function ($tenants): void {
                foreach ($tenants as $tenant) {
                    $labels = json_decode((string) $tenant->navigation_labels, true);
                    if (! is_array($labels)) {
                        continue;
                    }

                    $changed = false;
                    foreach (self::OLD_DEFAULTS as $key => $oldDefault) {
                        if (isset($labels[$key]) && trim((string) $labels[$key]) === $oldDefault) {
                            unset($labels[$key]);
                            $changed = true;
                        }
                    }

                    if ($changed) {
                        DB::table('tenants')->where('id', $tenant->id)->update([
                            'navigation_labels' => $labels === [] ? null : json_encode($labels, JSON_UNESCAPED_UNICODE),
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Sin vuelta atrás: no se sabe qué tenants tenían el default viejo guardado.
    }
};

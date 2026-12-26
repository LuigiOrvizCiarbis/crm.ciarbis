<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Workspace de la plataforma
    |--------------------------------------------------------------------------
    |
    | Id de nuestro propio workspace. Cada workspace registrado se refleja como
    | contacto ahí (PlatformTenantSyncService). Vacío = apagado.
    |
    */

    'tenant_id' => (int) env('PLATFORM_TENANT_ID', 0) ?: null,

    /*
    | Workspaces que no se reflejan (pruebas, demos): ids separados por coma.
    */

    'excluded_tenant_ids' => array_values(array_filter(array_map('intval', explode(',', (string) env('PLATFORM_EXCLUDED_TENANT_IDS', ''))))),

];

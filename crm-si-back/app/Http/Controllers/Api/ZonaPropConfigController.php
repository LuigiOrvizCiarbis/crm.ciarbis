<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\ZonaPropConfig;
use App\Services\ZonaProp\ApifyZonaPropClient;
use App\Services\ZonaProp\ZonaPropCatalogSync;
use App\Services\ZonaProp\ZonaPropSyncException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Perfil de ZonaProp del tenant y sync de sus avisos al catálogo. Flujo
 * guiado: guardar la dirección → buscar → confirmar "¿Es tu inmobiliaria?" →
 * importar; después, actualizar a mano o una vez por día.
 */
class ZonaPropConfigController extends Controller
{
    public function __construct(private readonly ZonaPropCatalogSync $catalogSync) {}

    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user?->can('zonaprop.view') && ! $user?->can('zonaprop.manage')) {
            abort(403);
        }

        return response()->json(['data' => $this->transform($this->config($user))]);
    }

    /**
     * Guarda la dirección y el sync diario. Una dirección distinta es otra
     * inmobiliaria: pierde la confirmación y hay que volver a buscar.
     */
    public function update(Request $request): JsonResponse
    {
        $user = $this->authorizeManage($request);

        $validated = $request->validate([
            'profile_url' => ['required', 'string', 'max:255', 'regex:'.ZonaPropConfig::PROFILE_URL_PATTERN],
            'enabled' => ['required', 'boolean'],
        ], [
            'profile_url.required' => 'Pegá la dirección de tu inmobiliaria en ZonaProp.',
            'profile_url.regex' => 'Esa dirección no es la página de una inmobiliaria en ZonaProp. Tiene que empezar con zonaprop.com.ar/inmobiliarias/…',
        ]);

        $config = ZonaPropConfig::firstOrNew(['tenant_id' => $user->tenant_id]);
        $config->tenant_id = $user->tenant_id;
        $profileUrl = (string) ZonaPropConfig::canonicalProfileUrl($validated['profile_url']);

        if ($config->profile_url !== $profileUrl) {
            $config->profile_url = $profileUrl;
            $config->confirmed_at = null;
            $config->publisher_name = null;
            $config->last_synced_at = null;
            // Los avisos de la inmobiliaria anterior se dan de baja en el
            // primer import de la nueva, sin esperar dos ausencias.
            $config->last_completed_run_id = null;
            if ($config->sync_status === ZonaPropConfig::SYNC_AWAITING_CONFIRMATION) {
                $config->sync_status = null;
                $config->preview = null;
                $config->preview_expires_at = null;
            }
        }

        $config->enabled = $validated['enabled'];
        $config->save();

        return response()->json(['data' => $this->transform($config->fresh())]);
    }

    /**
     * Busca (inmobiliaria sin confirmar) o actualiza (confirmada). La UI sigue
     * el progreso con show().
     */
    public function sync(Request $request): JsonResponse
    {
        $user = $this->authorizeManage($request);

        if (! ApifyZonaPropClient::available()) {
            return response()->json(['message' => ZonaPropSyncException::UNAVAILABLE], 422);
        }

        $config = $this->config($user);

        if (! $config?->profile_url) {
            return response()->json(['message' => 'Pegá la dirección de tu inmobiliaria en ZonaProp.'], 422);
        }

        if (! $this->catalogSync->start($config, $user->id)) {
            return response()->json([
                'message' => 'Ya estamos buscando tus propiedades. Esperá a que termine.',
                'data' => $this->transform($config->fresh()),
            ], 409);
        }

        return response()->json(['data' => $this->transform($config->fresh())], 202);
    }

    /**
     * "Sí, traer mis propiedades".
     */
    public function confirm(Request $request): JsonResponse
    {
        $user = $this->authorizeManage($request);
        $config = $this->config($user);

        if (! $config || ! $this->catalogSync->confirm($config)) {
            return response()->json(['message' => ZonaPropSyncException::EXPIRED], 422);
        }

        return response()->json(['data' => $this->transform($config->fresh())], 202);
    }

    /**
     * "No, es otra".
     */
    public function reject(Request $request): JsonResponse
    {
        $user = $this->authorizeManage($request);
        $config = $this->config($user);

        if ($config) {
            $this->catalogSync->reject($config);
        }

        return response()->json(['data' => $this->transform($config?->fresh())]);
    }

    private function authorizeManage(Request $request): User
    {
        $user = $request->user();

        if (! $user?->can('zonaprop.manage')) {
            abort(403);
        }

        return $user;
    }

    private function config(User $user): ?ZonaPropConfig
    {
        return ZonaPropConfig::where('tenant_id', $user->tenant_id)->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function transform(?ZonaPropConfig $config): array
    {
        $awaiting = $config?->sync_status === ZonaPropConfig::SYNC_AWAITING_CONFIRMATION;

        return [
            'profile_url' => $config?->profile_url,
            'enabled' => $config?->enabled ?? true,
            'available' => ApifyZonaPropClient::available(),
            'confirmed' => (bool) $config?->isConfirmed(),
            'publisher_name' => $config?->publisher_name,
            'last_synced_at' => $config?->last_synced_at?->toIso8601String(),
            'sync' => $config?->sync_status === null ? null : [
                'mode' => $config->sync_mode,
                'status' => $config->sync_status,
                // En curso pero sin avance: la UI permite reiniciarla.
                'stale' => $this->catalogSync->isStale($config),
                'started_at' => $config->sync_started_at?->toIso8601String(),
                'finished_at' => $config->sync_finished_at?->toIso8601String(),
                'result' => $config->sync_result,
                'error' => $config->sync_error,
                'preview' => $awaiting && $config->preview ? [
                    ...$config->preview,
                    'expires_at' => $config->preview_expires_at?->toIso8601String(),
                    'expired' => ! $config->awaitsConfirmation(),
                ] : null,
            ],
        ];
    }
}

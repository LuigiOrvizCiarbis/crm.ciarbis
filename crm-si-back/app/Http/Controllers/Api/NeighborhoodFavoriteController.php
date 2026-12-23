<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomNeighborhood;
use App\Models\Locality;
use App\Models\Neighborhood;
use App\Models\NeighborhoodFavoriteOwner;
use App\Models\User;
use App\Services\NeighborhoodFavoritesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Favoritos y barrios propios del selector de zona.
 *
 *   GET  /api/localities/{id}/favorites          → {scope, can_manage_default, data:[{name, locked}]}
 *   PUT  /api/localities/{id}/favorites {names}  → guarda la lista completa en el orden dado
 *   POST /api/localities/{id}/neighborhoods {name} → suma un barrio propio de la empresa ("+")
 *   GET  /api/neighborhood-favorites/owners      → usuarios y si tienen favoritos propios (gestores)
 *   PUT  /api/neighborhood-favorites/owners/{user} {enabled} → habilita o no los favoritos propios
 */
class NeighborhoodFavoriteController extends Controller
{
    public function __construct(private readonly NeighborhoodFavoritesService $favorites) {}

    public function index(Request $request, Locality $locality): JsonResponse
    {
        $user = $request->user();

        return response()->json($this->favorites->listFor($user, $locality) + [
            'can_manage_default' => (bool) $user->can('contact_fields.manage'),
        ]);
    }

    public function update(Request $request, Locality $locality): JsonResponse
    {
        $validated = $request->validate([
            'names' => ['present', 'array', 'max:'.NeighborhoodFavoritesService::MAX_ITEMS],
            'names.*' => ['string', 'max:160'],
        ]);
        $user = $request->user();

        return response()->json($this->favorites->saveFor($user, $locality, $validated['names']) + [
            'can_manage_default' => (bool) $user->can('contact_fields.manage'),
        ]);
    }

    /**
     * Suma un barrio que no está en la lista oficial. Lo ve solo la empresa.
     * Si ya existe (oficial o propio, sin distinguir mayúsculas) devuelve ese.
     */
    public function storeNeighborhood(Request $request, Locality $locality): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
        ]);
        $name = trim(preg_replace('/\s+/u', ' ', $validated['name']) ?? '');
        if ($name === '') {
            return response()->json(['message' => 'El barrio no puede estar vacío.'], 422);
        }
        $folded = mb_strtolower($name);

        $official = Neighborhood::where('locality_id', $locality->id)
            ->whereRaw('LOWER(name) = ?', [$folded])
            ->first();
        if ($official) {
            return response()->json(['data' => ['id' => $official->id, 'name' => $official->name, 'custom' => false]]);
        }

        $tenantId = (int) $request->user()->tenant_id;
        $custom = CustomNeighborhood::query()
            ->where('locality_id', $locality->id)
            ->whereRaw('LOWER(name) = ?', [$folded])
            ->first();
        $status = 200;
        if (! $custom) {
            $custom = CustomNeighborhood::create([
                'tenant_id' => $tenantId,
                'locality_id' => $locality->id,
                'name' => $name,
                'created_by' => $request->user()->id,
            ]);
            $status = 201;
        }

        return response()->json(['data' => ['id' => null, 'name' => $custom->name, 'custom' => true]], $status);
    }

    public function owners(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $tenantId = (int) $request->user()->tenant_id;

        $enabled = NeighborhoodFavoriteOwner::query()->pluck('user_id')->all();
        $users = User::query()
            ->where('tenant_id', $tenantId)
            ->orderBy('name')
            ->get(['id', 'name', 'email'])
            ->map(fn (User $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'own_favorites' => in_array($u->id, $enabled, true),
                'manages_default' => (bool) $u->can('contact_fields.manage'),
            ])
            ->all();

        return response()->json(['data' => $users]);
    }

    public function updateOwner(Request $request, User $user): JsonResponse
    {
        $this->authorizeManage($request);
        abort_if((int) $user->tenant_id !== (int) $request->user()->tenant_id, 404);
        $validated = $request->validate(['enabled' => ['required', 'boolean']]);

        if ($validated['enabled']) {
            NeighborhoodFavoriteOwner::firstOrCreate(['tenant_id' => $user->tenant_id, 'user_id' => $user->id]);
        } else {
            NeighborhoodFavoriteOwner::query()->where('user_id', $user->id)->delete();
        }

        return response()->json(['data' => ['id' => $user->id, 'own_favorites' => (bool) $validated['enabled']]]);
    }

    private function authorizeManage(Request $request): void
    {
        if (! $request->user()?->can('contact_fields.manage')) {
            abort(403);
        }
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CustomNeighborhood;
use App\Models\Locality;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * API de solo lectura de ciudades y barrios de referencia.
 *
 * La usan el selector "busca zona" de los campos sugeridos y el campo fijo
 * "ciudad" del contacto. Son datos globales: cualquier usuario logueado los
 * puede leer.
 *
 *   GET /api/localities?q=mar           → [{id, name, province, neighborhoods_count}]
 *   GET /api/localities/{id}/neighborhoods?q=perla → [{id, name}]
 */
class LocalityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $localities = Locality::query()
            ->withCount('neighborhoods')
            ->when($validated['q'] ?? null, fn ($q, string $term) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.self::escapeLike(mb_strtolower($term)).'%']))
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (Locality $l): array => [
                'id' => $l->id,
                'name' => $l->name,
                'province' => $l->province,
                'neighborhoods_count' => (int) $l->neighborhoods_count,
            ])
            ->all();

        return response()->json(['data' => $localities]);
    }

    public function neighborhoods(Request $request, Locality $locality): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $neighborhoods = $locality->neighborhoods()
            ->when($validated['q'] ?? null, fn ($q, string $term) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.self::escapeLike(mb_strtolower($term)).'%']))
            ->get(['id', 'name'])
            ->map(fn ($n): array => ['id' => $n->id, 'name' => $n->name, 'custom' => false])
            ->all();

        // Barrios que la empresa sumó con "+": van al final, en orden alfabético.
        $officialNames = array_map(fn (array $n) => mb_strtolower($n['name']), $neighborhoods);
        $custom = CustomNeighborhood::query()
            ->where('locality_id', $locality->id)
            ->when($validated['q'] ?? null, fn ($q, string $term) => $q->whereRaw('LOWER(name) LIKE ?', ['%'.self::escapeLike(mb_strtolower($term)).'%']))
            ->orderBy('name')
            ->get(['name']);
        foreach ($custom as $c) {
            if (! in_array(mb_strtolower($c->name), $officialNames, true)) {
                $neighborhoods[] = ['id' => null, 'name' => $c->name, 'custom' => true];
            }
        }

        return response()->json([
            'locality' => ['id' => $locality->id, 'name' => $locality->name],
            'data' => $neighborhoods,
        ]);
    }

    private static function escapeLike(string $term): string
    {
        return addcslashes($term, '\\%_');
    }
}

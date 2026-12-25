<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tabla de Contactos: vista por defecto del workspace (la fija el owner), la
 * vista propia de cada usuario (si tiene contacts.customize_columns) y el
 * estado del listado (página, tamaño, orden y filtros) que se recuerda por usuario.
 *
 * Una vista es {order: string[], widths: {columnId: "180px"}}; el front completa
 * las columnas que falten, así que guardar una vista vieja nunca esconde columnas nuevas.
 */
class ContactTableLayoutController extends Controller
{
    private const USER_LAYOUT_KEY = 'contacts_table';

    private const LIST_STATE_KEY = 'contacts_list';

    public function show(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);

        $user = $request->user();
        $preferences = $user->preferences ?? [];

        return response()->json(['data' => [
            'tenant_default' => $user->tenant?->contacts_table_layout,
            'user' => $preferences[self::USER_LAYOUT_KEY] ?? null,
            'list_state' => $preferences[self::LIST_STATE_KEY] ?? null,
            'can_customize' => $this->canCustomize($user),
            'can_set_default' => $user->isTenantOwner(),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);
        abort_unless($this->canCustomize($request->user()), 403, 'No tenés permiso para cambiar las columnas de Contactos.');

        $layout = $this->validatedLayout($request);
        $this->savePreference($request->user(), self::USER_LAYOUT_KEY, $layout);

        return response()->json(['data' => $layout]);
    }

    /** Vuelve a la vista por defecto del workspace. */
    public function destroy(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);
        $this->savePreference($request->user(), self::USER_LAYOUT_KEY, null);

        return response()->json(['data' => null]);
    }

    public function updateDefault(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->isTenantOwner(), 403, 'Sólo el owner define las columnas por defecto.');

        $layout = $this->validatedLayout($request);
        $user->tenant->update(['contacts_table_layout' => $layout]);

        return response()->json(['data' => $layout]);
    }

    public function updateListState(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);

        $validated = $request->validate([
            'per_page' => ['required', 'integer', 'in:10,20,50,100'],
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
            'sort_by' => ['required', 'string', 'max:80', 'regex:/^(?:[a-z_]+|custom:[a-z0-9_]+)$/'],
            'sort_dir' => ['required', 'in:asc,desc'],
            // Mismo query string que GET /contacts (sin page/per_page/sort).
            'filters' => ['present', 'nullable', 'string', 'max:2000'],
        ]);

        $this->savePreference($request->user(), self::LIST_STATE_KEY, $validated);

        return response()->json(['data' => $validated]);
    }

    private function canCustomize(User $user): bool
    {
        return $user->isTenantOwner() || $user->can('contacts.customize_columns');
    }

    /** @return array{order: list<string>, widths: array<string, string>} */
    private function validatedLayout(Request $request): array
    {
        $validated = $request->validate([
            'order' => ['required', 'array', 'max:150'],
            'order.*' => ['string', 'distinct', 'max:80', 'regex:/^(?:[a-zA-Z]+|custom:[a-z0-9_]+)$/'],
            'widths' => ['present', 'array', 'max:150'],
            'widths.*' => ['string', 'regex:/^\d{2,4}px$/'],
        ]);

        $widths = [];
        foreach ((array) $validated['widths'] as $id => $width) {
            if (is_string($id) && preg_match('/^(?:[a-zA-Z]+|custom:[a-z0-9_]+)$/', $id) === 1) {
                $widths[$id] = $width;
            }
        }

        return ['order' => array_values($validated['order']), 'widths' => $widths];
    }

    private function savePreference(User $user, string $key, mixed $value): void
    {
        $preferences = $user->preferences ?? [];
        if ($value === null) {
            unset($preferences[$key]);
        } else {
            $preferences[$key] = $value;
        }
        $user->forceFill(['preferences' => $preferences])->save();
    }
}

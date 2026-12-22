<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Menú lateral (marco de la app): ancho del menú expandido y si está contraído.
 *
 * - Predeterminado de la empresa: tenants.sidebar_width, lo fija el Owner o un Admin
 *   (quien gestiona el equipo: users.update) para el workspace activo.
 * - Propio de cada usuario: users.preferences.sidebar_width / sidebar_collapsed. Pisa al
 *   de la empresa; null lo borra y vuelve al predeterminado.
 *
 * - Columna de la lista de chats: users.preferences.chat_list_width (propio de cada usuario;
 *   null vuelve al de fábrica) y chat_list_extra_field, el dato del contacto que se ve junto
 *   al nombre (email, phone o la clave de un campo personalizado; null = ninguno).
 *
 * Los límites se repiten en el front (lib/sidebar-width.ts y lib/chat-list-width.ts).
 */
class SidebarPreferenceController extends Controller
{
    public const MIN_WIDTH = 180;

    public const MAX_WIDTH = 400;

    public const DEFAULT_WIDTH = 200;

    public const CHAT_LIST_MIN_WIDTH = 300;

    public const CHAT_LIST_MAX_WIDTH = 720;

    public function updateUser(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'width' => ['sometimes', 'nullable', 'integer', 'min:'.self::MIN_WIDTH, 'max:'.self::MAX_WIDTH],
            'collapsed' => ['sometimes', 'boolean'],
            'chat_list_width' => ['sometimes', 'nullable', 'integer', 'min:'.self::CHAT_LIST_MIN_WIDTH, 'max:'.self::CHAT_LIST_MAX_WIDTH],
            // email, phone o la clave de un campo personalizado del contacto.
            'chat_list_extra_field' => ['sometimes', 'nullable', 'string', 'max:64', 'regex:/^[a-z0-9_]+$/'],
        ]);

        $user = $request->user();
        // Sobre la fila guardada, no sobre $user: el middleware le cambió tenant_id en memoria
        // para este pedido, y save() lo escribiría como workspace legado del usuario.
        $stored = User::withoutGlobalScopes()->findOrFail($user->getKey());
        $preferences = $stored->preferences ?? [];

        if (array_key_exists('width', $validated)) {
            if ($validated['width'] === null) {
                unset($preferences['sidebar_width']);
            } else {
                $preferences['sidebar_width'] = (int) $validated['width'];
            }
        }
        if (array_key_exists('chat_list_width', $validated)) {
            if ($validated['chat_list_width'] === null) {
                unset($preferences['chat_list_width']);
            } else {
                $preferences['chat_list_width'] = (int) $validated['chat_list_width'];
            }
        }
        if (array_key_exists('chat_list_extra_field', $validated)) {
            if ($validated['chat_list_extra_field'] === null) {
                unset($preferences['chat_list_extra_field']);
            } else {
                $preferences['chat_list_extra_field'] = $validated['chat_list_extra_field'];
            }
        }
        if (array_key_exists('collapsed', $validated)) {
            $preferences['sidebar_collapsed'] = (bool) $validated['collapsed'];
        }

        $stored->forceFill(['preferences' => $preferences])->save();
        $user->setAttribute('preferences', $preferences);

        return response()->json(['data' => ['preferences' => $user->preferencesWithDefaults()]]);
    }

    public function updateTenant(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless(
            $user !== null && ($user->isTenantOwner() || $user->can('users.update')),
            403,
            'Sólo el dueño o un administrador puede cambiar el ancho del menú de la empresa.',
        );

        $validated = $request->validate([
            'width' => ['present', 'nullable', 'integer', 'min:'.self::MIN_WIDTH, 'max:'.self::MAX_WIDTH],
        ]);

        // tenant = workspace activo del pedido (ResolveWorkspaceContext).
        $tenant = $user->tenant;
        $tenant->update(['sidebar_width' => $validated['width']]);

        return response()->json(['data' => ['sidebar_width' => $tenant->sidebar_width]]);
    }
}

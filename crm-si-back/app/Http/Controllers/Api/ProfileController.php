<?php

namespace App\Http\Controllers\Api;

use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Enums\TaskType;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\ReportPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Acciones self-service sobre el propio usuario autenticado. A diferencia de
 * UserController (gestión de miembros del equipo por un admin), estos
 * endpoints operan siempre sobre $request->user() y nunca requieren permisos
 * Spatie: UserPolicy::update exige 'users.update', que un Member no tiene,
 * y le impediría editar su propio perfil. Mismo criterio que POST
 * /api/email/change.
 */
class ProfileController extends Controller
{
    /** @var list<string> */
    private const SUPPORTED_LOCALES = ['es', 'en'];

    public function update(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'job_title' => ['nullable', 'string', 'max:100'],
        ]);

        $user->forceFill($validated)->save();

        return response()->json(['data' => new UserResource($user)]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)],
        ]);

        if (! Hash::check($validated['current_password'], $user->password)) {
            return response()->json(['message' => 'La contraseña actual es incorrecta.'], 401);
        }

        $user->forceFill(['password' => Hash::make($validated['password'])])->save();

        // Cambiar la contraseña es, casi siempre, una respuesta a haber
        // querido expulsar a alguien más: revocar todo excepto la sesión
        // actual, nunca la que está haciendo el cambio.
        $currentTokenId = $user->currentAccessToken()?->id;
        $user->tokens()->when(
            $currentTokenId !== null,
            fn ($query) => $query->where('id', '!=', $currentTokenId)
        )->delete();

        return response()->json(['message' => 'Contraseña actualizada. Se cerraron las demás sesiones.']);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'locale' => ['required', 'string', 'in:'.implode(',', self::SUPPORTED_LOCALES)],
            'timezone' => ['required', 'string', 'timezone'],
            'date_format' => ['required', 'string', 'max:20'],
        ]);

        // Merge: no pisar claves guardadas por otros endpoints (ej. notifications).
        $user->forceFill(['preferences' => array_merge($user->preferences ?? [], $validated)])->save();

        return response()->json(['data' => ['preferences' => $user->preferencesWithDefaults()]]);
    }

    public function updateNotificationPreferences(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'types' => ['sometimes', 'array'],
            'types.*' => ['boolean'],
            'sound' => ['sometimes', 'boolean'],
            'browser' => ['sometimes', 'boolean'],
        ]);

        $current = $user->notificationPreferences();
        // Sólo se guarda lo que la persona eligió: los tipos sin tocar siguen
        // su default, que para chats nuevos depende del rol en cada workspace.
        $types = (array) ($user->preferences['notifications']['types'] ?? []);
        foreach ($validated['types'] ?? [] as $type => $enabled) {
            if (NotificationType::tryFrom($type) !== null) {
                $types[$type] = (bool) $enabled;
            }
        }

        $preferences = $user->preferences ?? [];
        $preferences['notifications'] = [
            'types' => $types,
            'sound' => $validated['sound'] ?? $current['sound'],
            'browser' => $validated['browser'] ?? $current['browser'],
        ];
        $user->forceFill(['preferences' => $preferences])->save();

        return response()->json(['data' => ['preferences' => $user->preferencesWithDefaults()]]);
    }

    /**
     * Orden de las secciones del Panel. Sin lista cerrada de ids: el front es
     * el dueño de las secciones y las nuevas no deben requerir tocar el back;
     * el regex y los max acotan lo que se guarda. null vuelve al orden de fábrica.
     */
    public function updateDashboardOrder(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'order' => ['present', 'nullable', 'array', 'max:30'],
            'order.*' => ['string', 'distinct', 'max:40', 'regex:/^[a-z][a-z0-9-]*$/'],
        ]);

        $preferences = $user->preferences ?? [];
        if ($validated['order'] === null) {
            unset($preferences['dashboard_order']);
        } else {
            $preferences['dashboard_order'] = array_values($validated['order']);
        }
        $user->forceFill(['preferences' => $preferences])->save();

        return response()->json(['data' => ['preferences' => $user->preferencesWithDefaults()]]);
    }

    /**
     * Vista de Tareas (lista, kanban, gantt o calendario) y sus filtros, por
     * workspace: los responsables filtrados son usuarios de ese workspace.
     */
    public function updateTaskViewPreferences(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'view' => ['required', 'string', 'in:lista,kanban,gantt,calendario'],
            'filters' => ['present', 'array'],
            'filters.status' => ['present', 'array', 'max:20'],
            'filters.status.*' => ['string', Rule::enum(TaskStatus::class)],
            'filters.types' => ['present', 'array', 'max:20'],
            'filters.types.*' => ['string', Rule::enum(TaskType::class)],
            'filters.assignee_ids' => ['present', 'array', 'max:200'],
            'filters.assignee_ids.*' => ['integer', 'min:1'],
            // Selector estándar de Períodos con fechas futuras (V5.27), "no-date" (Sin fecha) y, por
            // clientes viejos, los valores anteriores (overdue, today, this-week, next-7-days).
            'filters.deadline' => ['nullable', 'string', Rule::in([...ReportPeriod::PAST, ...ReportPeriod::FUTURE, 'no-date', 'overdue', 'today', 'this-week', 'next-7-days'])],
            'filters.deadline_from' => ['nullable', 'date_format:Y-m-d'],
            'filters.deadline_to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $deadline = $validated['filters']['deadline'] ?? null;
        $custom = $deadline === 'personalizado';

        // Sobre la fila guardada, no sobre $user: el middleware le cambió tenant_id en memoria
        // para este pedido, y save() lo escribiría como workspace legado del usuario.
        $stored = User::withoutGlobalScopes()->findOrFail($user->getKey());
        $preferences = $stored->preferences ?? [];
        $preferences[User::TASKS_VIEW_BY_WORKSPACE][$user->tenant_id] = [
            'view' => $validated['view'],
            'filters' => [
                'status' => array_values($validated['filters']['status']),
                'types' => array_values($validated['filters']['types']),
                'assignee_ids' => array_values(array_map('intval', $validated['filters']['assignee_ids'])),
                'deadline' => $deadline,
                'deadline_from' => $custom ? ($validated['filters']['deadline_from'] ?? null) : null,
                'deadline_to' => $custom ? ($validated['filters']['deadline_to'] ?? null) : null,
            ],
        ];
        $stored->forceFill(['preferences' => $preferences])->save();
        $user->setAttribute('preferences', $preferences);

        return response()->json(['data' => ['preferences' => $user->preferencesWithDefaults()]]);
    }

    /**
     * Canales elegidos en Chats en el workspace activo: tipos completos y
     * canales sueltos. null la borra y la bandeja vuelve a mostrar todos.
     * Cada workspace guarda la suya: elegir en uno no toca a los demás.
     */
    public function updateChatsChannels(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'selection' => ['present', 'nullable', 'array:types,channel_ids'],
        ]);
        // Una de las dos listas suele venir vacía (sólo canales sueltos o sólo tipos): `present`, no `required`.
        if ($validated['selection'] !== null) {
            $validated = $request->validate([
                'selection' => ['array:types,channel_ids'],
                'selection.types' => ['present', 'array', 'max:4'],
                'selection.types.*' => ['string', 'distinct', Rule::in(['whatsapp', 'instagram', 'facebook', 'mail'])],
                'selection.channel_ids' => ['present', 'array', 'max:200'],
                'selection.channel_ids.*' => ['integer', 'min:1', 'distinct'],
            ]);
        }

        // Sobre la fila guardada, no sobre $user: el middleware le cambió tenant_id en memoria
        // para este pedido, y save() lo escribiría como workspace legado del usuario.
        $stored = User::withoutGlobalScopes()->findOrFail($user->getKey());
        $preferences = $stored->preferences ?? [];
        $byWorkspace = $preferences[User::CHATS_CHANNELS_BY_WORKSPACE] ?? [];
        if ($validated['selection'] === null) {
            unset($byWorkspace[$user->tenant_id]);
        } else {
            $byWorkspace[$user->tenant_id] = [
                'types' => array_values($validated['selection']['types']),
                'channel_ids' => array_map('intval', array_values($validated['selection']['channel_ids'])),
            ];
        }
        if ($byWorkspace === []) {
            unset($preferences[User::CHATS_CHANNELS_BY_WORKSPACE]);
        } else {
            $preferences[User::CHATS_CHANNELS_BY_WORKSPACE] = $byWorkspace;
        }
        $stored->forceFill(['preferences' => $preferences])->save();
        $user->setAttribute('preferences', $preferences);

        return response()->json(['data' => ['preferences' => $user->preferencesWithDefaults()]]);
    }

    public function uploadAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'avatar' => [
                'required',
                'image',
                'mimes:jpeg,png,webp',
                'max:2048',
                'dimensions:max_width=4000,max_height=4000',
            ],
        ]);

        $previousPath = $user->avatar_path;

        $path = $validated['avatar']->store('avatars/'.$user->tenant_id, 'public');
        $user->forceFill(['avatar_path' => $path])->save();

        if ($previousPath !== null) {
            Storage::disk('public')->delete($previousPath);
        }

        return response()->json(['data' => ['avatar_url' => $user->avatarUrl()]]);
    }

    public function deleteAvatar(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->avatar_path !== null) {
            Storage::disk('public')->delete($user->avatar_path);
            $user->forceFill(['avatar_path' => null])->save();
        }

        return response()->json([], 204);
    }

    public function sessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        $sessions = $user->tokens()
            ->orderByDesc('last_used_at')
            ->get()
            ->map(fn ($token) => [
                'id' => $token->id,
                'name' => $token->name,
                'ip_address' => $token->ip_address,
                'user_agent' => $token->user_agent,
                'created_at' => $token->created_at,
                'last_used_at' => $token->last_used_at,
                'is_current' => $token->id === $currentTokenId,
            ]);

        return response()->json(['data' => $sessions]);
    }

    public function revokeSession(Request $request, int $tokenId): JsonResponse
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        if ($tokenId === $currentTokenId) {
            return response()->json([
                'message' => 'No podés cerrar la sesión actual desde acá. Usá "Cerrar sesión".',
            ], 422);
        }

        // El id de personal_access_tokens es secuencial y global: sin filtrar
        // por el dueño del token, cualquier usuario autenticado podría
        // revocar la sesión de otro (IDOR).
        $deleted = $user->tokens()->where('id', $tokenId)->delete();

        if ($deleted === 0) {
            return response()->json(['message' => 'Sesión no encontrada.'], 404);
        }

        return response()->json([], 204);
    }

    public function revokeOtherSessions(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()?->id;

        $user->tokens()->when(
            $currentTokenId !== null,
            fn ($query) => $query->where('id', '!=', $currentTokenId)
        )->delete();

        return response()->json([], 204);
    }
}

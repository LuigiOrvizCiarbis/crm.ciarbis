<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ChatAppearanceRule;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Apariencia de los chats: colores de los globos y fondo (color, uno de los fondos
 * prediseñados o una imagen subida), por chat, canal, vista o general.
 *
 * - Capa de la empresa (user_id null): sólo el dueño o un administrador (users.update),
 *   igual que el ancho del menú de la empresa.
 * - Capa propia: cualquier usuario, sólo para sí mismo.
 *
 * Cada regla es de un tema (claro u oscuro): lo que se elige mirando en claro no se
 * aplica en oscuro. Sin tema en el pedido (clientes viejos) se asume claro.
 *
 * La precedencia (chat > canal > vista > general; en el mismo alcance, la propia sobre la
 * de la empresa; por propiedad) se resuelve en el front: acá se guardan las reglas.
 */
class ChatAppearanceController extends Controller
{
    private const HEX = 'regex:/^#[0-9a-fA-F]{6}$/';

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'data' => $this->visibleRules($user),
            'meta' => ['can_manage_tenant' => $this->canManageTenant($user)],
        ]);
    }

    /** Guarda las mismas propiedades en varios alcances a la vez. */
    public function upsert(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            ...$this->scopeRules(),
            'appearance' => ['required', 'array'],
            'appearance.incoming_bubble' => ['sometimes', 'nullable', 'string', self::HEX],
            'appearance.outgoing_bubble' => ['sometimes', 'nullable', 'string', self::HEX],
            'appearance.background_color' => ['sometimes', 'nullable', 'string', self::HEX],
            'appearance.background_preset' => ['sometimes', 'nullable', 'string', Rule::in(ChatAppearanceRule::PRESETS)],
            'appearance.background_image_path' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $ownerId = $this->layerOwnerId($user, $validated['layer']);
        $theme = $validated['theme'] ?? 'light';
        $scopes = $this->validatedScopes($user, $validated['scopes']);
        $changes = $this->normalizeChanges($user, $validated['appearance']);

        $replacedImages = [];
        DB::transaction(function () use ($user, $ownerId, $theme, $scopes, $changes, &$replacedImages): void {
            foreach ($scopes as [$type, $value]) {
                $rule = $this->findRule($user->tenant_id, $ownerId, $type, $value, $theme)
                    ?? new ChatAppearanceRule([
                        'tenant_id' => $user->tenant_id,
                        'user_id' => $ownerId,
                        'scope_type' => $type,
                        'scope_value' => $value,
                        'theme' => $theme,
                    ]);

                $previousImage = $rule->background_image_path;
                $rule->fill($changes);

                if ($rule->isEmpty()) {
                    if ($rule->exists) {
                        $rule->delete();
                    }
                } else {
                    $rule->save();
                }

                if ($previousImage !== null && $previousImage !== $rule->background_image_path) {
                    $replacedImages[] = $previousImage;
                }
            }
        });

        $this->deleteUnusedImages($user->tenant_id, $replacedImages);

        return response()->json(['data' => $this->visibleRules($user)]);
    }

    /** "Restablecer": borra la regla de esos alcances en la capa elegida. */
    public function reset(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate($this->scopeRules());

        $ownerId = $this->layerOwnerId($user, $validated['layer']);
        $theme = $validated['theme'] ?? 'light';
        $scopes = $this->validatedScopes($user, $validated['scopes'], requireExisting: false);

        $removedImages = [];
        foreach ($scopes as [$type, $value]) {
            $rule = $this->findRule($user->tenant_id, $ownerId, $type, $value, $theme);
            if ($rule === null) {
                continue;
            }
            if ($rule->background_image_path !== null) {
                $removedImages[] = $rule->background_image_path;
            }
            $rule->delete();
        }

        $this->deleteUnusedImages($user->tenant_id, $removedImages);

        return response()->json(['data' => $this->visibleRules($user)]);
    }

    public function uploadImage(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'image' => [
                'required',
                'image',
                'mimes:jpeg,png,webp',
                'max:2048',
                'dimensions:max_width=6000,max_height=6000',
            ],
        ]);

        $path = $validated['image']->store(ChatAppearanceRule::imageDirectory($user->tenant_id), 'public');

        return response()->json([
            'data' => ['path' => $path, 'url' => ChatAppearanceRule::imageUrl($path)],
        ], 201);
    }

    /** @return array<string, mixed> */
    private function scopeRules(): array
    {
        return [
            'layer' => ['required', Rule::in(['user', 'tenant'])],
            'theme' => ['sometimes', 'nullable', Rule::in(ChatAppearanceRule::THEMES)],
            'scopes' => ['required', 'array', 'min:1', 'max:100'],
            'scopes.*.type' => ['required', Rule::in(ChatAppearanceRule::SCOPES)],
            'scopes.*.value' => ['nullable'],
        ];
    }

    private function canManageTenant(?User $user): bool
    {
        return $user !== null && ($user->isTenantOwner() || $user->can('users.update'));
    }

    private function layerOwnerId(User $user, string $layer): ?int
    {
        if ($layer === 'user') {
            return (int) $user->getKey();
        }

        abort_unless(
            $this->canManageTenant($user),
            403,
            'Sólo el dueño o un administrador puede cambiar la apariencia de la empresa.',
        );

        return null;
    }

    /**
     * Normaliza y valida cada alcance contra el tenant activo: un chat o un canal de
     * otro workspace no existe para este pedido.
     *
     * @param  array<int, array{type: string, value?: mixed}>  $scopes
     * @return list<array{0: string, 1: string|null}>
     */
    private function validatedScopes(User $user, array $scopes, bool $requireExisting = true): array
    {
        $result = [];
        foreach (array_values($scopes) as $index => $scope) {
            $type = $scope['type'];
            $raw = $scope['value'] ?? null;
            $value = $raw === null ? null : (string) $raw;
            $field = "scopes.$index.value";

            if ($type === ChatAppearanceRule::SCOPE_GENERAL) {
                $value = null;
            } elseif ($value === null || $value === '') {
                throw ValidationException::withMessages([$field => 'Falta el valor del alcance.']);
            } elseif ($type === ChatAppearanceRule::SCOPE_VIEW) {
                if (! in_array($value, ChatAppearanceRule::VIEWS, true)) {
                    throw ValidationException::withMessages([$field => 'Vista inválida.']);
                }
            } else {
                if (! ctype_digit($value)) {
                    throw ValidationException::withMessages([$field => 'Identificador inválido.']);
                }
                if ($requireExisting) {
                    $model = $type === ChatAppearanceRule::SCOPE_CHAT ? Conversation::class : Channel::class;
                    $exists = $model::query()->where('tenant_id', $user->tenant_id)->whereKey((int) $value)->exists();
                    if (! $exists) {
                        throw ValidationException::withMessages([$field => 'No existe en este espacio de trabajo.']);
                    }
                }
            }

            $result["$type|$value"] = [$type, $value];
        }

        return array_values($result);
    }

    /**
     * Sólo cambia las propiedades enviadas (null = heredar del alcance siguiente).
     * El fondo es una sola elección: prediseñado o imagen.
     *
     * @param  array<string, mixed>  $appearance
     * @return array<string, string|null>
     */
    private function normalizeChanges(User $user, array $appearance): array
    {
        $changes = [];
        foreach (['incoming_bubble', 'outgoing_bubble', 'background_color'] as $key) {
            if (array_key_exists($key, $appearance)) {
                $changes[$key] = $appearance[$key] === null ? null : strtolower($appearance[$key]);
            }
        }

        if (array_key_exists('background_preset', $appearance) || array_key_exists('background_image_path', $appearance)) {
            $preset = $appearance['background_preset'] ?? null;
            $path = $appearance['background_image_path'] ?? null;

            if ($preset !== null && $path !== null) {
                throw ValidationException::withMessages([
                    'appearance.background_preset' => 'Elegí un fondo prediseñado o una imagen, no los dos.',
                ]);
            }

            if ($path !== null) {
                // Sólo imágenes subidas por este tenant: nada de rutas arbitrarias del disco.
                $directory = ChatAppearanceRule::imageDirectory($user->tenant_id).'/';
                $valid = str_starts_with($path, $directory)
                    && ! str_contains($path, '..')
                    && preg_match('#^[A-Za-z0-9/_\-.]+$#', $path) === 1
                    && Storage::disk('public')->exists($path);
                if (! $valid) {
                    throw ValidationException::withMessages(['appearance.background_image_path' => 'Imagen inválida.']);
                }
            }

            $changes['background_preset'] = $preset;
            $changes['background_image_path'] = $path;
        }

        return $changes;
    }

    private function findRule(int $tenantId, ?int $ownerId, string $type, ?string $value, string $theme): ?ChatAppearanceRule
    {
        return ChatAppearanceRule::query()
            ->where('tenant_id', $tenantId)
            ->where('theme', $theme)
            ->where('scope_type', $type)
            ->when($ownerId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $ownerId))
            ->when($value === null, fn ($q) => $q->whereNull('scope_value'), fn ($q) => $q->where('scope_value', $value))
            ->first();
    }

    /** @return list<array<string, mixed>> */
    private function visibleRules(User $user): array
    {
        return ChatAppearanceRule::query()
            ->where('tenant_id', $user->tenant_id)
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $user->getKey()))
            ->orderBy('id')
            ->get()
            ->map(fn (ChatAppearanceRule $rule) => $rule->toApi())
            ->values()
            ->all();
    }

    /** @param  list<string>  $paths */
    private function deleteUnusedImages(int $tenantId, array $paths): void
    {
        foreach (array_unique($paths) as $path) {
            $stillUsed = ChatAppearanceRule::query()
                ->where('tenant_id', $tenantId)
                ->where('background_image_path', $path)
                ->exists();
            if (! $stillUsed) {
                Storage::disk('public')->delete($path);
            }
        }
    }
}

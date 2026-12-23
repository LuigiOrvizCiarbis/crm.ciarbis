<?php

namespace App\Services;

use App\Models\Locality;
use App\Models\NeighborhoodFavorite;
use App\Models\NeighborhoodFavoriteOwner;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Barrios favoritos del selector de zona.
 *
 * Tres maneras de ver y editar la lista ("scope"):
 * - default: quien gestiona los campos de contacto (owner/admin, permiso
 *   contact_fields.manage) edita los favoritos por defecto de la empresa.
 * - personal: el resto ve el default más los que sumó; puede reordenar todo y
 *   sumar, pero no quitar los del default. Su orden no cambia el default.
 * - own: un usuario que el owner habilitó tiene su propia lista, sin el
 *   default, y la maneja entera.
 */
class NeighborhoodFavoritesService
{
    public const SCOPE_DEFAULT = 'default';

    public const SCOPE_PERSONAL = 'personal';

    public const SCOPE_OWN = 'own';

    public const MAX_ITEMS = 200;

    public function scopeFor(User $user): string
    {
        if ($user->can('contact_fields.manage')) {
            return self::SCOPE_DEFAULT;
        }

        return $this->hasOwnFavorites($user) ? self::SCOPE_OWN : self::SCOPE_PERSONAL;
    }

    public function hasOwnFavorites(User $user): bool
    {
        return NeighborhoodFavoriteOwner::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * @return array{scope: string, data: list<array{name: string, locked: bool}>}
     */
    public function listFor(User $user, Locality $locality): array
    {
        $scope = $this->scopeFor($user);

        if ($scope === self::SCOPE_DEFAULT) {
            $items = array_map(fn (string $n) => ['name' => $n, 'locked' => false], $this->names($user->tenant_id, null, $locality->id));
        } elseif ($scope === self::SCOPE_OWN) {
            $items = array_map(fn (string $n) => ['name' => $n, 'locked' => false], $this->names($user->tenant_id, $user->id, $locality->id));
        } else {
            $items = $this->personalView($user, $locality);
        }

        return ['scope' => $scope, 'data' => $items];
    }

    /**
     * @param  list<string>  $names  lista completa, en el orden deseado
     * @return array{scope: string, data: list<array{name: string, locked: bool}>}
     */
    public function saveFor(User $user, Locality $locality, array $names): array
    {
        $names = $this->clean($names);
        $scope = $this->scopeFor($user);

        DB::transaction(function () use ($user, $locality, $names, $scope): void {
            if ($scope === self::SCOPE_DEFAULT) {
                $this->replace($user->tenant_id, null, $locality->id, $names, fn () => true);

                return;
            }

            if ($scope === self::SCOPE_OWN) {
                $this->replace($user->tenant_id, $user->id, $locality->id, $names, fn () => true);

                return;
            }

            // personal: los del default no se pueden quitar; si faltan, van al final.
            $defaults = $this->names($user->tenant_id, null, $locality->id);
            $folded = array_map('mb_strtolower', $names);
            foreach ($defaults as $d) {
                if (! in_array(mb_strtolower($d), $folded, true)) {
                    $names[] = $d;
                }
            }
            $defaultFolded = array_map('mb_strtolower', $defaults);
            $this->replace(
                $user->tenant_id,
                $user->id,
                $locality->id,
                $names,
                fn (string $n) => ! in_array(mb_strtolower($n), $defaultFolded, true),
            );
        });

        return $this->listFor($user, $locality);
    }

    /**
     * @return list<array{name: string, locked: bool}>
     */
    private function personalView(User $user, Locality $locality): array
    {
        $defaults = $this->names($user->tenant_id, null, $locality->id);
        $defaultFolded = array_map('mb_strtolower', $defaults);

        $personal = NeighborhoodFavorite::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)
            ->where('user_id', $user->id)
            ->where('locality_id', $locality->id)
            ->orderBy('position')
            ->orderBy('id')
            ->get(['name', 'is_own']);

        $out = [];
        $seen = [];
        foreach ($personal as $row) {
            $key = mb_strtolower($row->name);
            $inDefault = in_array($key, $defaultFolded, true);
            // Un favorito del default que el owner sacó deja de aparecer, salvo
            // que el usuario lo haya sumado por su cuenta.
            if (! $row->is_own && ! $inDefault) {
                continue;
            }
            $out[] = ['name' => $row->name, 'locked' => $inDefault];
            $seen[$key] = true;
        }
        // Los del default que el usuario todavía no ordenó, al final.
        foreach ($defaults as $d) {
            if (! isset($seen[mb_strtolower($d)])) {
                $out[] = ['name' => $d, 'locked' => true];
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function names(int $tenantId, ?int $userId, int $localityId): array
    {
        return NeighborhoodFavorite::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('locality_id', $localityId)
            ->when($userId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $userId))
            ->orderBy('position')
            ->orderBy('id')
            ->pluck('name')
            ->all();
    }

    /**
     * @param  list<string>  $names
     * @param  callable(string): bool  $isOwn
     */
    private function replace(int $tenantId, ?int $userId, int $localityId, array $names, callable $isOwn): void
    {
        NeighborhoodFavorite::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('locality_id', $localityId)
            ->when($userId === null, fn ($q) => $q->whereNull('user_id'), fn ($q) => $q->where('user_id', $userId))
            ->delete();

        $now = now();
        $rows = [];
        foreach (array_values($names) as $i => $name) {
            $rows[] = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'locality_id' => $localityId,
                'name' => $name,
                'is_own' => $isOwn($name),
                'position' => $i,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        if ($rows !== []) {
            NeighborhoodFavorite::insert($rows);
        }
    }

    /**
     * @param  array<int, mixed>  $names
     * @return list<string>
     */
    private function clean(array $names): array
    {
        $out = [];
        $seen = [];
        foreach ($names as $n) {
            if (! is_string($n)) {
                continue;
            }
            $n = trim(preg_replace('/\s+/u', ' ', $n) ?? '');
            $key = mb_strtolower($n);
            if ($n === '' || mb_strlen($n) > 160 || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $n;
        }

        return array_slice($out, 0, self::MAX_ITEMS);
    }
}

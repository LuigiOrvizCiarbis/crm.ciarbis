<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Prioridad del cliente, por tenant. Las de sistema (baja/media/alta/urgente)
 * no se renombran, no se borran y su "va a Prioritarios" es fijo: sólo
 * urgente va. Un contacto sin prioridad cuenta como baja.
 *
 * @property int $id
 * @property int $tenant_id
 * @property string|null $system_key
 * @property string $name
 * @property string $color
 * @property int $sort_order
 * @property bool $goes_to_priority
 */
class ContactPriority extends Model
{
    use BelongsToTenant;

    public const SYSTEM_KEYS = ['baja', 'media', 'alta', 'urgente'];

    protected $fillable = [
        'tenant_id',
        'system_key',
        'name',
        'color',
        'sort_order',
        'goes_to_priority',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'goes_to_priority' => 'boolean',
    ];

    protected $appends = ['is_system'];

    public function getIsSystemAttribute(): bool
    {
        return $this->system_key !== null;
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class, 'priority_id');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Prioridades con que arranca cada tenant.
     *
     * @return list<array{system_key: string|null, name: string, color: string, sort_order: int, goes_to_priority: bool}>
     */
    public static function defaultRows(): array
    {
        return [
            ['system_key' => 'baja', 'name' => 'Baja', 'color' => '#94a3b8', 'sort_order' => 10, 'goes_to_priority' => false],
            ['system_key' => 'media', 'name' => 'Media', 'color' => '#3b82f6', 'sort_order' => 20, 'goes_to_priority' => false],
            ['system_key' => 'alta', 'name' => 'Alta', 'color' => '#f59e0b', 'sort_order' => 30, 'goes_to_priority' => false],
            ['system_key' => 'urgente', 'name' => 'Urgente', 'color' => '#ef4444', 'sort_order' => 40, 'goes_to_priority' => true],
            ['system_key' => null, 'name' => 'Bronce', 'color' => '#b45309', 'sort_order' => 50, 'goes_to_priority' => true],
            ['system_key' => null, 'name' => 'Plata', 'color' => '#9ca3af', 'sort_order' => 60, 'goes_to_priority' => true],
            ['system_key' => null, 'name' => 'Oro', 'color' => '#eab308', 'sort_order' => 70, 'goes_to_priority' => true],
            ['system_key' => null, 'name' => 'Diamante', 'color' => '#06b6d4', 'sort_order' => 80, 'goes_to_priority' => true],
            ['system_key' => null, 'name' => 'VIP', 'color' => '#a855f7', 'sort_order' => 90, 'goes_to_priority' => true],
        ];
    }

    /** Valor fijo de "va a Prioritarios" de cada prioridad de sistema. */
    public static function systemFlag(string $systemKey): bool
    {
        return $systemKey === 'urgente';
    }

    /**
     * Creación perezosa: un tenant sin prioridades recibe todas las de
     * defecto; uno que ya tiene alguna sólo recupera las de sistema que
     * falten (las editables que borró no vuelven).
     */
    public static function ensureDefaultsFor(int $tenantId): void
    {
        $existing = DB::table('contact_priorities')->where('tenant_id', $tenantId)->pluck('system_key');
        $rows = $existing->isEmpty()
            ? self::defaultRows()
            : array_values(array_filter(
                self::defaultRows(),
                fn (array $row) => $row['system_key'] !== null && ! $existing->contains($row['system_key']),
            ));

        if ($rows === []) {
            return;
        }

        $now = now();
        DB::table('contact_priorities')->insertOrIgnore(array_map(
            fn (array $row) => [...$row, 'tenant_id' => $tenantId, 'created_at' => $now, 'updated_at' => $now],
            $rows,
        ));
    }
}

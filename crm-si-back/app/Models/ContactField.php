<?php

namespace App\Models;

use App\Enums\ContactFieldType;
use App\Models\Concerns\BelongsToTenant;
use App\Support\ContactFieldRegistry;
use App\Support\FixedFieldChoices;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Auth;

/**
 * @property int $id
 * @property int $tenant_id
 * @property string $key
 * @property string $label
 * @property ContactFieldType $type
 * @property array<string, mixed>|null $options
 * @property bool $is_required
 * @property bool $is_unique
 * @property int $display_order
 */
class ContactField extends Model
{
    use BelongsToTenant;
    use SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'key',
        'label',
        'type',
        'options',
        'is_required',
        'is_unique',
        'display_order',
    ];

    /**
     * Per-request memo cache so the same tenant's schema is loaded once.
     *
     * @var array<int, Collection<int, self>>
     */
    protected static array $tenantCache = [];

    protected function casts(): array
    {
        return [
            'type' => ContactFieldType::class,
            'options' => 'array',
            'is_required' => 'boolean',
            'is_unique' => 'boolean',
            'is_system' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    /**
     * @return Collection<int, self>
     */
    public static function forCurrentTenant(): Collection
    {
        $tenantId = Auth::user()?->tenant_id;

        if (! $tenantId) {
            return new Collection;
        }

        return self::forTenant($tenantId);
    }

    /**
     * @return Collection<int, self>
     */
    public static function forTenant(int $tenantId): Collection
    {
        if (! isset(self::$tenantCache[$tenantId])) {
            self::$tenantCache[$tenantId] = self::query()
                ->where('tenant_id', $tenantId)
                ->orderBy('display_order')
                ->orderBy('id')
                ->get();
        }

        return self::$tenantCache[$tenantId];
    }

    /**
     * Deja creados los campos fijos del tenant (idempotente). Un campo con la
     * misma clave se reusa con su tipo, opciones y datos; uno borrado se
     * restaura, porque sus valores siguen en custom_data.
     */
    public static function ensureFixedFor(int $tenantId): void
    {
        $fixed = ContactFieldRegistry::fixed();
        $existing = self::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('key', array_column($fixed, 'key'))
            ->get()
            ->keyBy('key');

        // Los fijos van primero; los propios del tenant conservan su orden relativo detrás.
        $missing = array_filter($fixed, fn (array $field) => ! $existing->has($field['key']));
        if ($missing !== []) {
            self::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->whereNotIn('key', array_column($fixed, 'key'))
                ->increment('display_order', count($fixed));
        }

        foreach ($fixed as $position => $definition) {
            /** @var self|null $field */
            $field = $existing->get($definition['key']);
            if ($field === null) {
                $field = new self([
                    'tenant_id' => $tenantId,
                    'key' => $definition['key'],
                    'label' => $definition['label'],
                    'type' => $definition['type'],
                    'options' => $definition['options'],
                    'is_required' => false,
                    'is_unique' => false,
                    'display_order' => $position,
                ]);
            } elseif ($field->trashed()) {
                $field->deleted_at = null;
            }

            // Un campo de texto que ya existía toma el selector del fijo (ej. Ciudad); el valor sigue siendo texto.
            $picker = $definition['options']['picker'] ?? null;
            if ($picker !== null && $field->type?->value === $definition['type'] && empty($field->options['picker'])) {
                $field->options = [...($field->options ?? []), 'picker' => $picker];
            }

            // Opciones de fábrica (Tipo de cliente): las que falten se suman. Si el
            // tenant ya tenía sus opciones, las nuevas entran desactivadas para no
            // cambiarle lo que ve; el owner las activa en Ajustes › Campos.
            $factory = (array) ($definition['options']['choices'] ?? []);
            if ($factory !== [] && in_array($field->type?->value, ['select', 'multi_select'], true)) {
                $options = $field->options ?? [];
                $current = array_values((array) ($options['choices'] ?? []));
                $add = FixedFieldChoices::missing($current, $factory);
                if ($add !== []) {
                    $options['choices'] = [...$current, ...$add];
                    if ($field->exists && $current !== []) {
                        $options['disabled_choices'] = array_values(array_unique([...(array) ($options['disabled_choices'] ?? []), ...$add]));
                    }
                    $field->options = $options;
                }
            }

            $field->is_system = true;
            $field->save();
        }

        self::clearTenantCache($tenantId);
    }

    public static function clearTenantCache(?int $tenantId = null): void
    {
        if ($tenantId === null) {
            self::$tenantCache = [];

            return;
        }

        unset(self::$tenantCache[$tenantId]);
    }

    protected static function booted(): void
    {
        $invalidate = function (self $model): void {
            self::clearTenantCache($model->tenant_id);
        };

        self::created($invalidate);
        self::updated($invalidate);
        self::deleted($invalidate);
        self::restored($invalidate);
    }
}

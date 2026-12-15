<?php

namespace App\Services\Catalog;

use App\Enums\ContactFieldType;
use App\Models\Product;
use App\Models\ProductField;
use App\Services\WooCommerceCatalogWriter;
use App\Services\ZonaProp\ZonaPropCatalogWriter;

/**
 * Campos del catálogo que completan los syncs externos (WooCommerce, ZonaProp).
 * La fuente externa es la de verdad: lo que gestiona el sync se bloquea en el
 * CRM (edición, import) porque el próximo sync lo pisaría.
 */
class ManagedProductFields
{
    /** Columnas de products que pisa cualquier sync externo. */
    public const COLUMNS = ['name', 'price', 'description', 'is_active'];

    /**
     * Claves bloqueadas del producto según su fuente; vacío si no viene de un sync.
     *
     * @return list<string>
     */
    public static function forProduct(Product $product): array
    {
        return match ($product->source) {
            WooCommerceCatalogWriter::SOURCE => self::keys($product->tenant_id, WooCommerceCatalogWriter::MANAGED_FIELDS),
            ZonaPropCatalogWriter::SOURCE => self::keys($product->tenant_id, ZonaPropCatalogWriter::MANAGED_FIELDS),
            default => [],
        };
    }

    /**
     * Mensaje de validación al intentar cambiar un dato bloqueado.
     */
    public static function lockedMessage(?string $source): string
    {
        return match ($source) {
            ZonaPropCatalogWriter::SOURCE => 'Este dato viene de ZonaProp: cambialo en ZonaProp.',
            default => 'Este dato se sincroniza desde WooCommerce: modificalo en la tienda.',
        };
    }

    /**
     * Columnas propias más los campos gestionados que existen con el tipo
     * esperado. Un campo propio del tenant con la misma clave y otro tipo no lo
     * escribe el sync (ver prepare), así que sigue siendo editable.
     *
     * @param  array<string, array{label: string, type: ContactFieldType}>  $definitions
     * @return list<string>
     */
    public static function keys(int $tenantId, array $definitions): array
    {
        $fields = ProductField::forTenant($tenantId)->keyBy('key');
        $customKeys = array_filter(
            array_keys($definitions),
            fn (string $key): bool => $fields->get($key)?->type === $definitions[$key]['type'],
        );

        return [...self::COLUMNS, ...$customKeys];
    }

    /**
     * Deja listos los campos gestionados: crea los que faltan y suma a las
     * opciones de los select los valores nuevos. No resucita campos que el
     * tenant borró ni pisa uno propio con otro tipo: esos se omiten y se
     * informan como skipped.
     *
     * @param  array<string, array{label: string, type: ContactFieldType}>  $definitions
     * @param  array<string, list<string>>  $requiredChoices  Opciones que tienen que existir, por clave.
     * @return array{fields: array<string, ProductField>, skipped: list<string>}
     */
    public function prepare(int $tenantId, array $definitions, array $requiredChoices): array
    {
        // Sin global scopes: incluye los borrados (soft delete) para no resucitarlos.
        $existing = ProductField::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->whereIn('key', array_keys($definitions))
            ->get()
            ->keyBy('key');

        $fields = [];
        $skipped = [];
        foreach ($definitions as $key => $definition) {
            $field = $existing->get($key);

            if ($field?->trashed()) {
                continue;
            }

            if ($field && $field->type !== $definition['type']) {
                $skipped[] = $field->label;

                continue;
            }

            $field ??= $this->createField($tenantId, $key, $definition);
            $this->ensureChoices($field, $requiredChoices[$key] ?? []);
            $fields[$key] = $field;
        }

        return ['fields' => $fields, 'skipped' => $skipped];
    }

    /**
     * @param  array{label: string, type: ContactFieldType}  $definition
     */
    private function createField(int $tenantId, string $key, array $definition): ProductField
    {
        $type = $definition['type'];

        return ProductField::create([
            'tenant_id' => $tenantId,
            'key' => $key,
            'label' => $definition['label'],
            'type' => $type,
            'options' => $type->requiresOptions() ? ['choices' => []] : null,
            'is_required' => false,
            'is_unique' => false,
            'display_order' => (int) ProductField::withoutGlobalScopes()->where('tenant_id', $tenantId)->max('display_order') + 1,
        ]);
    }

    /**
     * Un valor de select que no está entre las opciones del campo no pasa la
     * validación al editar el producto: se agregan antes de escribirlo.
     *
     * @param  list<string>  $choices
     */
    private function ensureChoices(ProductField $field, array $choices): void
    {
        if (! in_array($field->type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true)) {
            return;
        }

        $options = $field->options ?? [];
        $current = array_values(array_filter((array) ($options['choices'] ?? []), 'is_string'));
        $missing = array_values(array_diff($choices, $current));

        if ($missing === []) {
            return;
        }

        $options['choices'] = [...$current, ...$missing];
        $field->options = $options;
        $field->save();
    }
}

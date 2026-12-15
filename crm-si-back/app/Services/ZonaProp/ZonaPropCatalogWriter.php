<?php

namespace App\Services\ZonaProp;

use App\Enums\ContactFieldType;
use App\Models\Product;
use App\Models\ProductField;
use App\Services\Catalog\ManagedProductFields;
use Illuminate\Support\Str;

/**
 * Escribe en el catálogo los avisos de ZonaProp que devuelve el actor de Apify.
 * ZonaProp es la fuente de verdad: los avisos se identifican por
 * source='zonaprop' + external_id (id del aviso) y cada sync pisa los datos que
 * gestiona (columnas propias + MANAGED_FIELDS).
 */
class ZonaPropCatalogWriter
{
    public const SOURCE = 'zonaprop';

    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const UNCHANGED = 'unchanged';

    /**
     * Datos del aviso que completa el sync. Viven en custom_data para que la
     * búsqueda, los filtros y la IA los usen como cualquier otro campo.
     * image_url comparte clave (y tipo) con el sync de WooCommerce.
     *
     * @var array<string, array{label: string, type: ContactFieldType}>
     */
    public const MANAGED_FIELDS = [
        'operation' => ['label' => 'Operación', 'type' => ContactFieldType::Select],
        'property_type' => ['label' => 'Tipo de propiedad', 'type' => ContactFieldType::Select],
        'currency' => ['label' => 'Moneda', 'type' => ContactFieldType::Select],
        'expenses_ars' => ['label' => 'Expensas (ARS)', 'type' => ContactFieldType::Number],
        'address' => ['label' => 'Dirección', 'type' => ContactFieldType::Text],
        'neighborhood' => ['label' => 'Barrio', 'type' => ContactFieldType::Text],
        'city' => ['label' => 'Ciudad', 'type' => ContactFieldType::Text],
        'rooms' => ['label' => 'Ambientes', 'type' => ContactFieldType::Number],
        'bedrooms' => ['label' => 'Dormitorios', 'type' => ContactFieldType::Number],
        'bathrooms' => ['label' => 'Baños', 'type' => ContactFieldType::Number],
        'parking_spaces' => ['label' => 'Cocheras', 'type' => ContactFieldType::Number],
        'total_area_m2' => ['label' => 'Superficie total (m²)', 'type' => ContactFieldType::Number],
        'covered_area_m2' => ['label' => 'Superficie cubierta (m²)', 'type' => ContactFieldType::Number],
        'age_years' => ['label' => 'Antigüedad (años)', 'type' => ContactFieldType::Number],
        'condition' => ['label' => 'Estado', 'type' => ContactFieldType::Select],
        'image_url' => ['label' => 'Imagen', 'type' => ContactFieldType::Url],
        'listing_url' => ['label' => 'Link en ZonaProp', 'type' => ContactFieldType::Url],
    ];

    private const OPERATION_LABELS = [
        'venta' => 'Venta',
        'alquiler' => 'Alquiler',
        'alquiler-temporal' => 'Alquiler temporal',
    ];

    // El actor normaliza los tipos conocidos en inglés; los demás llegan como
    // los nombra ZonaProp (p. ej. "Desarrollos verticales") y se usan tal cual.
    private const PROPERTY_TYPE_LABELS = [
        'apartment' => 'Departamento',
        'house' => 'Casa',
        'ph' => 'PH',
        'land' => 'Terreno',
        'office' => 'Oficina',
        'commercial' => 'Local comercial',
        'garage' => 'Cochera',
        'warehouse' => 'Galpón',
        'country' => 'Country / barrio cerrado',
        'hotel' => 'Hotel',
        'building' => 'Edificio',
    ];

    private const CURRENCIES = ['USD', 'ARS'];

    // Tope de products.price (decimal 12,2).
    private const MAX_PRICE = 9_999_999_999.99;

    private const MAX_CHOICE_LENGTH = 120;

    public function __construct(private ManagedProductFields $managedFields) {}

    /**
     * Deja listos los campos gestionados, con los valores nuevos de los select
     * de esta página como opciones.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{fields: array<string, ProductField>, skipped: list<string>}
     */
    public function prepareFields(int $tenantId, array $items): array
    {
        $propertyTypes = [];
        $conditions = [];
        foreach ($items as $item) {
            $propertyTypes[] = $this->propertyType($item);
            $conditions[] = $this->condition($item);
        }

        return $this->managedFields->prepare($tenantId, self::MANAGED_FIELDS, [
            'operation' => array_values(self::OPERATION_LABELS),
            'currency' => self::CURRENCIES,
            'property_type' => array_values(array_unique(array_filter($propertyTypes))),
            'condition' => array_values(array_unique(array_filter($conditions))),
        ]);
    }

    /**
     * Título y foto de un aviso, para que la persona reconozca su inmobiliaria.
     *
     * @param  array<string, mixed>  $item
     * @return array{title: string, image_url: ?string}
     */
    public function previewSample(array $item): array
    {
        return [
            'title' => Str::limit($this->text($item['title'] ?? null) ?? 'Propiedad', Product::NAME_MAX_LENGTH, ''),
            'image_url' => $this->text(is_array($item['photos'] ?? null) ? ($item['photos'][0] ?? null) : null),
        ];
    }

    /**
     * Crea o actualiza el producto de un aviso. Devuelve si se creó, si cambió
     * algún dato o si quedó igual (marcarlo como visto en la corrida no cuenta).
     *
     * @param  array<string, mixed>  $item  Fila del dataset (con listingId).
     * @param  array<string, ProductField>  $fields  Campos gestionados utilizables.
     * @return self::CREATED|self::UPDATED|self::UNCHANGED
     */
    public function upsertProduct(int $tenantId, array $item, array $fields, string $runId): string
    {
        $externalId = (string) $item['listingId'];

        $product = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('source', self::SOURCE)
            ->where('external_id', $externalId)
            ->first()
            ?? new Product(['tenant_id' => $tenantId, 'source' => self::SOURCE, 'external_id' => $externalId]);

        [$price, $currency] = $this->price($item);
        $values = [
            'operation' => self::OPERATION_LABELS[Str::slug((string) ($item['transactionType'] ?? ''))] ?? null,
            'property_type' => $this->propertyType($item),
            'currency' => $currency,
            'expenses_ars' => $this->positiveNumber($item['expensesArs'] ?? null),
            'address' => $this->text($item['address'] ?? null),
            'neighborhood' => $this->text($item['neighborhood'] ?? null),
            'city' => $this->text($item['city'] ?? null),
            'rooms' => $this->positiveNumber($item['rooms'] ?? null),
            'bedrooms' => $this->positiveNumber($item['bedrooms'] ?? null),
            'bathrooms' => $this->positiveNumber($item['bathrooms'] ?? null),
            'parking_spaces' => $this->positiveNumber($item['parkingSpaces'] ?? null),
            'total_area_m2' => $this->positiveNumber($item['totalAreaM2'] ?? null),
            'covered_area_m2' => $this->positiveNumber($item['coveredAreaM2'] ?? null),
            'age_years' => is_numeric($item['age'] ?? null) ? (int) $item['age'] : null,
            'condition' => $this->condition($item),
            'image_url' => $this->text(is_array($item['photos'] ?? null) ? ($item['photos'][0] ?? null) : null),
            'listing_url' => $this->text($item['url'] ?? null),
        ];

        $product->fill([
            'name' => Str::limit($this->text($item['title'] ?? null) ?? $this->fallbackName($values), Product::NAME_MAX_LENGTH, ''),
            'price' => $price,
            'description' => $this->description($item['description'] ?? null),
            // El actor solo devuelve avisos publicados: si llegó, está activo.
            'is_active' => true,
            'requires_shipping' => false,
            'external_sync_run_id' => $runId,
            'custom_data' => array_replace($product->custom_data ?? [], array_intersect_key($values, $fields)),
        ]);
        $status = match (true) {
            ! $product->exists => self::CREATED,
            array_diff(array_keys($product->getDirty()), ['external_sync_run_id']) !== [] => self::UPDATED,
            default => self::UNCHANGED,
        };
        $product->save();

        return $status;
    }

    /**
     * Desactiva los avisos que no aparecieron ni en la corrida $runId ni en la
     * anterior completada (vendidos, pausados o dados de baja). Una sola
     * ausencia no alcanza: ZonaProp reordena el listado mientras el actor lo
     * pagina, y un aviso publicado puede saltearse en una corrida. No se
     * borran para no perder el historial que los referencia.
     */
    public function deactivateMissing(int $tenantId, string $runId, ?string $previousRunId): int
    {
        $seen = array_values(array_filter([$runId, $previousRunId]));

        return Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('source', self::SOURCE)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('external_sync_run_id')->orWhereNotIn('external_sync_run_id', $seen))
            ->update(['is_active' => false, 'updated_at' => now()]);
    }

    /**
     * Precio en la moneda en que se publicó el aviso. "Consultar precio" llega
     * sin precio: queda null.
     *
     * @param  array<string, mixed>  $item
     * @return array{0: ?float, 1: ?string}
     */
    private function price(array $item): array
    {
        $usd = $this->positiveNumber($item['priceUsd'] ?? null);
        $ars = $this->positiveNumber($item['priceArs'] ?? null);
        $display = strtoupper((string) ($item['priceDisplayCurrency'] ?? ''));

        [$price, $currency] = match (true) {
            $display === 'ARS' && $ars !== null => [$ars, 'ARS'],
            $usd !== null => [$usd, 'USD'],
            $ars !== null => [$ars, 'ARS'],
            default => [null, null],
        };

        return $price !== null && $price <= self::MAX_PRICE ? [(float) $price, $currency] : [null, null];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function propertyType(array $item): ?string
    {
        $type = $this->text($item['propertyType'] ?? null);

        return $type === null ? null : Str::limit(self::PROPERTY_TYPE_LABELS[Str::lower($type)] ?? $type, self::MAX_CHOICE_LENGTH, '');
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function condition(array $item): ?string
    {
        $condition = $this->text($item['condition'] ?? null);

        return $condition === null ? null : Str::limit(Str::ucfirst(Str::lower($condition)), self::MAX_CHOICE_LENGTH, '');
    }

    /**
     * "Departamento en Palermo" para avisos sin título.
     *
     * @param  array<string, mixed>  $values
     */
    private function fallbackName(array $values): string
    {
        $type = $values['property_type'] ?? 'Propiedad';
        $place = $values['neighborhood'] ?? $values['city'] ?? null;

        return $place === null ? $type : "{$type} en {$place}";
    }

    /**
     * 0 es "sin dato" en el actor (p. ej. expensas o cocheras): queda null.
     */
    private function positiveNumber(mixed $value): int|float|null
    {
        if (! is_numeric($value) || $value <= 0) {
            return null;
        }

        return $value + 0;
    }

    private function description(mixed $value): ?string
    {
        $text = is_string($value) ? $this->text(Str::of($value)->stripTags()->squish()->value()) : null;

        return $text === null ? null : Str::limit($text, Product::DESCRIPTION_MAX_LENGTH, '');
    }

    private function text(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $text = trim(html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return $text === '' ? null : $text;
    }
}

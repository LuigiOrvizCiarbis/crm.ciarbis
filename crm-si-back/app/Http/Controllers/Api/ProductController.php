<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContactFieldType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ImportProductsRequest;
use App\Http\Resources\ProductResource;
use App\Models\Product;
use App\Models\ProductField;
use App\Rules\ValidProductCustomData;
use App\Services\Catalog\ManagedProductFields;
use App\Services\ProductImportService;
use App\Support\CustomFieldFilterQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\JsonResponse;

class ProductController extends Controller
{
    /** Keys de ProductField que son columnas de `products`, no datos de custom_data. */
    private const NATIVE_KEYS = ['name', 'price', 'description', 'is_active'];

    /** Campo Moneda que crea el sync de ZonaProp; acota el filtro de precio. */
    private const CURRENCY_FIELD_KEY = 'currency';

    public function index(Request $request): JsonResponse
    {
        $this->authorizeView($request);

        // El listado solo muestra cuántas variantes hay; el detalle (show) las trae.
        $query = Product::query()->withCount('variants')->orderBy('name');

        if ($request->filled('search')) {
            $search = trim((string) $request->query('search'));
            $query->where(function ($q) use ($search) {
                $q->whereLike('name', "%{$search}%", caseSensitive: false)
                    ->orWhereLike('description', "%{$search}%", caseSensitive: false);
            });
        }

        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->filled('source')) {
            $query->where('source', (string) $request->query('source'));
        }

        $this->applyPriceFilter($query, $request);

        // price/description/is_active pueden figurar como ProductField, pero son
        // columnas: sus keys nunca apuntan a custom_data.
        CustomFieldFilterQuery::apply(
            $query,
            $request,
            fn () => ProductField::forCurrentTenant()->reject(fn (ProductField $field) => in_array($field->key, self::NATIVE_KEYS, true)),
        );

        // Los orígenes de todo el catálogo (no solo del resultado): el filtro de
        // origen se ofrece solo si hay más de uno, filtre lo que se filtre.
        $sources = Product::query()->distinct()->orderBy('source')->pluck('source');

        return ProductResource::collection($query->get())
            ->additional(['meta' => ['sources' => $sources]])
            ->response();
    }

    /**
     * El precio es una columna, pero el front lo filtra como un campo más
     * (`custom_range[price]`, `custom_empty[price]`) para compartir formato de
     * URL con los campos custom. Si el catálogo tiene el campo Moneda (ZonaProp),
     * el rango llega con `custom_range[price][currency]` y se acota a esa
     * moneda: un rango sobre ARS y USD mezclados no significa nada.
     */
    private function applyPriceFilter(Builder $query, Request $request): void
    {
        if (CustomFieldFilterQuery::isTruthyFlag($request->query('custom_empty')['price'] ?? null)) {
            $query->whereNull('price');
        }

        $range = $request->query('custom_range')['price'] ?? null;
        [$from, $to] = CustomFieldFilterQuery::numericBounds($range);
        if ($from === null && $to === null) {
            return;
        }

        if ($from !== null) {
            $query->where('price', '>=', $from);
        }
        if ($to !== null) {
            $query->where('price', '<=', $to);
        }

        $currency = is_array($range) && is_string($range['currency'] ?? null) ? $range['currency'] : null;
        $currencyField = ProductField::forCurrentTenant()->firstWhere('key', self::CURRENCY_FIELD_KEY);
        if ($currency !== null && $currencyField?->type === ContactFieldType::Select) {
            $query->whereCustomField(self::CURRENCY_FIELD_KEY, $currency);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $validated = $request->validate($this->rules($request));

        $product = Product::create([
            ...$validated,
            'tenant_id' => $request->user()->tenant_id,
            'created_by' => $request->user()->id,
            'source' => 'manual',
        ]);

        return (new ProductResource($product))->response()->setStatusCode(201);
    }

    public function show(Request $request, Product $product): JsonResponse
    {
        $this->authorizeView($request);
        $this->authorizeTenant($request, $product->tenant_id);

        return (new ProductResource($product->load('variants')))->response();
    }

    public function update(Request $request, Product $product): JsonResponse
    {
        $this->authorizeManage($request);
        $this->authorizeTenant($request, $product->tenant_id);

        $providedCustomKeys = array_keys((array) $request->input('custom_data', []));

        $validated = $request->validate($this->rules($request, $product, $providedCustomKeys));

        $this->assertManagedUnchanged($product, $validated);

        if (array_key_exists('custom_data', $validated)) {
            $validated['custom_data'] = array_replace(
                $product->custom_data ?? [],
                $validated['custom_data'] ?? [],
            );
        }

        $product->update($validated);

        return (new ProductResource($product->refresh()->load('variants')))->response();
    }

    public function destroy(Request $request, Product $product): JsonResponse
    {
        $this->authorizeManage($request);
        $this->authorizeTenant($request, $product->tenant_id);

        $product->delete();

        return response()->json(['message' => 'Producto eliminado']);
    }

    /**
     * Los datos que trae un sync externo (WooCommerce, ZonaProp) se editan en la
     * fuente: un cambio hecho acá se perdería en el próximo sync. Se aceptan si
     * vienen sin cambios (la UI puede reenviar el formulario completo).
     *
     * @param  array<string, mixed>  $validated
     */
    private function assertManagedUnchanged(Product $product, array $validated): void
    {
        $managedKeys = ManagedProductFields::forProduct($product);
        if ($managedKeys === []) {
            return;
        }

        $current = [
            'name' => $product->name,
            'price' => $product->price === null ? null : (float) $product->price,
            'description' => $product->description,
            'is_active' => $product->is_active,
        ];
        $incoming = $validated;
        if (array_key_exists('price', $incoming) && $incoming['price'] !== null) {
            $incoming['price'] = (float) $incoming['price'];
        }
        if (array_key_exists('is_active', $incoming)) {
            $incoming['is_active'] = (bool) $incoming['is_active'];
        }

        $customData = (array) ($validated['custom_data'] ?? []);

        $changed = [];
        foreach ($managedKeys as $key) {
            if (in_array($key, ManagedProductFields::COLUMNS, true)) {
                if (array_key_exists($key, $incoming) && $incoming[$key] !== $current[$key]) {
                    $changed[] = $key;
                }
            } elseif (array_key_exists($key, $customData) && $customData[$key] != ($product->custom_data[$key] ?? null)) {
                $changed[] = "custom_data.{$key}";
            }
        }

        if ($changed !== []) {
            throw ValidationException::withMessages(array_fill_keys(
                $changed,
                ManagedProductFields::lockedMessage($product->source),
            ));
        }
    }

    public function import(ImportProductsRequest $request): JsonResponse
    {
        $this->authorizeManage($request);

        $mapping = $request->decodedMapping();
        $user = $request->user();

        $service = new ProductImportService;
        $result = $service->import($request->file('file'), $mapping, $user->tenant_id, $user->id);

        return response()->json(['data' => $result]);
    }

    private function rules(Request $request, ?Product $product = null, ?array $providedCustomKeys = null): array
    {
        return [
            'name' => [$product ? 'sometimes' : 'required', 'string', 'max:'.Product::NAME_MAX_LENGTH],
            'price' => ['nullable', 'numeric', 'min:0', 'max:99999999.99'],
            'description' => ['nullable', 'string', 'max:'.Product::DESCRIPTION_MAX_LENGTH],
            'is_active' => ['boolean'],
            'custom_data' => ['nullable', 'array', new ValidProductCustomData($product?->id, $providedCustomKeys)],
        ];
    }

    private function authorizeView(Request $request): void
    {
        $user = $request->user();

        if (! $user?->can('products.view') && ! $user?->can('products.manage')) {
            abort(403);
        }
    }

    private function authorizeManage(Request $request): void
    {
        if (! $request->user()?->can('products.manage')) {
            abort(403);
        }
    }

    private function authorizeTenant(Request $request, int $tenantId): void
    {
        if ($tenantId !== $request->user()->tenant_id) {
            abort(403);
        }
    }
}

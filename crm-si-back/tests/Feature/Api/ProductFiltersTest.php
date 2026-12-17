<?php

namespace Tests\Feature\Api;

use App\Enums\ContactFieldType;
use App\Models\Product;
use App\Models\ProductField;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PermissionCatalog;
use App\Support\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ProductFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $tenant = $this->seedTenantWithRoles();
        $this->user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
    }

    public function test_select_and_number_range_combine(): void
    {
        $this->createField('operation', ContactFieldType::Select, ['choices' => ['Venta', 'Alquiler']]);
        $this->createField('rooms', ContactFieldType::Number);
        $match = $this->createProduct(['operation' => 'Alquiler', 'rooms' => 2]);
        $tooBig = $this->createProduct(['operation' => 'Alquiler', 'rooms' => 10]);
        $sale = $this->createProduct(['operation' => 'Venta', 'rooms' => 2]);

        $ids = $this->filteredIds([
            'custom_any' => ['operation' => ['Alquiler']],
            // Como texto, "10" quedaría dentro de 2..3.
            'custom_range' => ['rooms' => ['from' => '2', 'to' => '3']],
        ]);

        $this->assertSame([$match->id], $ids);
        $this->assertNotContains($tooBig->id, $ids);
        $this->assertNotContains($sale->id, $ids);
    }

    public function test_empty_matches_missing_null_blank_and_empty_list(): void
    {
        $this->createField('neighborhood', ContactFieldType::Text);
        $this->createField('amenities', ContactFieldType::MultiSelect, ['choices' => ['Pileta']]);
        $missing = $this->createProduct([]);
        $null = $this->createProduct(['neighborhood' => null]);
        $blank = $this->createProduct(['neighborhood' => '']);
        $filled = $this->createProduct(['neighborhood' => 'Palermo']);

        $this->assertEqualsCanonicalizing(
            [$missing->id, $null->id, $blank->id],
            $this->filteredIds(['custom_empty' => ['neighborhood' => '1']]),
        );
        $this->assertNotContains($filled->id, $this->filteredIds(['custom_empty' => ['neighborhood' => '1']]));

        $emptyList = $this->createProduct(['amenities' => []]);
        $withPool = $this->createProduct(['amenities' => ['Pileta']]);
        $emptyAmenities = $this->filteredIds(['custom_empty' => ['amenities' => '1']]);
        $this->assertContains($emptyList->id, $emptyAmenities);
        $this->assertNotContains($withPool->id, $emptyAmenities);
    }

    public function test_empty_does_not_treat_false_or_zero_as_missing(): void
    {
        $this->createField('furnished', ContactFieldType::Boolean);
        $this->createField('parking_spaces', ContactFieldType::Number);
        $false = $this->createProduct(['furnished' => false, 'parking_spaces' => 0]);
        $missing = $this->createProduct([]);

        $this->assertSame([$missing->id], $this->filteredIds(['custom_empty' => ['furnished' => '1']]));
        $this->assertSame([$missing->id], $this->filteredIds(['custom_empty' => ['parking_spaces' => '1']]));
        $this->assertNotContains($false->id, $this->filteredIds(['custom_empty' => ['furnished' => '1']]));
    }

    public function test_price_range_is_scoped_to_the_selected_currency(): void
    {
        $this->createField('currency', ContactFieldType::Select, ['choices' => ['USD', 'ARS']]);
        $usd = $this->createProduct(['currency' => 'USD'], price: 700);
        $ars = $this->createProduct(['currency' => 'ARS'], price: 700);
        $expensive = $this->createProduct(['currency' => 'USD'], price: 900);

        $ids = $this->filteredIds(['custom_range' => ['price' => ['to' => '800', 'currency' => 'USD']]]);

        $this->assertSame([$usd->id], $ids);
        $this->assertNotContains($ars->id, $ids);
        $this->assertNotContains($expensive->id, $ids);
    }

    public function test_price_uses_the_column_even_when_price_is_a_product_field(): void
    {
        // El campo Precio sembrado por defecto es una columna: no se busca en custom_data.
        $this->createField('price', ContactFieldType::Number);
        $cheap = $this->createProduct([], price: 100);
        $pricey = $this->createProduct([], price: 1000);
        $noPrice = $this->createProduct([], price: null);

        $this->assertSame([$cheap->id], $this->filteredIds(['custom_range' => ['price' => ['from' => '50', 'to' => '200']]]));
        $this->assertSame([$noPrice->id], $this->filteredIds(['custom_empty' => ['price' => '1']]));
        $this->assertNotContains($pricey->id, $this->filteredIds(['custom_range' => ['price' => ['to' => '200']]]));
    }

    public function test_source_filter_and_catalog_sources_meta(): void
    {
        $manual = $this->createProduct([], source: 'manual');
        $this->createProduct([], source: 'zonaprop', externalId: 'zp-1');

        $response = $this->getJson('/api/products?source=manual')->assertOk();

        $this->assertSame([$manual->id], collect($response->json('data'))->pluck('id')->all());
        // Los orígenes son los del catálogo entero, no los del resultado filtrado.
        $this->assertSame(['manual', 'zonaprop'], $response->json('meta.sources'));
    }

    public function test_unknown_keys_and_non_numeric_bounds_are_ignored(): void
    {
        $this->createField('rooms', ContactFieldType::Number);
        $product = $this->createProduct(['rooms' => 2]);

        $ids = $this->filteredIds([
            'custom_any' => ['inexistente' => ['x']],
            'custom_empty' => ['otro' => '1'],
            'custom_range' => ['rooms' => ['from' => 'abc']],
        ]);

        $this->assertSame([$product->id], $ids);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<int>
     */
    private function filteredIds(array $query): array
    {
        $response = $this->getJson('/api/products?'.http_build_query($query));
        $response->assertOk();

        return collect($response->json('data'))->pluck('id')->all();
    }

    private function createProduct(array $customData, ?float $price = 10, string $source = 'manual', ?string $externalId = null): Product
    {
        return Product::create([
            'tenant_id' => $this->user->tenant_id,
            'name' => 'Producto '.uniqid(),
            'price' => $price,
            'source' => $source,
            'external_id' => $externalId,
            'custom_data' => $customData,
        ]);
    }

    private function createField(string $key, ContactFieldType $type, array $options = []): ProductField
    {
        return ProductField::create([
            'tenant_id' => $this->user->tenant_id,
            'key' => $key,
            'label' => ucfirst($key),
            'type' => $type,
            'options' => $options === [] ? null : $options,
            'display_order' => 0,
        ]);
    }

    private function seedTenantWithRoles(): Tenant
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        foreach (PermissionCatalog::all() as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $registrar->forgetCachedPermissions();

        $tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        app(RoleProvisioner::class)->provisionDefaultRoles($tenant);
        $registrar->setPermissionsTeamId($tenant->id);

        return $tenant;
    }
}

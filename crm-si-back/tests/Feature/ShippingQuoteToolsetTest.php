<?php

namespace Tests\Feature;

use App\Models\AiConfig;
use App\Models\MercadoPagoConfig;
use App\Models\Product;
use App\Models\WooCommerceConfig;
use App\Services\AiReplyService;
use App\Services\Commerce\WooCommerceCheckoutGateway;
use App\Services\Shipping\QuotedDestinations;
use App\Services\Shipping\ShippingQuoteToolset;
use App\Services\Shipping\ShippingQuoteToolsetFactory;
use App\Support\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use ReflectionMethod;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Concerns\WhatsAppCheckoutFixtures;
use Tests\TestCase;

class ShippingQuoteToolsetTest extends TestCase
{
    use RefreshDatabase;
    use WhatsAppCheckoutFixtures;

    /** Métodos de cada zona de envío de la tienda (id de zona => enabled). */
    private array $zoneMethods = [1 => false, 2 => true];

    private bool $zonesFail = false;

    /** Toda la REST API (wc/v3) de la tienda responde con error. */
    private bool $restDown = false;

    /** Segundos que "tarda" la tienda en responder los métodos de cada zona. */
    private int $zoneDelaySeconds = 0;

    /** Respuesta del batch de la Store API: null = carrito con tarifas. */
    private ?array $batchResponse = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpCheckoutWorld();
        Http::fake(fn (Request $request) => $this->store($request));
    }

    private function toolset(bool $offersHandoff = true): ?ShippingQuoteToolset
    {
        return app(ShippingQuoteToolsetFactory::class)->forConversation($this->conversation->fresh(), $offersHandoff);
    }

    private function quote(array $input, bool $offersHandoff = true): string
    {
        return $this->toolset($offersHandoff)->call(ShippingQuoteToolset::QUOTE, $input + [
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
            'postal_code' => 'C1043ABC',
            'province' => 'Ciudad Autónoma de Buenos Aires',
        ]);
    }

    private function batches(): int
    {
        return $this->sentTo('POST', '#/wc/store/v1/batch$#')->count();
    }

    public function test_quotes_the_store_rates_cheapest_first_with_the_assumed_variant(): void
    {
        $result = $this->quote([]);

        $this->assertSame(
            "Envío a CP 1043 (Ciudad Autónoma de Buenos Aires):\n"
            ."- Correo Argentino clásico a domicilio: \$10.396 (3 a 6 días hábiles)\n"
            ."- Correo Argentino expreso a domicilio: \$15.000 (1 a 3 días hábiles)\n"
            .'Cotizado con «Conjunto bebé futbol boca» (Talle 2): aclarale que puede variar levemente según la opción que elija.'
            ."\nAclarale que es un costo estimado que se confirma al finalizar la compra.",
            $result,
        );
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/wc/store/v1/batch')
            && $r['requests'][0]['body'] === ['id' => 3983, 'quantity' => 1]
            && $r['requests'][1]['body']['shipping_address']['state'] === 'C'
            && $r['requests'][1]['body']['shipping_address']['postcode'] === '1043');
    }

    public function test_province_enum_comes_from_the_store_states(): void
    {
        $parameters = $this->toolset()->definitions()[0]->parameters;

        $this->assertSame(['Ciudad Autónoma de Buenos Aires', 'Buenos Aires'], $parameters['properties']['province']['enum']);
    }

    public function test_unknown_province_asks_again_without_calling_the_store(): void
    {
        $result = $this->quote(['province' => 'Narnia']);

        $this->assertSame('No reconozco la provincia «Narnia». Preguntale al cliente su provincia.', $result);
        $this->assertSame(0, $this->batches());
    }

    public function test_repeated_quote_is_served_from_cache(): void
    {
        $first = $this->quote(['items' => [['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'quantity' => 1]]]);
        $second = $this->quote(['items' => [['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'quantity' => 1]], 'postal_code' => '1043']);

        $this->assertSame($first, $second);
        $this->assertSame(1, $this->batches());
    }

    public function test_limits_distinct_quotes_per_conversation(): void
    {
        foreach (['1001', '1002', '1003', '1004', '1005'] as $postalCode) {
            $this->assertStringStartsWith('Envío a', $this->quote(['postal_code' => $postalCode]));
        }

        $result = $this->quote(['postal_code' => '1006']);

        $this->assertStringContainsString('se alcanzó el límite de cotizaciones', $result);
        $this->assertSame(5, $this->batches());
    }

    public function test_no_rates_for_the_destination(): void
    {
        $cart = $this->storeCart();
        $cart['shipping_rates'] = [];
        $this->batchResponse = [['responses' => [['status' => 200, 'body' => $cart]]], 207];

        $this->assertSame(
            'La tienda no tiene envíos a CP 1043 (Ciudad Autónoma de Buenos Aires). Decíselo al cliente.',
            $this->quote([]),
        );
        $this->assertNull(app(QuotedDestinations::class)->recall($this->conversation->id));
    }

    public function test_store_error_falls_back_to_handoff_or_checkout(): void
    {
        $this->batchResponse = [['responses' => [['status' => 400, 'body' => ['message' => 'No hay suficiente stock.']]]], 207];

        $this->assertSame(
            'No se pudo cotizar el envío: No hay suficiente stock. Si la información de la empresa de este prompt indica costos de envío, usala. '
                .'Si no, ofrecele al cliente que una persona del equipo le confirme el costo.',
            $this->quote([]),
        );
        $this->assertStringEndsWith(
            'Si no, decile que el costo exacto se calcula al finalizar la compra.',
            $this->quote(['postal_code' => '5000', 'province' => 'Buenos Aires'], offersHandoff: false),
        );
    }

    public function test_remembers_the_quoted_destination(): void
    {
        $this->quote(['city' => 'Palermo']);

        $this->assertSame(
            ['postal_code' => '1043', 'state' => 'C', 'city' => 'Palermo'],
            app(QuotedDestinations::class)->recall($this->conversation->id),
        );
    }

    /**
     * Caso real: el agente cotizó el body a CABA, la charla siguió con
     * direcciones y, ante "Cotizame a Neuquen", el body ya no estaba en el
     * prompt y derivaba al equipo por no tener su ID.
     */
    public function test_a_quoted_product_stays_in_the_prompt_after_the_chat_moves_on(): void
    {
        $this->quote([]);

        $prompt = (new ReflectionMethod(AiReplyService::class, 'systemPrompt'))->invoke(
            app(AiReplyService::class),
            new AiConfig(['system_prompt' => 'Asistente de prueba']),
            $this->tenant->id,
            'Taquito',
            [
                ['role' => 'user', 'content' => 'Esa dirección es en Bs As'],
                ['role' => 'user', 'content' => 'A Neuquen es 8300'],
                ['role' => 'user', 'content' => 'No pueden buscarlo x Bs As ?'],
                ['role' => 'user', 'content' => 'Cotizame a Neuquen'],
            ],
            conversationId: $this->conversation->id,
        );

        $earlier = explode('## Productos de mensajes anteriores', $prompt)[1] ?? '';
        $this->assertStringContainsString("Conjunto bebé futbol boca — ID {$this->product->id}", $earlier);
    }

    public function test_manual_products_are_rejected_without_using_the_quote_limit(): void
    {
        $manual = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Taza', 'price' => 5000, 'is_active' => true, 'source' => 'manual']);

        for ($i = 0; $i < 6; $i++) {
            $result = $this->quote(['items' => [['product_id' => $manual->id, 'quantity' => 1]]]);
        }

        $this->assertSame('«Taza» no es de la tienda online: no se puede cotizar su envío.', $result);
        $this->assertSame(0, $this->batches());
        $this->assertStringStartsWith('Envío a', $this->quote([]));
    }

    public function test_products_without_shipping_are_not_quoted(): void
    {
        $this->product->update(['requires_shipping' => false]);

        $this->assertSame('Esos productos no requieren envío.', $this->quote([]));
        $this->assertSame(0, $this->batches());
    }

    public function test_variant_without_stock_is_not_assumed(): void
    {
        $this->variant->update(['stock_status' => 'outofstock']);

        $this->assertSame('«Conjunto bebé futbol boca» no tiene variantes con stock.', $this->quote([]));
    }

    public function test_offered_without_mercado_pago(): void
    {
        MercadoPagoConfig::withoutGlobalScopes()->delete();

        $this->assertNotNull($this->toolset());
    }

    public function test_not_offered_when_the_store_has_no_shipping_methods(): void
    {
        $this->zoneMethods = [1 => false];

        $this->assertNull($this->toolset());
    }

    public function test_offered_when_the_shipping_check_fails(): void
    {
        $this->zonesFail = true;

        $this->assertNotNull($this->toolset());
    }

    public function test_store_outage_is_remembered_between_replies(): void
    {
        $this->restDown = true;
        $restCalls = fn () => Http::recorded(fn (Request $r) => str_contains($r->url(), '/wc/v3/'))->count();

        $this->assertNotNull($this->toolset()?->definitions());
        $afterFirstReply = $restCalls();
        $definitions = $this->toolset()?->definitions();

        $this->assertSame($afterFirstReply, $restCalls());
        $this->assertSame('string', $definitions[0]->parameters['properties']['province']['type']);
        $this->assertArrayNotHasKey('enum', $definitions[0]->parameters['properties']['province']);
    }

    public function test_not_offered_without_synced_products(): void
    {
        Product::withoutGlobalScopes()->update(['source' => 'manual']);

        $this->assertNull($this->toolset());
    }

    public function test_shipping_status_endpoint_rechecks_the_store_for_the_agent(): void
    {
        $this->actAsOwner();
        $this->zoneMethods = [1 => false];
        $this->assertNull($this->toolset());

        $this->zoneMethods = [1 => true];
        $this->assertNull($this->toolset());

        $this->getJson('/api/woocommerce-config/shipping')->assertOk()->assertJsonPath('data.available', true);
        $this->assertNotNull($this->toolset());
    }

    public function test_saving_the_config_forgets_the_shipping_check(): void
    {
        $this->actAsOwner();
        $this->zoneMethods = [1 => false];
        $this->assertNull($this->toolset());

        $this->zoneMethods = [1 => true];
        $this->putJson('/api/woocommerce-config', ['store_url' => self::STORE_URL, 'enabled' => true])->assertOk();

        $this->assertNotNull($this->toolset());
    }

    public function test_slow_store_with_many_zones_gives_up_within_the_time_budget(): void
    {
        $this->zoneMethods = array_fill_keys(range(1, 10), false);
        $this->zoneDelaySeconds = 6;
        $config = WooCommerceConfig::withoutGlobalScopes()->sole();

        $this->assertNull(app(WooCommerceCheckoutGateway::class)->shippingAvailability($config));
        $this->assertLessThanOrEqual(4, $this->sentTo('GET', '#/shipping/zones/\d+/methods$#')->count());
    }

    public function test_a_check_against_the_previous_store_does_not_overwrite_the_new_one(): void
    {
        $this->actAsOwner();
        $previous = WooCommerceConfig::withoutGlobalScopes()->sole();
        $this->putJson('/api/woocommerce-config', ['store_url' => 'https://93.184.216.35', 'enabled' => true])->assertOk();

        // Consulta que empezó con la tienda anterior y termina después de guardar.
        $this->zoneMethods = [1 => false];
        $this->assertFalse(app(WooCommerceCheckoutGateway::class)->shippingAvailability($previous));

        $this->zoneMethods = [1 => true];
        $this->assertNotNull($this->toolset());
    }

    private function actAsOwner(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        app(RoleProvisioner::class)->provisionDefaultRoles($this->tenant);
        $registrar->setPermissionsTeamId($this->tenant->id);
        $registrar->forgetCachedPermissions();
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
    }

    private function store(Request $request)
    {
        $url = $request->url();

        if ($this->restDown && str_contains($url, '/wc/v3/')) {
            return Http::response(['message' => 'error'], 503);
        }

        if ((bool) preg_match('#/wc/v3/shipping/zones(/(\d+)/methods)?$#', $url, $match)) {
            if ($this->zonesFail) {
                return Http::response(['message' => 'error'], 500);
            }
            if (! isset($match[2])) {
                return Http::response(array_map(fn (int $id) => ['id' => $id, 'name' => "Zona {$id}"], array_keys($this->zoneMethods)));
            }

            $this->travel($this->zoneDelaySeconds)->seconds();
            $enabled = $this->zoneMethods[(int) $match[2]] ?? false;

            return Http::response([['instance_id' => 1, 'method_id' => 'flat_rate', 'enabled' => $enabled]]);
        }

        return match (true) {
            str_contains($url, '/wc/v3/settings/general') => Http::response([
                ['id' => 'woocommerce_default_country', 'value' => 'AR:C'],
                ['id' => 'woocommerce_ship_to_countries', 'value' => ''],
            ]),
            str_contains($url, '/wc/v3/data/countries/AR') => Http::response(['code' => 'AR', 'states' => [
                ['code' => 'C', 'name' => 'Ciudad Autónoma de Buenos Aires'],
                ['code' => 'B', 'name' => 'Buenos Aires'],
            ]]),
            str_ends_with($url, '/wc/store/v1/cart') => Http::response($this->storeCart(), 200, ['Cart-Token' => 'cart-token-1']),
            str_ends_with($url, '/wc/store/v1/batch') => Http::response(...($this->batchResponse ?? [['responses' => [
                ['status' => 200, 'body' => $this->storeCart()],
                ['status' => 200, 'body' => $this->storeCart()],
            ]], 207])),
            default => Http::response(['message' => 'unexpected '.$url], 500),
        };
    }
}

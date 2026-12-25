<?php

namespace Tests\Feature;

use App\Models\MercadoPagoConfig;
use App\Models\Message;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WhatsAppCheckout;
use App\Services\Commerce\CommerceToolset;
use App\Services\Commerce\CommerceToolsetFactory;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\Observability\Langfuse\ObservationType;
use App\Services\Observability\Langfuse\TraceContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use Tests\Feature\Concerns\WhatsAppCheckoutFixtures;
use Tests\TestCase;

class CommerceToolsetTest extends TestCase
{
    use RefreshDatabase;
    use WhatsAppCheckoutFixtures;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpCheckoutWorld();
        $this->fakeCommerce();
    }

    private function toolset(): CommerceToolset
    {
        return app(CommerceToolsetFactory::class)->forConversation($this->conversation->fresh());
    }

    /** @return list<Request> */
    private function graphMessages(): array
    {
        return $this->sentTo('POST', '#graph\.facebook\.com/.+/messages$#')->all();
    }

    public function test_show_products_sends_one_card_per_product_when_no_size_was_chosen(): void
    {
        $other = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Buzo River', 'price' => 30000, 'is_active' => true, 'source' => 'woocommerce', 'external_id' => '5000', 'external_type' => 'variable']);
        ProductVariant::create(['tenant_id' => $this->tenant->id, 'product_id' => $other->id, 'external_id' => '5001', 'attribute_values' => ['Talle' => '4'], 'stock_status' => 'outofstock']);
        ProductVariant::create(['tenant_id' => $this->tenant->id, 'product_id' => $other->id, 'external_id' => '5002', 'attribute_values' => ['Talle' => '6'], 'stock_status' => 'onbackorder']);
        ProductVariant::create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'external_id' => '3984', 'attribute_values' => ['Talle' => '4'], 'stock_status' => 'instock']);
        $toolset = $this->toolset();

        $result = $toolset->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id, $other->id]]);

        $this->assertSame('Productos enviados: Conjunto bebé futbol boca, Buzo River.', $result);
        $sent = $this->graphMessages();
        $this->assertCount(1, $sent);
        $this->assertSame('product_list', $sent[0]['interactive']['type']);
        $this->assertSame('catalog-1', $sent[0]['interactive']['action']['catalog_id']);
        // Un talle con stock por producto, no una ficha por talle.
        $this->assertSame(
            [['product_retailer_id' => '3983'], ['product_retailer_id' => '5002']],
            $sent[0]['interactive']['action']['sections'][0]['product_items'],
        );
        // El chat del CRM muestra lo que llegó: la variante sin precio propio toma el del producto.
        $this->assertSame([
            ['retailer_id' => '3983', 'name' => 'Conjunto bebé futbol boca', 'variant' => 'Talle: 2', 'price' => '24300.00', 'image_url' => null],
            ['retailer_id' => '5002', 'name' => 'Buzo River', 'variant' => 'Talle: 6', 'price' => '30000.00', 'image_url' => null],
        ], Message::latest('id')->first()->interactive['items']);
        // El texto fijo acompaña las fichas: no sale otro mensaje después.
        $this->assertSame('Te comparto las opciones. Tocá un producto para ver fotos y agregarlo al carrito.', $sent[0]['interactive']['body']['text']);
        $this->assertSame('Te comparto las opciones. Tocá un producto para ver fotos y agregarlo al carrito.', $toolset->deliveredReply());
        $this->assertNull($toolset->fallbackMessage());
    }

    public function test_show_products_sends_a_card_per_chosen_size(): void
    {
        $four = ProductVariant::create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'external_id' => '3984', 'attribute_values' => ['Talle' => '4'], 'stock_status' => 'instock']);
        $six = ProductVariant::create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'external_id' => '3985', 'attribute_values' => ['Talle' => '6'], 'stock_status' => 'instock']);

        $this->toolset()->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id], 'variant_ids' => [$four->id, $six->id]]);

        $this->assertSame(
            [['product_retailer_id' => '3984'], ['product_retailer_id' => '3985']],
            $this->graphMessages()[0]['interactive']['action']['sections'][0]['product_items'],
        );
    }

    public function test_show_products_tells_the_model_which_products_were_left_out(): void
    {
        $soldOut = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Buzo River', 'price' => 30000, 'is_active' => true, 'source' => 'woocommerce', 'external_id' => '5000', 'external_type' => 'variable']);
        ProductVariant::create(['tenant_id' => $this->tenant->id, 'product_id' => $soldOut->id, 'external_id' => '5001', 'attribute_values' => ['Talle' => '4'], 'stock_status' => 'outofstock']);

        $toolset = $this->toolset();

        $result = $toolset->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id, $soldOut->id, 999999]]);

        $this->assertSame('Productos enviados: Conjunto bebé futbol boca. No se enviaron (sin stock o no disponibles en WhatsApp): Buzo River. '
            .'Tu mensaje ya le llegó con las fichas: avisale sólo en una línea lo que no se pudo enviar.', $result);
        // El modelo sigue para avisar lo que faltó.
        $this->assertNull($toolset->deliveredReply());
    }

    public function test_show_catalog_sends_the_models_message_with_the_catalog(): void
    {
        $toolset = $this->toolset();

        $this->assertSame('Catálogo enviado.', $toolset->call(CommerceToolset::SHOW_CATALOG, ['mensaje' => '¡Acá tenés todo! ¿Buscás algún club?']));

        $sent = $this->graphMessages();
        $this->assertCount(1, $sent);
        $this->assertSame('catalog_message', $sent[0]['interactive']['type']);
        $this->assertSame('¡Acá tenés todo! ¿Buscás algún club?', $sent[0]['interactive']['body']['text']);
        $this->assertSame('¡Acá tenés todo! ¿Buscás algún club?', Message::latest('id')->first()->content);
        $this->assertSame('¡Acá tenés todo! ¿Buscás algún club?', $toolset->deliveredReply());
        $this->assertNull($toolset->fallbackMessage());
    }

    /** Las fichas y el catálogo llevan la respuesta del bot: se califican con 👍/👎 como un mensaje de texto. */
    public function test_cards_and_catalog_sent_by_the_bot_carry_the_reply_trace(): void
    {
        $this->app->instance(LangfuseTracer::class, $tracer = LangfuseTracer::withExporter(new InMemoryExporter, [
            'enabled' => true, 'environment' => 'testing', 'timeout' => 3, 'max_string_chars' => 50000,
        ] + config('langfuse')));
        $root = $tracer->startTrace('auto-reply', ObservationType::Agent, new TraceContext);
        $toolset = $this->toolset();

        $tracer->within($root, fn () => $toolset->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id]]));
        $tracer->within($root, fn () => $toolset->call(CommerceToolset::SHOW_CATALOG, ['mensaje' => '¡Acá tenés todo!']));

        $messages = Message::latest('id')->take(2)->get();
        $this->assertSame(['catalog', 'products'], $messages->pluck('interactive.kind')->all());
        foreach ($messages as $message) {
            $this->assertSame($root->reference()->traceId, $message->ai_trace_id);
            $this->assertSame($root->reference()->observationId, $message->ai_observation_id);
            $this->assertTrue($message->toArray()['ai_traced']);
        }
    }

    public function test_a_message_over_the_whatsapp_limit_is_not_sent(): void
    {
        $toolset = $this->toolset();

        $result = $toolset->call(CommerceToolset::SHOW_CATALOG, ['mensaje' => str_repeat('a', 1025)]);

        $this->assertStringContainsString('supera los 1024 caracteres', $result);
        $this->assertSame([], $this->graphMessages());
        $this->assertNull($toolset->deliveredReply());
    }

    public function test_a_product_not_yet_enabled_in_whatsapp_is_left_out_without_blocking_the_catalog(): void
    {
        ProductVariant::create(['tenant_id' => $this->tenant->id, 'product_id' => $this->product->id, 'external_id' => '3984', 'attribute_values' => ['Talle' => '4'], 'stock_status' => 'instock']);
        $this->missingRetailerIds = ['3983'];

        $result = $this->toolset()->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id]]);

        $this->assertSame('Productos enviados: Conjunto bebé futbol boca.', $result);
        $sent = $this->graphMessages();
        $this->assertCount(2, $sent);
        $this->assertSame('product', $sent[1]['interactive']['type']);
        $this->assertSame('3984', $sent[1]['interactive']['action']['product_retailer_id']);

        // El rechazado no se vuelve a pedir y el catálogo sigue ofreciendo fichas.
        $this->assertSame('Productos enviados: Conjunto bebé futbol boca.', $this->toolset()->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id]]));
        $this->assertCount(3, $this->graphMessages());
        $this->assertSame('3984', $this->graphMessages()[2]['interactive']['action']['product_retailer_id']);
        $this->assertContains(CommerceToolset::SHOW_PRODUCTS, array_map(fn ($tool) => $tool->name, $this->toolset()->definitions()));
    }

    public function test_when_none_of_the_products_is_enabled_the_model_is_told_it_is_not_about_stock(): void
    {
        $this->missingRetailerIds = ['3983'];

        $result = $this->toolset()->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id]]);

        $this->assertStringContainsString('no tiene que ver con el stock', $result);
        $this->assertContains(CommerceToolset::SHOW_PRODUCTS, array_map(fn ($tool) => $tool->name, $this->toolset()->definitions()));
    }

    public function test_send_checkout_opens_a_cart_and_sends_the_flow(): void
    {
        $toolset = $this->toolset();

        $result = $toolset->call(CommerceToolset::SEND_CHECKOUT, ['items' => [
            ['product_id' => $this->product->id, 'variant_id' => $this->variant->id, 'quantity' => 2],
        ]]);

        $this->assertSame('Formulario de compra enviado.', $result);
        $checkout = WhatsAppCheckout::withoutGlobalScopes()->sole();
        $this->assertSame(WhatsAppCheckout::CART, $checkout->status);
        $this->assertSame(2, $checkout->items[0]['quantity']);
        $this->assertSame('flow', $this->graphMessages()[0]['interactive']['type']);
        $this->assertSame('Te mandé el formulario para completar la compra.', $toolset->fallbackMessage());
    }

    public function test_factory_returns_null_without_mercado_pago(): void
    {
        MercadoPagoConfig::withoutGlobalScopes()->delete();

        $this->assertNull(app(CommerceToolsetFactory::class)->forConversation($this->conversation->fresh()));
    }

    public function test_prompt_section_describes_the_order_awaiting_payment(): void
    {
        $checkout = $this->awaitingPaymentCheckout();

        $prompt = $this->toolset()->promptSection();

        $this->assertStringContainsString('## Ventas por WhatsApp', $prompt);
        $this->assertStringContainsString('#1001', $prompt);
        $this->assertStringContainsString('esperando pago', $prompt);
        $this->assertStringContainsString($checkout->payment_url, $prompt);
    }

    public function test_resend_payment_link_sends_the_cta_url(): void
    {
        $checkout = $this->awaitingPaymentCheckout();
        $toolset = $this->toolset();

        $this->assertSame('Link reenviado.', $toolset->call(CommerceToolset::RESEND_PAYMENT_LINK, []));
        $sent = $this->graphMessages();
        $this->assertCount(1, $sent);
        $this->assertSame('cta_url', $sent[0]['interactive']['type']);
        // Límite de WhatsApp para el texto del botón: con más, Meta rechaza el mensaje entero.
        $this->assertLessThanOrEqual(20, mb_strlen($sent[0]['interactive']['action']['parameters']['display_text']));
        $this->assertSame($checkout->payment_url, $sent[0]['interactive']['action']['parameters']['url']);
        // El tenant de la prueba tiene el timezone por defecto ("UTC"): el vencimiento se muestra en hora local.
        $local = $checkout->payment_expires_at->copy()->setTimezone('America/Argentina/Buenos_Aires')->format('H:i');
        $this->assertStringContainsString("El link vence a las {$local}.", $sent[0]['interactive']['body']['text']);
        $this->assertSame('Te reenvié el link de pago.', $toolset->fallbackMessage());
    }

    public function test_resend_payment_link_without_pending_order(): void
    {
        $toolset = $this->toolset();

        $this->assertSame('No hay un pedido esperando pago.', $toolset->call(CommerceToolset::RESEND_PAYMENT_LINK, []));
        $this->assertSame([], $this->graphMessages());
        $this->assertNull($toolset->fallbackMessage());
    }

    public function test_unavailable_catalog_is_not_reported_as_out_of_stock_and_cards_stay_offered(): void
    {
        $this->catalogProductsMissing = true;

        $result = $this->toolset()->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id]]);

        $this->assertStringContainsString('no tiene que ver con el stock', $result);
        $this->assertStringContainsString('enviar_formulario_compra', $result);
        $this->assertStringNotContainsString('131009', $result);

        // Un rechazo no bloquea las fichas: el próximo mensaje vuelve a intentarlo.
        $this->catalogProductsMissing = false;
        $this->toolset()->call(CommerceToolset::SHOW_PRODUCTS, ['product_ids' => [$this->product->id]]);
        $this->assertCount(2, $this->graphMessages());
    }
}

<?php

namespace Tests\Feature;

use App\Enums\ContactFieldType;
use App\Models\AiConfig;
use App\Models\Product;
use App\Models\ProductField;
use App\Models\ProductVariant;
use App\Models\Tenant;
use App\Services\Ai\CatalogProductSearch;
use App\Services\Ai\ConversationProducts;
use App\Services\AiReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class AiCatalogSearchTest extends TestCase
{
    use RefreshDatabase;

    private function messages(string $latest, ?string $previous = null): array
    {
        $messages = $previous === null ? [] : [['role' => 'user', 'content' => $previous]];
        $messages[] = ['role' => 'user', 'content' => $latest];

        return $messages;
    }

    private function prompt(int $tenantId, array $messages, ?int $conversationId = null): string
    {
        $method = new ReflectionMethod(AiReplyService::class, 'systemPrompt');

        return $method->invoke(app(AiReplyService::class), new AiConfig(['system_prompt' => 'Asistente de prueba']), $tenantId, 'Petplus', $messages, conversationId: $conversationId);
    }

    public function test_finds_a_product_beyond_the_old_alphabetical_limit(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        for ($i = 0; $i < 105; $i++) {
            Product::create(['tenant_id' => $tenant->id, 'name' => sprintf('A Producto %03d', $i), 'price' => 100]);
        }
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Z Fawna Cachorro', 'price' => 250]);

        $prompt = $this->prompt($tenant->id, $this->messages('¿Tienen Fawna Cachorro?'));

        $this->assertStringContainsString('Z Fawna Cachorro', $prompt);
        $this->assertStringNotContainsString('A Producto 000', $prompt);
    }

    public function test_uses_recent_customer_context_for_short_follow_up(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Fawna Cachorro 3 kg', 'price' => 320]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Otra Marca 3 kg', 'price' => 300]);

        $result = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('¿Y el de 3 kg?', '¿Tienen Fawna Cachorro?'), 1);

        $this->assertSame('Fawna Cachorro 3 kg', $result['products'][0]->name);
        $this->assertSame(2, $result['matches']);
    }

    public function test_new_product_question_does_not_inherit_previous_product(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Fawna Cachorro']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Acana Gato']);

        $result = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('Acana', 'Fawna Cachorro'), 12);

        $this->assertSame(1, $result['matches']);
        $this->assertSame('Acana Gato', $result['products'][0]->name);
    }

    public function test_short_term_does_not_match_inside_longer_words(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Bolígrafo con estuche']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Mochila escolar', 'description' => 'Incluye estuche de regalo']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Remera Che Guevara']);

        $result = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('Hola che!'), 12);

        // "che" no es palabra vacía: encuentra la remera, pero no "estuche" en nombre ni descripción.
        $this->assertSame(1, $result['matches']);
        $this->assertSame('Remera Che Guevara', $result['products'][0]->name);
    }

    public function test_short_exact_code_does_not_match_a_longer_code(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        ProductField::create(['tenant_id' => $tenant->id, 'key' => 'codigo', 'label' => 'Código', 'type' => ContactFieldType::Text]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Termo', 'custom_data' => ['codigo' => 'A123']]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Mate', 'custom_data' => ['codigo' => 'A12']]);

        $result = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('¿Tenés el A12?'), 12);

        $this->assertSame(1, $result['matches']);
        $this->assertSame('Mate', $result['products'][0]->name);
    }

    public function test_short_term_matches_its_plural(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Sets de mate']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Panes dulces']);

        $this->assertSame('Sets de mate', app(CatalogProductSearch::class)->search($tenant->id, $this->messages('set'), 12)['products'][0]->name);
        $this->assertSame('Panes dulces', app(CatalogProductSearch::class)->search($tenant->id, $this->messages('pan'), 12)['products'][0]->name);
    }

    public function test_short_term_matches_whole_words_only(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Pelota Gol']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Golosinas surtidas']);

        $result = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('gol'), 12);

        $this->assertSame(1, $result['matches']);
        $this->assertSame('Pelota Gol', $result['products'][0]->name);
    }

    public function test_size_and_unit_terms_match_attached_to_numbers(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        // Ordena antes por nombre: el de 3kg solo gana si "kg" matchea pegado al número.
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Alimento gato']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Alimento perro 3kg']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Camiseta Boca 2XL']);
        // Ordena antes que "2XL" por nombre: solo gana si "xl" no matchea dentro de "xxl".
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Camiseta Boca 10 XXL']);

        $unit = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('¿Tenés alimento de 3 kg?'), 12);
        $size = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('camiseta xl'), 12);

        $this->assertSame('Alimento perro 3kg', $unit['products'][0]->name);
        $this->assertSame('Camiseta Boca 2XL', $size['products'][0]->name);
    }

    public function test_asking_for_photos_keeps_searching_the_previous_product(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Body River Plate Papá', 'price' => 23140]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Portarretrato Boca', 'description' => 'Para tu foto favorita', 'price' => 9000]);

        $result = app(CatalogProductSearch::class)->search(
            $tenant->id,
            $this->messages('¿Podés pasarme alguna foto? ¿Tenés en el catálogo?', '¿Qué producto tenés de River?'),
            12,
        );

        $this->assertSame(['Body River Plate Papá'], array_map(fn (Product $product) => $product->name, $result['products']));
    }

    public function test_searches_and_displays_configured_fields_and_excludes_inactive_or_other_tenant(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        $other = Tenant::create(['name' => 'Otra tienda']);
        ProductField::create(['tenant_id' => $tenant->id, 'key' => 'categoria', 'label' => 'Categoría', 'type' => ContactFieldType::Text]);
        ProductField::create(['tenant_id' => $tenant->id, 'key' => 'codigo', 'label' => 'Código', 'type' => ContactFieldType::Text]);
        $deletedField = ProductField::create(['tenant_id' => $tenant->id, 'key' => 'interno', 'label' => 'Interno', 'type' => ContactFieldType::Text]);
        $deletedField->delete();
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Bolsa Arándano', 'price' => 120, 'custom_data' => ['categoria' => 'Alimento gatos', 'codigo' => 'PET-42', 'interno' => 'Secreto']]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Bolsa inactiva', 'is_active' => false, 'custom_data' => ['codigo' => 'PET-42']]);
        Product::create(['tenant_id' => $other->id, 'name' => 'Bolsa de otra tienda', 'custom_data' => ['codigo' => 'PET-42']]);

        $prompt = $this->prompt($tenant->id, $this->messages('Precio PET-42'));
        $category = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('alimentos para gatos'), 12);

        $this->assertStringContainsString('Bolsa Arándano', $prompt);
        $this->assertStringContainsString('Categoría: Alimento gatos', $prompt);
        $this->assertStringContainsString('Código: PET-42', $prompt);
        $this->assertStringNotContainsString('Secreto', $prompt);
        $this->assertStringNotContainsString('Bolsa inactiva', $prompt);
        $this->assertStringNotContainsString('Bolsa de otra tienda', $prompt);
        $this->assertSame(1, $category['matches']);
    }

    public function test_exact_code_ranks_before_partial_matches(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        ProductField::create(['tenant_id' => $tenant->id, 'key' => 'codigo', 'label' => 'Código', 'type' => ContactFieldType::Text]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'PET 42 Juguete', 'custom_data' => ['codigo' => 'OTRO-1']]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Juguete correcto', 'custom_data' => ['codigo' => 'PET-42']]);

        $result = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('¿Tienen PET-42?'), 1);

        $this->assertSame('Juguete correcto', $result['products'][0]->name);
    }

    public function test_broad_and_missing_queries_do_not_claim_to_show_the_whole_catalog(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Alimento Gato A', 'price' => 100]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Alimento Gato B', 'price' => 200]);
        config(['services.ai.catalog_max_products' => 1]);

        $broad = $this->prompt($tenant->id, $this->messages('¿Qué alimentos para gatos tienen?'));
        $generic = $this->prompt($tenant->id, $this->messages('¿Qué productos tienen?'));
        $missing = $this->prompt($tenant->id, $this->messages('¿Tienen marca Inexistente?'));
        $unrelated = $this->prompt($tenant->id, $this->messages('¿Cuál es el horario?'));

        $this->assertStringContainsString('Hay más productos coincidentes', $broad);
        $this->assertStringContainsString('Hay 2 productos activos', $generic);
        $this->assertStringNotContainsString('no se encontró una coincidencia', $generic);
        $this->assertStringContainsString('no se encontró una coincidencia', $missing);
        $this->assertStringNotContainsString('Catálogo de productos', $unrelated);
    }

    public function test_catalog_section_obeys_character_budget(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Fawna Cachorro', 'price' => 100, 'description' => str_repeat('dato ', 100)]);
        config(['services.ai.catalog_max_chars' => 230]);

        $prompt = $this->prompt($tenant->id, $this->messages('Fawna Cachorro'));
        $section = explode("\n\n", $prompt)[1];

        $this->assertLessThanOrEqual(230, mb_strlen($section));
    }

    public function test_catalog_lines_include_id_and_sizes_with_stock(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        $product = Product::create(['tenant_id' => $tenant->id, 'name' => 'Conjunto bebé boca', 'price' => 24300]);
        $zero = ProductVariant::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'external_id' => '3987', 'attribute_values' => ['Talle' => '0'], 'stock_status' => 'instock']);
        $two = ProductVariant::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'external_id' => '3983', 'attribute_values' => ['Talle' => '2'], 'stock_status' => 'instock']);
        $four = ProductVariant::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'external_id' => '3984', 'attribute_values' => ['Talle' => '4', 'Color' => 'Azul'], 'stock_status' => 'onbackorder']);
        ProductVariant::create(['tenant_id' => $tenant->id, 'product_id' => $product->id, 'external_id' => '3985', 'attribute_values' => ['Talle' => '6'], 'stock_status' => 'outofstock']);

        $prompt = $this->prompt($tenant->id, $this->messages('¿Tienen el conjunto bebé boca?'));

        $this->assertStringContainsString("ID {$product->id}", $prompt);
        // Cada valor con el nombre del atributo y el ID rotulado: "3 (variante 5)" se leía como talle 5 con 3 unidades.
        $this->assertStringContainsString("Variantes con stock: Talle 0 (ID de variante {$zero->id}), Talle 2 (ID de variante {$two->id}), Talle 4 / Color Azul (ID de variante {$four->id})", $prompt);
        $this->assertStringContainsString('Variantes sin stock: Talle 6', $prompt);
    }

    public function test_image_without_caption_does_not_reuse_an_old_product_query(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Fawna Cachorro', 'price' => 100]);

        $result = app(CatalogProductSearch::class)->search($tenant->id, $this->messages('[El cliente envió una imagen]', 'Fawna Cachorro'), 12);

        $this->assertSame(0, $result['matches']);
    }

    /** Un archivo sin texto no reutiliza la consulta anterior; con texto, busca por el texto. */
    public function test_a_file_notice_is_not_part_of_the_product_query(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Fawna Cachorro', 'price' => 100]);
        $notice = sprintf(AiReplyService::FILE_NOTICE, 'lista.pdf');
        $search = app(CatalogProductSearch::class);

        $onlyFile = $search->search($tenant->id, $this->messages($notice, 'Fawna Cachorro'), 12);
        $withCaption = $search->search($tenant->id, $this->messages($notice."\nprecio del Fawna Cachorro"), 12);

        $this->assertSame(0, $onlyFile['matches']);
        $this->assertSame(1, $withCaption['matches']);
        // La consulta que queda en el trace (search-catalog) es la que se buscó, sin el aviso.
        $this->assertSame(['', []], [$onlyFile['query'], $onlyFile['terms']]);
        $this->assertSame('precio del Fawna Cachorro', $withCaption['query']);
    }

    /** Un video o un contacto sin texto tampoco reutilizan la consulta anterior. */
    public function test_video_and_contact_notices_are_not_part_of_the_product_query(): void
    {
        $tenant = Tenant::create(['name' => 'Petplus']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Fawna Cachorro', 'price' => 100]);
        $search = app(CatalogProductSearch::class);

        foreach ([AiReplyService::VIDEO_NOTICE, sprintf(AiReplyService::CONTACT_NOTICE, 'Juan Pérez (+54 9 11 5555-1234)')] as $notice) {
            $result = $search->search($tenant->id, $this->messages($notice, 'Fawna Cachorro'), 12);

            $this->assertSame([0, ''], [$result['matches'], $result['query']]);
        }
    }

    /**
     * El texto automático del anuncio no nombra productos: se busca por el
     * anuncio. Si el cliente nombra algo, manda lo que pidió.
     */
    public function test_without_searchable_words_the_search_uses_the_ad(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Conjunto bebé fútbol Boca', 'price' => 24300]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Buzo River adulto', 'price' => 50000]);
        $search = app(CatalogProductSearch::class);
        $ad = 'Ropa Urbana de Futbol Vestí a tu bebé de campeón! Ropa para bebés Bosteros | Boca Juniors';

        $withoutAd = $search->search($tenant->id, $this->messages('¡Hola! Me gustaría conseguir más información sobre esto.'), 12);
        $fromAd = $search->search($tenant->id, $this->messages('¡Hola! Quiero más información'), 12, $ad);
        $named = $search->search($tenant->id, $this->messages('¿Tenés el buzo de River?'), 12, $ad);

        $this->assertSame([[], false], [$withoutAd['terms'], $withoutAd['from_ad']]);
        $this->assertTrue($fromAd['from_ad']);
        $this->assertSame('Conjunto bebé fútbol Boca', $fromAd['products'][0]->name);
        $this->assertFalse($named['from_ad']);
        $this->assertSame(['Buzo River adulto'], array_map(fn (Product $product) => $product->name, $named['products']));
    }

    public function test_products_from_earlier_messages_stay_in_context_when_the_latest_names_none(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        $headphones = Product::create(['tenant_id' => $tenant->id, 'name' => 'Auriculares Boca Juniors - Edición Exclusiva', 'price' => 9100]);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Campana Racing Club coleccionable', 'price' => 5000]);

        $prompt = $this->prompt($tenant->id, [
            ['role' => 'user', 'content' => '¿Seguro no tenés auriculares?'],
            ['role' => 'assistant', 'content' => 'Sí: Auriculares Boca Juniors - Edición Exclusiva, $9.100.'],
            ['role' => 'user', 'content' => '¿Tenés acceso al catálogo de WhatsApp?'],
        ]);

        // La IA sigue viendo los auriculares que ya ofreció, con su ID para mandar la ficha.
        $earlier = explode('## Productos de mensajes anteriores', $prompt)[1] ?? '';
        $this->assertStringContainsString("Auriculares Boca Juniors - Edición Exclusiva — ID {$headphones->id}", $earlier);
        $this->assertStringNotContainsString('Campana Racing', $earlier);
    }

    public function test_earlier_products_only_reach_back_three_customer_messages(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        Product::create(['tenant_id' => $tenant->id, 'name' => 'Mate Boca', 'price' => 100]);

        $prompt = $this->prompt($tenant->id, [
            ['role' => 'user', 'content' => '¿Tenés mates?'],
            ['role' => 'user', 'content' => 'Hola'],
            ['role' => 'user', 'content' => 'Buen día'],
            ['role' => 'user', 'content' => 'Gracias'],
            ['role' => 'user', 'content' => '¿Hacen envíos?'],
        ]);

        $this->assertStringNotContainsString('Mate Boca', $prompt);
    }

    /**
     * Lo que el agente ya mostró o cotizó gana el lugar aunque los mensajes
     * anteriores llenen el tope con otros productos.
     */
    public function test_products_the_agent_used_lead_the_earlier_products_even_with_a_full_list(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        $body = Product::create(['tenant_id' => $tenant->id, 'name' => 'Body Boca Soy Como Mi Abuelo', 'price' => 23140]);
        for ($i = 1; $i <= 13; $i++) {
            Product::create(['tenant_id' => $tenant->id, 'name' => sprintf('Billetera %02d', $i), 'price' => 27300]);
        }
        app(ConversationProducts::class)->remember(77, [$body->id]);

        $prompt = $this->prompt($tenant->id, [
            ['role' => 'user', 'content' => 'Billetera'],
            ['role' => 'user', 'content' => 'Cotizame a Neuquen'],
        ], 77);

        $earlier = explode('## Productos de mensajes anteriores', $prompt)[1] ?? '';
        $this->assertStringStartsWith("- Body Boca Soy Como Mi Abuelo — ID {$body->id}", explode("\n", $earlier, 3)[2] ?? '');
        $this->assertStringContainsString('Billetera 01', $prompt);
        $this->assertStringNotContainsString('Body Boca Soy Como Mi Abuelo', $this->prompt($tenant->id, [
            ['role' => 'user', 'content' => 'Billetera'],
            ['role' => 'user', 'content' => 'Cotizame a Neuquen'],
        ], 78));
    }

    /**
     * Caso real: "Bebé" trae más productos que el tope y, con el tope lleno
     * por ese mensaje, el conjunto de Boca que el bot había ofrecido dos
     * mensajes antes salía del prompt y el bot lo desmentía.
     */
    public function test_a_broad_earlier_message_does_not_push_out_products_already_offered(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        $boca = Product::create(['tenant_id' => $tenant->id, 'name' => 'CONJUNTO BEBÉ FUTBOL BOCA', 'price' => 25000]);
        for ($i = 1; $i <= 13; $i++) {
            Product::create(['tenant_id' => $tenant->id, 'name' => sprintf('Body Bebé %02d', $i), 'price' => 9000]);
        }
        $conversation = [
            ['role' => 'user', 'content' => 'Boca'],
            ['role' => 'assistant', 'content' => 'Tenemos el CONJUNTO BEBÉ FUTBOL BOCA a $25.000.'],
            ['role' => 'user', 'content' => 'Conjunto para un año y medio'],
            ['role' => 'assistant', 'content' => 'El conjunto de Boca viene en talle 4.'],
            ['role' => 'user', 'content' => 'Bebé'],
            ['role' => 'assistant', 'content' => 'Tenemos bodies desde $9.000.'],
        ];

        // Precondición: "Bebé" solo ya llena el tope sin el conjunto.
        $broadResults = explode('## Productos de mensajes anteriores', $this->prompt($tenant->id, array_slice($conversation, 0, 5)))[0];
        $this->assertStringNotContainsString('CONJUNTO BEBÉ FUTBOL BOCA', $broadResults);

        $prompt = $this->prompt($tenant->id, [...$conversation, ['role' => 'user', 'content' => 'No gracias']]);

        $earlier = explode('## Productos de mensajes anteriores', $prompt)[1] ?? '';
        $this->assertStringContainsString("CONJUNTO BEBÉ FUTBOL BOCA — ID {$boca->id}", $earlier);
        $this->assertStringContainsString('Body Bebé 01', $earlier);
    }
}

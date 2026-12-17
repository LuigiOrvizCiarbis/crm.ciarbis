<?php

namespace Tests\Feature;

use App\Enums\AiProvider;
use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\AdReferral;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El bot sabe por qué anuncio de Meta entró el cliente: con un anuncio
 * "Click to WhatsApp" el primer mensaje es un texto automático ("Quiero más
 * información") que no dice de qué producto o propiedad se trata.
 */
class AiAdContextTest extends TestCase
{
    use RefreshDatabase;

    private Conversation $conversation;

    private AiConfig $config;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test',
            'content' => [['type' => 'text', 'text' => '¡Hola!']], 'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ])]);

        $tenant = Tenant::create(['name' => 'Abdala']);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $channel = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'type' => ChannelType::WHATSAPP, 'name' => 'Main', 'status' => 'active']);
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Jane Doe', 'phone' => '+5491111111111', 'source' => 'whatsapp']);
        $this->conversation = Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
        $this->config = AiConfig::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'provider' => AiProvider::CLAUDE, 'model' => 'claude-test', 'enabled' => true]);
        $this->config->setEncryptedApiKey('sk-ant-test');

        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => SenderType::CONTACT,
            'content' => '¡Hola! Quiero más información',
            'message_type' => MessageType::Text,
            'direction' => MessageDirection::INBOUND,
        ]);
    }

    /** Si el cliente tocó dos anuncios, vale el último: es el que lo trajo ahora. */
    public function test_the_latest_ad_of_the_conversation_goes_in_the_prompt(): void
    {
        $this->ad('Alquiler de galpón', '¡Oportunidad de ALQUILER DE GALPÓN sobre Av. Champagnat!', now()->subDay());
        $this->ad('Venta de chalet', 'Venta de chalet en barrio Los Troncos. Almafuerte 457.', now(), 'https://fb.me/chalet');

        app(AiReplyService::class)->decide($this->conversation, $this->config);

        $system = $this->sentSystemPrompt();
        $this->assertStringContainsString(
            AiReplyService::AD_CONTEXT_HEADER."\nTítulo: Venta de chalet\nTexto: Venta de chalet en barrio Los Troncos. Almafuerte 457.\nLink: https://fb.me/chalet",
            $system,
        );
        $this->assertStringNotContainsString('Champagnat', $system);
    }

    public function test_without_an_ad_the_prompt_has_no_ad_section(): void
    {
        app(AiReplyService::class)->decide($this->conversation, $this->config);

        $this->assertStringNotContainsString(AiReplyService::AD_CONTEXT_HEADER, $this->sentSystemPrompt());
    }

    /** Instagram y Messenger solo traen el título: alcanza. Un link solo no dice qué muestra el anuncio. */
    public function test_an_ad_with_only_a_link_is_left_out(): void
    {
        $this->ad(null, null, now(), 'https://fb.me/x');

        app(AiReplyService::class)->decide($this->conversation, $this->config);

        $this->assertStringNotContainsString(AiReplyService::AD_CONTEXT_HEADER, $this->sentSystemPrompt());
    }

    /** Con el "Quiero más información" del anuncio, el modelo ya tiene en el prompt los productos del anuncio para mandar. */
    public function test_the_ad_brings_its_products_into_the_prompt(): void
    {
        Product::create(['tenant_id' => $this->conversation->tenant_id, 'name' => 'Galpón Av. Champagnat 3309', 'price' => 1500000, 'is_active' => true]);
        Product::create(['tenant_id' => $this->conversation->tenant_id, 'name' => 'Departamento 2 ambientes Centro', 'price' => 400000, 'is_active' => true]);
        $this->ad('Abdala Negocios Inmobiliarios', '¡Oportunidad de ALQUILER DE GALPÓN sobre Av. Champagnat!', now());

        app(AiReplyService::class)->decide($this->conversation, $this->config);

        $system = $this->sentSystemPrompt();
        $this->assertStringContainsString('Galpón Av. Champagnat 3309', $system);
        $this->assertStringNotContainsString('Departamento 2 ambientes Centro', $system);
    }

    /**
     * La respuesta al "Quiero más información" mandó las fichas del anuncio;
     * en el mensaje siguiente ("1 año y medio") esos productos tienen que
     * seguir en el prompt, con sus talles, para responder sobre ellos.
     */
    public function test_the_ad_products_stay_in_the_prompt_on_the_next_message(): void
    {
        Product::create(['tenant_id' => $this->conversation->tenant_id, 'name' => 'Galpón Av. Champagnat 3309', 'price' => 1500000, 'is_active' => true]);
        $this->ad('Abdala Negocios Inmobiliarios', '¡Oportunidad de ALQUILER DE GALPÓN sobre Av. Champagnat!', now());
        foreach ([[MessageDirection::OUTBOUND, '¡Hola! Te mando la ficha del galpón.'], [MessageDirection::INBOUND, '¿Desde cuándo está disponible?']] as [$direction, $content]) {
            Message::create([
                'tenant_id' => $this->conversation->tenant_id,
                'conversation_id' => $this->conversation->id,
                'sender_type' => $direction === MessageDirection::INBOUND ? SenderType::CONTACT : SenderType::SYSTEM,
                'content' => $content,
                'message_type' => MessageType::Text,
                'direction' => $direction,
            ]);
        }

        app(AiReplyService::class)->decide($this->conversation, $this->config);

        $this->assertStringContainsString('Galpón Av. Champagnat 3309', $this->sentSystemPrompt());
    }

    private function ad(?string $headline, ?string $body, \DateTimeInterface $referredAt, ?string $link = null): void
    {
        AdReferral::withoutGlobalScopes()->create([
            'tenant_id' => $this->conversation->tenant_id,
            'conversation_id' => $this->conversation->id,
            'contact_id' => $this->conversation->contact_id,
            'channel_id' => $this->conversation->channel_id,
            'platform' => 'whatsapp',
            'source_type' => 'ad',
            'ad_id' => (string) random_int(1000, 9999),
            'headline' => $headline,
            'body' => $body,
            'source_url' => $link,
            'dedupe_key' => uniqid('ad_'),
            'referred_at' => $referredAt,
        ]);
    }

    private function sentSystemPrompt(): string
    {
        $request = Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.anthropic.com'))->sole()[0];

        return $request['system'][0]['text'];
    }
}

<?php

namespace Tests\Feature\Api;

use App\Enums\AiProvider as AiProviderEnum;
use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Sticker;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Services\Ai\AiExtractionResult;
use App\Services\Ai\AiProvider;
use App\Services\Ai\AiReplyDecision;
use App\Services\Ai\AiToolset;
use App\Services\Ai\AiVerificationResult;
use App\Services\Ai\StructuredOutputSpec;
use App\Services\Ai\TenantAiProviderFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

/**
 * Chats V5.23.0: composer con stickers (biblioteca), GIFs (GIPHY) y el
 * resumen de conversación con la IA del tenant.
 */
class ChatsComposerTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private const WEBP = "RIFF\x24\x00\x00\x00WEBPVP8 \x18\x00\x00\x00fake-sticker-bytes";

    private Tenant $tenant;

    private User $user;

    /** @var list<array{url: string, body: array<mixed>|string}> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config()->set('services.facebook.graph_version', 'v26.0');
        config()->set('services.giphy.key', null);
        Http::fake(function (Request $request) {
            $url = $request->url();
            $this->sent[] = ['url' => $url, 'body' => $request->isMultipart() ? 'multipart' : $request->data()];
            if (str_contains($url, 'api.giphy.com/v1/gifs/search') || str_contains($url, 'api.giphy.com/v1/gifs/trending')) {
                return Http::response(['data' => [[
                    'id' => 'abc123',
                    'title' => 'Hola GIF',
                    'images' => ['fixed_width_small' => ['url' => 'https://media.giphy.com/media/abc123/100w.gif', 'width' => '100', 'height' => '80']],
                ]]], 200);
            }
            if (str_contains($url, 'api.giphy.com/v1/gifs/abc123')) {
                return Http::response(['data' => ['images' => [
                    'fixed_height' => ['url' => 'https://media.giphy.com/media/abc123/200.gif', 'mp4' => 'https://media.giphy.com/media/abc123/200.mp4'],
                ]]], 200);
            }
            if (str_contains($url, 'media.giphy.com')) {
                return Http::response('binary-gif-or-mp4', 200);
            }
            if (str_ends_with($url, '/messages')) {
                return Http::response(['messages' => [['id' => 'wamid_'.uniqid()]]], 200);
            }

            return Http::response(['id' => 'media_1'], 200);
        });

        $this->tenant = $this->createTenantWithRoles('Muebles Sur');
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Lucía Pérez']);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
    }

    public function test_summary_without_ai_key_says_how_to_configure_it(): void
    {
        $chat = $this->conversation();

        $this->postJson("/api/conversations/{$chat->id}/summary")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ai_not_configured');
    }

    public function test_summary_uses_tenant_ai_and_is_cached_until_a_new_message(): void
    {
        $chat = $this->conversation('Marta Gómez');
        $provider = $this->fakeAi();

        $this->postJson("/api/conversations/{$chat->id}/summary")
            ->assertOk()
            ->assertJsonPath('data.cached', false)
            ->assertJsonPath('data.summary', "Quién es: Marta.\nQué busca: un sillón.\nEn qué quedó: pidió precio.\nPróximos pasos: mandar cotización.");
        $this->assertSame(1, $provider->calls);
        $this->assertStringContainsString('Marta Gómez: Hola', (string) $provider->lastContent);

        $this->postJson("/api/conversations/{$chat->id}/summary")->assertOk()->assertJsonPath('data.cached', true);
        $this->assertSame(1, $provider->calls, 'Sin mensajes nuevos no se vuelve a pagar otra llamada.');

        $this->receiveInbound($chat);
        $this->postJson("/api/conversations/{$chat->id}/summary")->assertOk()->assertJsonPath('data.cached', false);
        $this->assertSame(2, $provider->calls);
    }

    public function test_summary_of_another_tenant_chat_is_forbidden(): void
    {
        $chat = $this->conversation();
        $this->fakeAi();
        $other = User::factory()->create(['tenant_id' => $this->createTenantWithRoles('Otra')->id]);
        Sanctum::actingAs($other);

        $this->postJson("/api/conversations/{$chat->id}/summary")->assertNotFound();
    }

    public function test_received_sticker_lands_in_library_once_and_can_be_renamed_and_searched(): void
    {
        $chat = $this->conversation();
        $this->incomingSticker($chat);
        $this->incomingSticker($chat);

        $this->assertSame(1, Sticker::withoutGlobalScopes()->count());
        $sticker = Sticker::withoutGlobalScopes()->first();
        $this->assertSame('received', $sticker->source);
        Storage::disk('public')->assertExists($sticker->path);

        $this->patchJson("/api/stickers/{$sticker->id}", ['name' => 'Pulgar arriba'])->assertOk()->assertJsonPath('data.name', 'Pulgar arriba');
        $this->getJson('/api/stickers?q=pulgar')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/stickers?q=PULGAR')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/stickers?q=gato')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_sticker_is_sent_as_webp_sticker_on_whatsapp(): void
    {
        $chat = $this->conversation();
        $this->receiveInbound($chat);
        $sticker = $this->libraryUpload();

        $this->postJson("/api/conversations/{$chat->id}/stickers/{$sticker->id}")
            ->assertCreated()
            ->assertJsonPath('data.message_type', 'sticker')
            ->assertJsonPath('data.media_mime_type', 'image/webp');

        $payload = collect($this->sent)->first(fn ($call) => str_ends_with($call['url'], '/messages'));
        $this->assertSame('sticker', $payload['body']['type']);
        $this->assertSame('media_1', $payload['body']['sticker']['id']);
        $this->assertSame(1, $sticker->fresh()->uses);
        $this->assertSame(1, Sticker::withoutGlobalScopes()->count(), 'El enviado no se duplica en la biblioteca.');
    }

    public function test_stickers_are_rejected_on_channels_without_support_and_only_webp_is_accepted(): void
    {
        $sticker = $this->libraryUpload();
        $instagram = $this->conversation(type: ChannelType::INSTAGRAM);

        $this->postJson("/api/conversations/{$instagram->id}/stickers/{$sticker->id}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'stickers_unsupported');

        $this->post('/api/stickers', ['file' => UploadedFile::fake()->createWithContent('foto.png', "\x89PNG fake")], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'invalid_sticker');
    }

    public function test_stickers_of_another_tenant_are_not_visible(): void
    {
        $this->libraryUpload();
        $other = User::factory()->create(['tenant_id' => $this->createTenantWithRoles('Otra')->id]);
        Sanctum::actingAs($other);

        $this->getJson('/api/stickers')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_gifs_are_hidden_without_key(): void
    {
        $this->getJson('/api/composer-features')
            ->assertOk()
            ->assertJsonPath('data.gifs', false)
            ->assertJsonPath('data.sticker_channels', ['whatsapp']);
        $this->getJson('/api/gifs?q=hola')->assertNotFound();
    }

    public function test_gif_search_and_send_as_mp4_video_on_whatsapp(): void
    {
        config()->set('services.giphy.key', 'giphy-test');
        $chat = $this->conversation();
        $this->receiveInbound($chat);

        $this->getJson('/api/composer-features')->assertJsonPath('data.gifs', true);
        $this->getJson('/api/gifs?q=hola')
            ->assertOk()
            ->assertJsonPath('data.0.id', 'abc123')
            ->assertJsonPath('data.0.preview', 'https://media.giphy.com/media/abc123/100w.gif');

        $this->postJson("/api/conversations/{$chat->id}/gifs", ['gif_id' => 'abc123'])
            ->assertCreated()
            ->assertJsonPath('data.message_type', 'video');
        $this->assertTrue(collect($this->sent)->contains(fn ($call) => $call['url'] === 'https://media.giphy.com/media/abc123/200.mp4'));
    }

    public function test_gif_id_is_validated_against_injection(): void
    {
        config()->set('services.giphy.key', 'giphy-test');
        $chat = $this->conversation();

        $this->postJson("/api/conversations/{$chat->id}/gifs", ['gif_id' => '../../evil'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'gif_unsupported');
    }

    private function libraryUpload(): Sticker
    {
        $response = $this->post('/api/stickers', [
            'file' => UploadedFile::fake()->createWithContent('pulgar.webp', self::WEBP),
            'name' => 'Pulgar',
        ], ['Accept' => 'application/json'])->assertCreated();

        return Sticker::withoutGlobalScopes()->findOrFail($response->json('data.id'));
    }

    private function incomingSticker(Conversation $chat): Message
    {
        $path = "messages/{$this->tenant->id}/".uniqid('wa_').'.webp';
        Storage::disk('public')->put($path, self::WEBP);

        return Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $chat->id,
            'sender_type' => SenderType::CONTACT,
            'sender_id' => $chat->contact_id,
            'content' => '',
            'message_type' => MessageType::Sticker,
            'media_url' => '/storage/'.$path,
            'media_mime_type' => 'image/webp',
            'direction' => MessageDirection::INBOUND,
            'external_id' => 'in.'.uniqid(),
        ]);
    }

    private function conversation(string $contactName = 'Contacto', ChannelType $type = ChannelType::WHATSAPP): Conversation
    {
        $attributes = ['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'type' => $type, 'name' => 'Canal '.uniqid(), 'status' => 'active'];
        if ($type === ChannelType::WHATSAPP) {
            $config = WhatsAppConfig::create(['phone_number_id' => 'PHONE_'.uniqid(), 'waba_id' => 'WABA_'.uniqid(), 'bussines_token' => Crypt::encryptString('token')]);
            $attributes['whatsapp_config_id'] = $config->id;
        }
        $channel = Channel::create($attributes);
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => $contactName,
            'phone' => '+54911'.random_int(10000000, 99999999),
            'source' => 'whatsapp',
            'external_id' => 'CONTACT_'.uniqid(),
        ]);
        $conversation = Conversation::create(['tenant_id' => $this->tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
        Message::withoutEvents(fn () => $this->receiveInbound($conversation, now()->subMinutes(5)));

        return $conversation->fresh(['contact', 'channel']);
    }

    private function fakeAi(): AiProvider
    {
        $config = AiConfig::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'provider' => AiProviderEnum::CLAUDE, 'enabled' => true]);
        $config->setEncryptedApiKey('sk-test');

        $provider = new class implements AiProvider
        {
            public int $calls = 0;

            public ?string $lastContent = null;

            public function generate(array $messages, string $systemPrompt, string $model, ?AiToolset $toolset = null): ?string
            {
                return null;
            }

            public function decide(array $messages, string $systemPrompt, string $model, bool $offerHandoff = true): AiReplyDecision
            {
                return AiReplyDecision::reply(null);
            }

            public function decideWithTools(array $messages, string $systemPrompt, string $model, AiToolset $toolset, bool $offerHandoff = true): AiReplyDecision
            {
                return AiReplyDecision::reply(null);
            }

            public function translate(string $content, string $systemPrompt, string $model): ?string
            {
                return null;
            }

            public function summarize(string $content, string $systemPrompt, string $model, int $maxTokens): ?string
            {
                $this->calls++;
                $this->lastContent = $content;

                return "Quién es: Marta.\nQué busca: un sillón.\nEn qué quedó: pidió precio.\nPróximos pasos: mandar cotización.";
            }

            public function listModels(): array
            {
                return [];
            }

            public function verify(string $systemPrompt, string $model): AiVerificationResult
            {
                return AiVerificationResult::ok();
            }

            public function extract(string $text, array $images, array $schema, string $systemPrompt, string $model, ?StructuredOutputSpec $spec = null): AiExtractionResult
            {
                return AiExtractionResult::failure('unsupported');
            }
        };

        $this->app->instance(TenantAiProviderFactory::class, new class($provider) extends TenantAiProviderFactory
        {
            public function __construct(private AiProvider $provider) {}

            public function make(AiConfig $config): ?AiProvider
            {
                return $this->provider;
            }
        });

        return $provider;
    }
}

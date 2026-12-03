<?php

namespace Tests\Feature;

use App\Enums\AiProvider;
use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\BotPrompt;
use App\Services\AiReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * El bot sabe de dónde es probablemente el cliente por la característica de
 * su teléfono, para hablar de envíos sin preguntárselo.
 */
class AiLeadLocationContextTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-test',
            'content' => [['type' => 'text', 'text' => '¡Hola!']], 'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ])]);
    }

    public function test_the_lead_location_goes_in_the_prompt(): void
    {
        [$conversation, $config] = $this->conversationWith(['phone' => '5492235550101', 'source' => 'whatsapp']);

        app(AiReplyService::class)->decide($conversation, $config);

        $this->assertStringContainsString(
            str_replace('{{location}}', 'Mar del Plata, Buenos Aires, Argentina', AiReplyService::LOCATION_RULE),
            $this->sentSystemPrompt(),
        );
    }

    /** La regla editada en Langfuse es la que llega al modelo, con la zona en lugar de {{location}}. */
    public function test_the_rule_edited_in_langfuse_reaches_the_model_with_the_location(): void
    {
        config(['langfuse.enabled' => true, 'langfuse.public_key' => 'pk-lf-test', 'langfuse.secret_key' => 'sk-lf-test']);
        Http::fake(fn (Request $request) => match (true) {
            str_contains($request->url(), 'api.anthropic.com') => null,
            str_contains($request->url(), rawurlencode(BotPrompt::LocationRule->value)) => Http::response(['name' => BotPrompt::LocationRule->value, 'prompt' => 'Envíos: el cliente sería de {{location}}.', 'version' => 2]),
            $request->method() === 'POST' => Http::response(['name' => $request['name'], 'prompt' => $request['prompt'], 'version' => 1], 201),
            default => Http::response(['message' => 'Prompt not found'], 404),
        });
        $this->artisan('langfuse:sync-prompts')->assertSuccessful();
        [$conversation, $config] = $this->conversationWith(['phone' => '5493515551234', 'source' => 'whatsapp']);

        app(AiReplyService::class)->decide($conversation, $config);

        $system = $this->sentSystemPrompt();
        $this->assertStringContainsString('Envíos: el cliente sería de Córdoba, Córdoba, Argentina.', $system);
        $this->assertStringNotContainsString('## Ubicación probable del cliente', $system);
    }

    public function test_a_contact_without_phone_has_no_location_section(): void
    {
        [$conversation, $config] = $this->conversationWith(['external_id' => '17841400000000000', 'source' => 'instagram']);

        app(AiReplyService::class)->decide($conversation, $config);

        $this->assertStringNotContainsString('## Ubicación probable del cliente', $this->sentSystemPrompt());
    }

    /**
     * @param  array<string, string>  $contactAttributes
     * @return array{Conversation, AiConfig}
     */
    private function conversationWith(array $contactAttributes): array
    {
        $tenant = Tenant::create(['name' => 'Abdala']);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $channel = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'type' => ChannelType::WHATSAPP, 'name' => 'Main', 'status' => 'active']);
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Jane Doe', ...$contactAttributes]);
        $conversation = Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
        $config = AiConfig::withoutGlobalScopes()->create(['tenant_id' => $tenant->id, 'provider' => AiProvider::CLAUDE, 'model' => 'claude-test', 'enabled' => true]);
        $config->setEncryptedApiKey('sk-ant-test');

        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::CONTACT,
            'content' => '¿Hacen envíos?',
            'message_type' => MessageType::Text,
            'direction' => MessageDirection::INBOUND,
        ]);

        return [$conversation, $config];
    }

    private function sentSystemPrompt(): string
    {
        $request = Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.anthropic.com'))->sole()[0];

        return $request['system'][0]['text'];
    }
}

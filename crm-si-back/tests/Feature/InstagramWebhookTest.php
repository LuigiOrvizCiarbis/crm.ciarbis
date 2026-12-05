<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Events\MessageSent;
use App\Events\TenantMessageReceived;
use App\Jobs\EvaluateAutomationEventJob;
use App\Jobs\GenerateAiReplyJob;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramComment;
use App\Models\InstagramConfig;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class InstagramWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = '/api/instagram-webhook';

    private const APP_SECRET = 'test-app-secret';

    private const VERIFY_TOKEN = 'test-verify-token';

    /** Par real de prod: la Send API devolvió OLD_MID y el echo llegó con NEW_MID. */
    private const OLD_MID = 'aWdfZAG1faXRlbToxOklHTWVzc2FnZAUlEOjE3ODQxNDc4MDkyMDM1NjM5OjM0MDI4MjM2Njg0MTcxMDMwMTI0NDI2MDM4OTAzODYxOTg2ODUzNTozMzEzOTI2OTYwOTM0MDYwNzA2MjQ0MDY2MzU4Mjc2OTE1MgZDZD';

    private const NEW_MID = 'bmV3X2lnX2RtX2l0ZAW06MTpJR01lc3NhZA2VJRDoxNzg0MTQ3ODA5MjAzNTYzOTozNDAyODIzNjY4NDE3MTAzMDEyNDQyNjAzODkwMzg2MTk4Njg1MzU6MzMxMzkyNjk2MDkzNDA2MDcwNjI0NDA2NjM1ODI3NjkxNTIZD';

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.facebook.app_secret', self::APP_SECRET);
        config()->set('services.facebook.verify_token', self::VERIFY_TOKEN);
        config()->set('services.facebook.graph_version', 'v21.0');
    }

    public function test_get_verify_with_correct_token_returns_challenge(): void
    {
        $response = $this->get(self::ENDPOINT.'?hub_mode=subscribe&hub_verify_token='.self::VERIFY_TOKEN.'&hub_challenge=CH123');

        $response->assertOk();
        $this->assertSame('CH123', $response->getContent());
    }

    public function test_get_verify_with_wrong_token_returns_403(): void
    {
        $response = $this->get(self::ENDPOINT.'?hub_mode=subscribe&hub_verify_token=WRONG&hub_challenge=CH123');

        $response->assertStatus(403);
    }

    public function test_post_with_invalid_signature_returns_403(): void
    {
        [$channel] = $this->createChannel();
        $payload = $this->messagingPayload($channel->external_id, 'IGSID_1', 'hola', 'mid_1');

        $response = $this->postWebhook($payload, 'sha256=deadbeef');

        $response->assertStatus(403);
        $this->assertSame(0, Message::count());
    }

    public function test_inbound_text_creates_contact_conversation_and_message(): void
    {
        Event::fake([MessageSent::class, TenantMessageReceived::class]);
        Queue::fake();
        Http::fake(); // el hydrate de perfil no debe romper

        [$channel, $tenant] = $this->createChannel();

        $payload = $this->messagingPayload($channel->external_id, 'IGSID_1', 'hola', 'mid_1');
        $this->postWebhook($payload)->assertOk();

        $contact = Contact::first();
        $this->assertSame('instagram', $contact->source);
        $this->assertSame('IGSID_1', $contact->external_id);
        $this->assertNull($contact->phone);

        $conversation = Conversation::first();
        $this->assertFalse((bool) $conversation->ai_autoreply_enabled);

        $message = Message::first();
        $this->assertSame('hola', $message->content);
        $this->assertSame(MessageDirection::INBOUND, $message->direction);
        $this->assertSame('mid_1', $message->external_id);
        $this->assertFalse($message->sent_from_native_app);

        Event::assertDispatched(MessageSent::class);
        Event::assertDispatched(TenantMessageReceived::class);
        // Con ai_autoreply_default=false (default del canal) no se despacha IA.
        Queue::assertNotPushed(GenerateAiReplyJob::class);
    }

    public function test_contact_name_and_avatar_are_hydrated_from_profile(): void
    {
        Event::fake();
        Storage::fake('public');
        Http::fake([
            'graph.facebook.com/*' => Http::response([
                'name' => 'Ana Pérez',
                'username' => 'anaperez',
                'profile_pic' => 'https://cdn.example.com/ana.png',
            ], 200),
            'https://cdn.example.com/*' => Http::response('PNGDATA', 200, ['Content-Type' => 'image/png']),
        ]);

        [$channel] = $this->createChannel();

        $this->postWebhook($this->messagingPayload($channel->external_id, 'IGSID_1', 'hola', 'mid_pic'))->assertOk();

        $contact = Contact::first();
        $this->assertSame('Ana Pérez', $contact->name);
        $this->assertSame('instagram', $contact->avatar_source);
        $this->assertStringEndsWith('.png', $contact->avatar_path);
        Storage::disk('public')->assertExists($contact->avatar_path);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'fields=name%2Cusername%2Cprofile_pic'));
    }

    public function test_comment_webhook_creates_comment_with_private_reply_deadline(): void
    {
        Queue::fake();
        Http::fake();
        [$channel] = $this->createChannel();
        $payload = [
            'object' => 'instagram',
            'entry' => [[
                'id' => $channel->external_id,
                'changes' => [[
                    'field' => 'comments',
                    'value' => [
                        'id' => 'comment_1',
                        'from' => ['id' => 'IGSID_COMMENTER', 'username' => 'ana'],
                        'text' => '¿Cuál es el precio?',
                        'media' => ['id' => 'media_1', 'media_product_type' => 'FEED'],
                    ],
                ]],
            ]],
        ];

        $this->postWebhook($payload)->assertOk();
        $comment = InstagramComment::firstOrFail();
        $this->assertSame('comment_1', $comment->external_id);
        $this->assertSame('IGSID_COMMENTER', $comment->author_external_id);
        $this->assertTrue($comment->private_reply_deadline->isFuture());
        Queue::assertPushed(EvaluateAutomationEventJob::class, fn ($job) => $job->tenantId === $channel->tenant_id
            && $job->event['subject_id'] === $comment->id
            && $job->event['text'] === '¿Cuál es el precio?'
        );
    }

    public function test_comment_webhook_in_direct_field_format_is_also_parsed(): void
    {
        Http::fake();
        [$channel] = $this->createChannel();
        $payload = [
            'object' => 'instagram',
            'entry' => [[
                'id' => $channel->external_id,
                'field' => 'comments',
                'value' => [
                    'id' => 'comment_direct',
                    'from' => ['id' => 'IGSID_DIRECT', 'username' => 'lucia'],
                    'text' => 'INFO',
                    'media' => ['id' => 'media_direct', 'media_product_type' => 'REELS'],
                ],
            ]],
        ];

        $this->postWebhook($payload)->assertOk();

        $comment = InstagramComment::firstOrFail();
        $this->assertSame('comment_direct', $comment->external_id);
        $this->assertSame('INFO', $comment->text);
    }

    public function test_duplicate_comment_webhook_is_deduplicated(): void
    {
        Http::fake();
        [$channel] = $this->createChannel();
        $payload = [
            'object' => 'instagram',
            'entry' => [[
                'id' => $channel->external_id,
                'changes' => [[
                    'field' => 'comments',
                    'value' => ['id' => 'comment_dup', 'from' => ['id' => 'IGSID_COMMENTER'], 'text' => 'hola'],
                ]],
            ]],
        ];

        $this->postWebhook($payload)->assertOk();
        $this->postWebhook($payload)->assertOk();
        $this->assertSame(1, InstagramComment::where('external_id', 'comment_dup')->count());
    }

    public function test_inbound_dispatches_ai_reply_when_autoreply_enabled(): void
    {
        Event::fake();
        Queue::fake();
        Http::fake();

        [$channel, $tenant] = $this->createChannel(aiDefault: true);

        AiConfig::create([
            'tenant_id' => $tenant->id,
            'provider' => 'claude',
            'api_key' => Crypt::encryptString('sk-test'),
            'model' => 'claude-sonnet-5',
            'enabled' => true,
        ]);

        $payload = $this->messagingPayload($channel->external_id, 'IGSID_1', 'hola bot', 'mid_ai');
        $this->postWebhook($payload)->assertOk();

        $this->assertTrue((bool) Conversation::first()->ai_autoreply_enabled);
        Queue::assertPushed(GenerateAiReplyJob::class);
    }

    public function test_echo_from_ig_app_disables_autoreply_handoff(): void
    {
        Event::fake();
        Queue::fake();
        Http::fake();

        [$channel] = $this->createChannel(aiDefault: true);

        // Echo tipeado por el dueño desde la app de IG (mid desconocido, no
        // deduplicado) → handoff: el bot se apaga en esa conversación.
        $payload = $this->messagingPayload('IGSID_1', $channel->external_id, 'respondo yo', 'mid_echo_handoff', isEcho: true);
        $this->postWebhook($payload)->assertOk();

        $this->assertFalse((bool) Conversation::first()->ai_autoreply_enabled);
        Queue::assertNotPushed(GenerateAiReplyJob::class);
    }

    /**
     * Meta devuelve el mid de la Send API con prefijo `ig_dm_item` y el echo
     * del mismo mensaje llega con `new_ig_dm_item`: no es un humano tipeando,
     * así que no se duplica ni apaga la IA.
     */
    public function test_echo_with_alternate_mid_prefix_is_deduped_and_keeps_autoreply(): void
    {
        Event::fake();
        Queue::fake();
        Http::fake();

        [$channel, $tenant] = $this->createChannel(aiDefault: true);
        $this->postWebhook($this->messagingPayload($channel->external_id, 'IGSID_1', 'hola', 'mid_in'))->assertOk();
        $this->createOutbound($tenant, 'respuesta IA', self::OLD_MID);

        $payload = $this->messagingPayload('IGSID_1', $channel->external_id, 'respuesta IA', self::NEW_MID, isEcho: true);
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(1, Message::where('direction', MessageDirection::OUTBOUND)->count());
        $this->assertTrue((bool) Conversation::first()->ai_autoreply_enabled);
    }

    public function test_inbound_reply_to_alternate_prefix_resolves_quoted_message(): void
    {
        Event::fake();
        Queue::fake();
        Http::fake();

        [$channel, $tenant] = $this->createChannel();
        $this->postWebhook($this->messagingPayload($channel->external_id, 'IGSID_1', 'hola', 'mid_in'))->assertOk();
        $outbound = $this->createOutbound($tenant, 'respuesta IA', self::OLD_MID);

        $payload = $this->messagingPayload($channel->external_id, 'IGSID_1', 'cito', 'mid_quote');
        $payload['entry'][0]['messaging'][0]['message']['reply_to'] = ['mid' => self::NEW_MID];
        $this->postWebhook($payload)->assertOk();

        $this->assertSame($outbound->id, Message::where('external_id', 'mid_quote')->value('reply_to_message_id'));
    }

    public function test_inbound_via_changes_format_is_also_parsed(): void
    {
        Event::fake();
        Http::fake();

        [$channel] = $this->createChannel();

        $payload = $this->changesPayload($channel->external_id, 'IGSID_1', 'desde changes', 'mid_changes');
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(1, Message::count());
        $this->assertSame('desde changes', Message::first()->content);
    }

    public function test_inbound_image_attachment_is_downloaded(): void
    {
        Event::fake();
        Storage::fake('public');
        Http::fake([
            'https://cdn.example.com/*' => Http::response('BINARYDATA', 200, ['Content-Type' => 'image/jpeg']),
            '*' => Http::response([], 200),
        ]);

        [$channel, $tenant] = $this->createChannel();

        $payload = $this->attachmentPayload($channel->external_id, 'IGSID_1', 'image', 'https://cdn.example.com/pic.jpg', 'mid_img');
        $this->postWebhook($payload)->assertOk();

        $message = Message::first();
        $this->assertNotNull($message->media_url);
        $this->assertStringContainsString("messages/{$tenant->id}/", $message->media_url);
        Storage::disk('public')->assertExists(str_replace('/storage/', '', $message->media_url));
    }

    public function test_echo_message_is_stored_as_outbound(): void
    {
        Event::fake();
        Http::fake();

        [$channel] = $this->createChannel();

        // is_echo: sender = negocio, recipient = contacto.
        $payload = $this->messagingPayload('IGSID_1', $channel->external_id, 'respuesta del dueño', 'mid_echo', isEcho: true);
        $this->postWebhook($payload)->assertOk();

        $message = Message::first();
        $this->assertSame(MessageDirection::OUTBOUND, $message->direction);
        $this->assertSame('mid_echo', $message->external_id);
        // El echo lo escribió el negocio: se muestra como mensaje propio.
        $this->assertSame(SenderType::USER, $message->sender_type);
        $this->assertSame($channel->user_id, $message->sender_id);
        // Pero se escribió en la app de Instagram, no en el CRM.
        $this->assertTrue($message->sent_from_native_app);
    }

    public function test_echo_of_a_crm_sent_message_is_not_marked_as_native_app(): void
    {
        Event::fake();
        Http::fake();

        [$channel] = $this->createChannel();
        $this->postWebhook($this->messagingPayload($channel->external_id, 'IGSID_1', 'hola', 'mid_in'))->assertOk();
        $conversation = Conversation::first();

        // Lo envió el CRM: el mid ya está guardado cuando Meta devuelve el echo.
        Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $channel->user_id,
            'content' => 'desde el CRM',
            'message_type' => 'text',
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => 'mid_crm',
        ]);
        $this->postWebhook($this->messagingPayload('IGSID_1', $channel->external_id, 'desde el CRM', 'mid_crm', isEcho: true))->assertOk();

        $this->assertSame(1, Message::where('external_id', 'mid_crm')->count());
        $this->assertFalse(Message::where('external_id', 'mid_crm')->first()->sent_from_native_app);
    }

    public function test_duplicate_mid_is_deduped(): void
    {
        Event::fake();
        Http::fake();

        [$channel] = $this->createChannel();

        $payload = $this->messagingPayload($channel->external_id, 'IGSID_1', 'hola', 'mid_dup');
        $this->postWebhook($payload)->assertOk();
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(1, Message::where('external_id', 'mid_dup')->count());
    }

    /**
     * El page_id NO resuelve el canal de Instagram. Un evento cuyo entry.id sea
     * el page_id es de Messenger, no de Instagram: procesarlo acá metería el
     * mensaje en el canal equivocado.
     */
    public function test_entry_id_matching_page_id_does_not_resolve_instagram_channel(): void
    {
        Event::fake();
        Http::fake();

        [$channel, $tenant, $config] = $this->createChannel();

        $payload = $this->messagingPayload($config->page_id, 'IGSID_1', 'hola', 'mid_pg');
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(0, Message::count());
    }

    /**
     * El backfill de webhook_object_id sólo aplica cuando nunca se seteó.
     */
    public function test_webhook_object_id_is_backfilled_only_when_null(): void
    {
        Event::fake();
        Http::fake();

        [$channel, $tenant, $config] = $this->createChannel();
        $config->update(['webhook_object_id' => null]);

        $payload = $this->messagingPayload('IG_BIZ_1', 'IGSID_1', 'hola', 'mid_bf');
        $this->postWebhook($payload)->assertOk();

        $this->assertSame(1, Message::count());
        $this->assertSame('IG_BIZ_1', $config->refresh()->webhook_object_id);
    }

    /**
     * Aislamiento: un evento de Messenger (object=page) posteado al webhook de
     * Instagram se descarta sin crear nada y sin tocar webhook_object_id, que es
     * lo que antes se corrompía vía el match por page_id.
     */
    public function test_messenger_event_posted_to_instagram_webhook_is_ignored(): void
    {
        Event::fake();
        Http::fake();

        [$channel, $tenant, $config] = $this->createChannel();

        $payload = $this->messagingPayload($config->page_id, 'PSID_1', 'hola', 'mid_fb');
        $payload['object'] = 'page';

        $this->postWebhook($payload)->assertOk();

        $this->assertSame(0, Message::count());
        $this->assertSame(0, Contact::count());
        $this->assertSame('IG_BIZ_1', $config->refresh()->webhook_object_id);
    }

    // ---------------------------------------------------------------------

    /**
     * @return array{0: Channel, 1: Tenant, 2: InstagramConfig}
     */
    private function createChannel(bool $aiDefault = false): array
    {
        $tenant = Tenant::create(['name' => 'Acme']);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);

        $config = InstagramConfig::create([
            'tenant_id' => $tenant->id,
            'ig_user_id' => 'IG_BIZ_1',
            'page_id' => 'PAGE_1',
            'webhook_object_id' => 'IG_BIZ_1',
            'username' => 'acme',
            'page_access_token' => Crypt::encryptString('PAGE_TOKEN'),
            'ai_autoreply_default' => $aiDefault,
        ]);

        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'instagram_config_id' => $config->id,
            'type' => ChannelType::INSTAGRAM,
            'external_id' => 'IG_BIZ_1',
            'name' => '@acme',
            'status' => 'active',
        ]);

        return [$channel, $tenant, $config];
    }

    private function createOutbound(Tenant $tenant, string $content, string $externalId): Message
    {
        return Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => Conversation::firstOrFail()->id,
            'sender_type' => SenderType::SYSTEM,
            'direction' => MessageDirection::OUTBOUND,
            'content' => $content,
            'message_type' => 'text',
            'external_id' => $externalId,
            'delivered_at' => now(),
        ]);
    }

    private function postWebhook(array $payload, ?string $signature = null)
    {
        $body = json_encode($payload);
        $signature ??= 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET);

        return $this->call(
            'POST',
            self::ENDPOINT,
            [],
            [],
            [],
            ['HTTP_X-Hub-Signature-256' => $signature, 'CONTENT_TYPE' => 'application/json'],
            $body,
        );
    }

    private function messagingPayload(string $entryId, string $senderId, string $text, string $mid, bool $isEcho = false): array
    {
        $message = ['mid' => $mid, 'text' => $text];
        if ($isEcho) {
            $message['is_echo'] = true;
        }

        return [
            'object' => 'instagram',
            'entry' => [[
                'id' => $entryId,
                'time' => now()->timestamp,
                'messaging' => [[
                    'sender' => ['id' => $senderId],
                    'recipient' => ['id' => $isEcho ? 'IGSID_1' : $entryId],
                    'message' => $message,
                ]],
            ]],
        ];
    }

    private function changesPayload(string $entryId, string $senderId, string $text, string $mid): array
    {
        return [
            'object' => 'instagram',
            'entry' => [[
                'id' => $entryId,
                'time' => now()->timestamp,
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'sender' => ['id' => $senderId],
                        'recipient' => ['id' => $entryId],
                        'message' => ['mid' => $mid, 'text' => $text],
                    ],
                ]],
            ]],
        ];
    }

    private function attachmentPayload(string $entryId, string $senderId, string $type, string $url, string $mid): array
    {
        return [
            'object' => 'instagram',
            'entry' => [[
                'id' => $entryId,
                'time' => now()->timestamp,
                'messaging' => [[
                    'sender' => ['id' => $senderId],
                    'recipient' => ['id' => $entryId],
                    'message' => [
                        'mid' => $mid,
                        'attachments' => [[
                            'type' => $type,
                            'payload' => ['url' => $url],
                        ]],
                    ],
                ]],
            ]],
        ];
    }
}

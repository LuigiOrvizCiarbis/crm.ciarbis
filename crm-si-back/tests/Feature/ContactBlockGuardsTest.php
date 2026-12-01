<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MarketingConsentStatus;
use App\Enums\MessageDirection;
use App\Enums\TemplateCategory;
use App\Enums\TemplateStatus;
use App\Events\ScheduledMessageUpdated;
use App\Exceptions\ContactBlockedException;
use App\Jobs\EvaluateAutomationEventJob;
use App\Jobs\SendInvoiceReminderJob;
use App\Jobs\SendInvoiceWhatsAppJob;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Invoice;
use App\Models\InvoiceEvent;
use App\Models\InvoiceSetting;
use App\Models\MailConfig;
use App\Models\MailIntake;
use App\Models\Message;
use App\Models\ScheduledMessage;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use App\Services\InstagramCommentService;
use App\Services\MailMessageService;
use App\Services\WhatsAppTemplateService;
use DirectoryTree\ImapEngine\Address;
use DirectoryTree\ImapEngine\MessageInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\Concerns\BuildsInstagramConversation;
use Tests\Concerns\BuildsMessengerConversation;
use Tests\TestCase;

/**
 * Un contacto bloqueado no recibe envíos (plantillas, campañas, programados,
 * facturas, IG/Messenger/mail) y sus entrantes se descartan; los ecos de lo
 * que el negocio mandó desde la app nativa sí se guardan.
 */
class ContactBlockGuardsTest extends TestCase
{
    use BuildsInstagramConversation;
    use BuildsMessengerConversation;
    use RefreshDatabase;

    private const APP_SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.facebook.app_secret', self::APP_SECRET);
        config()->set('services.facebook.graph_version', 'v21.0');
        config()->set('services.meta.human_agent_enabled', false);
    }

    public function test_broadcast_estimate_excludes_blocked_contacts(): void
    {
        [$user, $channel, $template] = $this->createWhatsAppSetup(TemplateCategory::Marketing);
        $this->createWhatsAppConversation($user, $channel);
        $this->createWhatsAppConversation($user, $channel)->contact->forceFill(['blocked_at' => now()])->save();
        Sanctum::actingAs($user);

        $this->postJson('/api/broadcasts/estimate', [
            'name' => 'Promo',
            'channel_id' => $channel->id,
            'template_id' => $template->id,
            'components' => [],
            'filters' => [],
            'launch' => 'now',
            'interval_seconds' => 15,
        ])->assertOk()->assertJsonPath('data.audience_count', 1);
    }

    public function test_template_send_to_blocked_contact_throws_without_calling_meta(): void
    {
        Http::fake();
        [$user, $channel, $template] = $this->createWhatsAppSetup(TemplateCategory::Marketing);
        $conversation = $this->createWhatsAppConversation($user, $channel);
        $conversation->contact->forceFill(['blocked_at' => now()])->save();

        try {
            app(WhatsAppTemplateService::class)->sendTemplateMessage($conversation->fresh(), $template, [], $user);
            $this->fail('Se esperaba ContactBlockedException.');
        } catch (ContactBlockedException $e) {
            $this->assertSame('El contacto está bloqueado.', $e->getMessage());
        }

        Http::assertNothingSent();
        $this->assertSame(0, Message::count());
    }

    public function test_scheduling_a_message_for_blocked_contact_is_rejected(): void
    {
        Event::fake([ScheduledMessageUpdated::class]);
        [$user, $conversation] = $this->createMessengerConversation();
        $conversation->contact->forceFill(['blocked_at' => now()])->save();
        Sanctum::actingAs($user);

        $this->postJson("/api/conversations/{$conversation->id}/scheduled-messages", [
            'type' => 'text',
            'content' => 'Te escribo mañana',
            'scheduled_for' => now()->utc()->addHour()->toIso8601String(),
        ])->assertStatus(422)->assertJsonPath('message', 'El contacto está bloqueado.');

        $this->assertSame(0, ScheduledMessage::count());
    }

    public function test_invoice_jobs_fail_for_blocked_contact_without_sending(): void
    {
        Http::fake();
        [$user, $channel] = $this->createWhatsAppSetup(TemplateCategory::Utility);
        $tenantId = $user->tenant_id;
        $invoiceTemplate = $this->createTemplate($channel, TemplateCategory::Utility, 'factura', [
            ['type' => 'HEADER', 'format' => 'DOCUMENT'],
            ['type' => 'BODY', 'text' => 'Hola'],
        ]);
        $reminderTemplate = $this->createTemplate($channel, TemplateCategory::Utility, 'recordatorio', [
            ['type' => 'BODY', 'text' => 'Recordatorio'],
        ]);
        InvoiceSetting::create([
            'tenant_id' => $tenantId,
            'whatsapp_channel_id' => $channel->id,
            'whatsapp_template_id' => $invoiceTemplate->id,
            'reminder_template_id' => $reminderTemplate->id,
            'enabled' => true,
        ]);
        $contact = $this->createWhatsAppConversation($user, $channel)->contact;
        $contact->forceFill(['blocked_at' => now()])->save();

        $invoice = Invoice::create([
            'tenant_id' => $tenantId,
            'contact_id' => $contact->id,
            'number' => 'INV-1',
            'concept' => 'Abono',
            'amount_cents' => 1000,
            'status' => 'issued',
            'due_on' => now()->addDays(10)->toDateString(),
        ]);
        app()->call([new SendInvoiceWhatsAppJob($invoice->id, $tenantId), 'handle']);

        $invoice->refresh();
        $this->assertSame('failed', $invoice->delivery_status);
        $this->assertSame('El contacto está bloqueado.', $invoice->delivery_error);
        $this->assertSame('El contacto está bloqueado.', InvoiceEvent::where('type', 'message_failed')->sole()->details['error']);

        $invoice->update(['delivery_status' => 'delivered', 'delivery_error' => null]);
        app()->call([new SendInvoiceReminderJob($invoice->id, $tenantId), 'handle']);

        $this->assertSame('El contacto está bloqueado.', InvoiceEvent::where('type', 'reminder_failed')->sole()->details['error']);
        $this->assertSame(0, $invoice->refresh()->reminders_sent);
        Http::assertNothingSent();
        $this->assertSame(0, Message::count());
    }

    public function test_instagram_blocked_contact_inbound_is_dropped_echo_kept_and_send_rejected(): void
    {
        Event::fake();
        Queue::fake();
        Http::fake();
        [$user, $conversation] = $this->createInstagramConversation();
        $conversation->contact->forceFill(['blocked_at' => now()])->save();
        $before = Message::count();

        $this->postWebhook('/api/instagram-webhook', $this->instagramPayload('IG_BIZ_1', 'IGSID_1', 'IG_BIZ_1', 'hola', 'mid_in'))->assertOk();
        $this->assertSame($before, Message::count());

        $this->postWebhook('/api/instagram-webhook', $this->instagramPayload('IGSID_1', 'IG_BIZ_1', 'IGSID_1', 'respuesta', 'mid_echo', isEcho: true))->assertOk();
        $echo = Message::where('external_id', 'mid_echo')->sole();
        $this->assertSame(MessageDirection::OUTBOUND, $echo->direction);
        $this->assertSame($conversation->id, $echo->conversation_id);

        $requestsBeforeSend = count(Http::recorded());
        Sanctum::actingAs($user);
        $this->sendText($conversation)->assertStatus(422)->assertJsonPath('message', 'El contacto está bloqueado.');
        Http::assertSentCount($requestsBeforeSend);
    }

    public function test_messenger_blocked_contact_inbound_is_dropped_echo_kept_and_send_rejected(): void
    {
        Event::fake();
        Queue::fake();
        Http::fake();
        [$user, $conversation] = $this->createMessengerConversation();
        $conversation->contact->forceFill(['blocked_at' => now()])->save();
        $before = Message::count();

        $this->postWebhook('/api/messenger-webhook', $this->messengerPayload([
            'sender' => ['id' => 'PSID_1'],
            'recipient' => ['id' => 'PAGE_1'],
            'message' => ['mid' => 'mid_in', 'text' => 'hola'],
        ]))->assertOk();
        $this->assertSame($before, Message::count());

        $this->postWebhook('/api/messenger-webhook', $this->messengerPayload([
            'sender' => ['id' => 'PAGE_1'],
            'recipient' => ['id' => 'PSID_1'],
            'message' => ['mid' => 'mid_echo', 'text' => 'respondo yo', 'is_echo' => true],
        ]))->assertOk();
        $echo = Message::where('external_id', 'mid_echo')->sole();
        $this->assertSame(MessageDirection::OUTBOUND, $echo->direction);
        $this->assertSame($conversation->id, $echo->conversation_id);

        $requestsBeforeSend = count(Http::recorded());
        Sanctum::actingAs($user);
        $this->sendText($conversation)->assertStatus(422)->assertJsonPath('message', 'El contacto está bloqueado.');
        Http::assertSentCount($requestsBeforeSend);
    }

    public function test_mail_from_blocked_contact_is_not_stored_and_reply_is_rejected(): void
    {
        $tenant = $this->seedTenantWithRoles();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole('Owner');
        $config = MailConfig::create([
            'tenant_id' => $tenant->id,
            'email_address' => 'soporte@acme.com',
            'imap_host' => 'imap.acme.com',
            'imap_port' => 993,
            'imap_encryption' => 'ssl',
            'smtp_host' => 'smtp.acme.com',
            'smtp_port' => 465,
            'smtp_encryption' => 'ssl',
            'password' => Crypt::encryptString('x'),
        ]);
        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'mail_config_id' => $config->id,
            'type' => ChannelType::MAIL,
            'external_id' => 'soporte@acme.com',
            'name' => 'Soporte',
            'status' => 'active',
        ]);
        $contact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Cliente',
            'email' => 'Cliente@Example.com',
            'source' => 'mail',
            'external_id' => 'cliente@example.com',
        ]);
        $contact->forceFill(['blocked_at' => now()])->save();
        $conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        $service = app(MailMessageService::class);
        $method = new \ReflectionMethod($service, 'storeIncomingMessage');
        $stored = $method->invoke($service, $channel, $config, $this->fakeInboundMail('cliente@example.com'), '1');

        $this->assertFalse((bool) $stored);
        $this->assertSame(0, Message::count());
        $this->assertSame(0, MailIntake::count());

        Sanctum::actingAs($user);
        $this->sendText($conversation)->assertStatus(422)->assertJsonPath('message', 'El contacto está bloqueado.');
        $this->assertSame(0, Message::count());
    }

    /** El comentario es público en Instagram: se guarda para poder moderarlo, pero sin automatizaciones. */
    public function test_instagram_comment_from_blocked_author_is_kept_for_moderation_without_automations(): void
    {
        Queue::fake();
        Http::fake(['https://graph.facebook.com/*' => Http::response(['success' => true])]);
        [$user, $conversation] = $this->createInstagramConversation();
        $conversation->contact->forceFill(['blocked_at' => now()])->save();

        $comment = app(InstagramCommentService::class)->processWebhook('IG_BIZ_1', [
            'id' => 'comment_1',
            'from' => ['id' => 'IGSID_1', 'username' => 'fulano'],
            'text' => '¿Precio?',
            'media' => ['id' => 'media_1', 'media_product_type' => 'FEED'],
        ]);

        $this->assertNotNull($comment);
        Queue::assertNotPushed(EvaluateAutomationEventJob::class);

        Sanctum::actingAs($user);
        $this->postJson("/api/instagram-comments/{$comment->id}/hide")->assertOk()->assertJsonPath('data.visibility', 'hidden');
    }

    // ---------------------------------------------------------------------

    /**
     * @return array{0: User, 1: Channel, 2: WhatsAppTemplate}
     */
    private function createWhatsAppSetup(TemplateCategory $category): array
    {
        $tenant = $this->seedTenantWithRoles();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole('Owner');

        $config = WhatsAppConfig::create([
            'phone_number_id' => 'phone-'.uniqid(),
            'waba_id' => 'waba-'.uniqid(),
            'bussines_token' => Crypt::encryptString('token'),
        ]);
        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'whatsapp_config_id' => $config->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp',
            'status' => 'active',
        ]);

        return [$user, $channel, $this->createTemplate($channel, $category, 'promo', [['type' => 'BODY', 'text' => 'Hola']])];
    }

    private function createTemplate(Channel $channel, TemplateCategory $category, string $name, array $components): WhatsAppTemplate
    {
        return WhatsAppTemplate::create([
            'tenant_id' => $channel->tenant_id,
            'whatsapp_config_id' => $channel->whatsapp_config_id,
            'external_id' => 'template-'.uniqid(),
            'name' => $name,
            'language' => 'es_AR',
            'category' => $category,
            'status' => TemplateStatus::Approved,
            'components' => $components,
            'synced_at' => now(),
        ]);
    }

    private function createWhatsAppConversation(User $user, Channel $channel): Conversation
    {
        $contact = Contact::create([
            'tenant_id' => $user->tenant_id,
            'name' => 'Contacto '.uniqid(),
            'phone' => '+54911'.random_int(10000000, 99999999),
            'source' => 'whatsapp',
            'marketing_consent_status' => MarketingConsentStatus::Granted,
            'marketing_consent_source' => 'inbound_message',
            'marketing_consent_at' => now(),
        ]);

        return Conversation::create([
            'tenant_id' => $user->tenant_id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);
    }

    private function sendText(Conversation $conversation): TestResponse
    {
        return $this->postJson('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'text',
            'content' => 'Hola de nuevo',
        ]);
    }

    private function postWebhook(string $endpoint, array $payload): TestResponse
    {
        $body = json_encode($payload);

        return $this->call('POST', $endpoint, [], [], [], [
            'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, self::APP_SECRET),
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    private function instagramPayload(string $entryId, string $senderId, string $recipientId, string $text, string $mid, bool $isEcho = false): array
    {
        return [
            'object' => 'instagram',
            'entry' => [[
                'id' => $entryId,
                'time' => now()->timestamp,
                'messaging' => [[
                    'sender' => ['id' => $senderId],
                    'recipient' => ['id' => $recipientId],
                    'message' => ['mid' => $mid, 'text' => $text] + ($isEcho ? ['is_echo' => true] : []),
                ]],
            ]],
        ];
    }

    private function messengerPayload(array $event): array
    {
        return [
            'object' => 'page',
            'entry' => [[
                'id' => 'PAGE_1',
                'time' => now()->timestamp,
                'messaging' => [$event],
            ]],
        ];
    }

    private function fakeInboundMail(string $from): MessageInterface
    {
        $address = Mockery::mock(Address::class);
        $address->shouldReceive('email')->andReturn($from);
        $address->shouldReceive('name')->andReturn('Cliente');

        $mail = Mockery::mock(MessageInterface::class);
        $mail->shouldReceive('uid')->andReturn(42);
        $mail->shouldReceive('from')->andReturn($address);
        $mail->shouldReceive('messageId')->andReturn('<msg-42@example.com>');
        $mail->shouldReceive('subject')->andReturn('Hola');
        $mail->shouldReceive('text')->andReturn('Cuerpo');
        $mail->shouldReceive('html')->andReturn(null);
        $mail->shouldReceive('date')->andReturn(now());
        $mail->shouldReceive('attachments')->andReturn([]);
        $mail->shouldReceive('to')->andReturn([]);
        $mail->shouldReceive('cc')->andReturn([]);
        $mail->shouldReceive('bcc')->andReturn([]);
        $mail->shouldReceive('replyTo')->andReturn(null);
        $mail->shouldReceive('inReplyTo')->andReturn([]);
        $mail->shouldReceive('header')->andReturn(null);

        return $mail;
    }
}

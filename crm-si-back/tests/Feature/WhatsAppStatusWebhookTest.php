<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MarketingConsentStatus;
use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Events\MessageStatusUpdated;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Invoice;
use App\Models\InvoiceEvent;
use App\Models\WhatsAppConfig;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class WhatsAppStatusWebhookTest extends TestCase
{
    use RefreshDatabase;

    private function statusPayload(string $wamid, string $status, array $errors = []): array
    {
        $message = Message::where('external_id', $wamid)->first();
        $phoneNumberId = $message?->conversation?->channel?->whatsappConfig?->phone_number_id ?? 'unknown';

        return [
            'entry' => [[
                'id' => 'WABA_ID',
                'changes' => [[
                    'field' => 'messages',
                    'value' => [
                        'metadata' => ['phone_number_id' => $phoneNumberId],
                        'statuses' => [array_filter([
                            'id' => $wamid,
                            'status' => $status,
                            'errors' => $errors ?: null,
                        ])],
                    ],
                ]],
            ]],
        ];
    }

    private function makeOutboundMessage(string $wamid): Message
    {
        $tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);

        $config = WhatsAppConfig::create([
            'phone_number_id' => 'phone-'.uniqid(),
            'waba_id' => 'WABA_ID',
            'bussines_token' => 'test-token',
        ]);
        $channel = Channel::create([
            'whatsapp_config_id' => $config->id,
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WA Test',
        ]);

        $contact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Contacto Test',
            'source' => 'whatsapp',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
        ]);

        return Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $user->id,
            'content' => '',
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => $wamid,
        ]);
    }

    private function makeInvoice(Message $message): Invoice
    {
        $invoice = Invoice::create([
            'tenant_id' => $message->tenant_id,
            'contact_id' => $message->conversation->contact_id,
            'number' => 'INV-'.uniqid(),
            'concept' => 'Test invoice',
            'amount_cents' => 1000,
            'due_on' => '2026-10-10',
        ]);
        InvoiceEvent::create([
            'tenant_id' => $message->tenant_id,
            'invoice_id' => $invoice->id,
            'type' => 'message_accepted',
            'details' => ['external_id' => 'wamid.INVOICE'],
        ]);

        return $invoice;
    }

    public function test_invoice_status_lookup_is_scoped_to_the_verified_message_tenant(): void
    {
        $message = $this->makeOutboundMessage('wamid.INVOICE');
        $invoice = $this->makeInvoice($message);
        $otherInvoice = $this->makeInvoice($this->makeOutboundMessage('wamid.OTHER'));

        foreach (['delivered', 'read', 'failed'] as $status) {
            $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.INVOICE', $status))->assertOk();
            $this->assertSame($status === 'failed' ? 'failed' : 'delivered', $invoice->refresh()->delivery_status);
            $this->assertNotNull($invoice->next_reminder_at);
            $this->assertSame('pending', $otherInvoice->refresh()->delivery_status);
            $this->assertNull($otherInvoice->delivered_at);
            $this->assertNull($otherInvoice->next_reminder_at);
            $this->assertNull($otherInvoice->delivery_error);
        }
    }

    public function test_invoice_status_requires_the_matching_phone_channel(): void
    {
        $message = $this->makeOutboundMessage('wamid.INVOICE');
        $invoice = $this->makeInvoice($message);
        $otherMessage = $this->makeOutboundMessage('wamid.OTHER');

        foreach (['delivered', 'read', 'failed'] as $status) {
            $payload = $this->statusPayload('wamid.INVOICE', $status);
            foreach ([$otherMessage->conversation->channel->whatsappConfig->phone_number_id, 'unknown', null] as $phoneNumberId) {
                $payload['entry'][0]['changes'][0]['value']['metadata'] = ['phone_number_id' => $phoneNumberId];
                $this->postJson('/api/whatsapp-webhook', $payload)->assertOk();
                $this->assertSame('pending', $invoice->refresh()->delivery_status);
                $this->assertNull($invoice->delivered_at);
                $this->assertNull($invoice->next_reminder_at);
                $this->assertFalse($message->refresh()->isDelivered());
                $this->assertFalse($message->isFailed());
            }
        }
    }

    public function test_failed_status_marks_message_as_failed_with_error(): void
    {
        $message = $this->makeOutboundMessage('wamid.FAIL1');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload(
            'wamid.FAIL1',
            'failed',
            [[
                'code' => 131053,
                'title' => 'Media upload error',
                'message' => 'Media upload error',
                'error_data' => ['details' => 'Failed to download the media from the provided URL.'],
            ]],
        ))->assertOk();

        $message->refresh();
        $this->assertTrue($message->isFailed());
        $this->assertStringContainsString('131053', $message->error_message);
        $this->assertStringContainsString('Failed to download the media', $message->error_message);
    }

    public function test_failed_status_for_closed_window_explains_how_to_reengage(): void
    {
        $message = $this->makeOutboundMessage('wamid.W1');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload(
            'wamid.W1',
            'failed',
            [['code' => 131047, 'title' => 'Re-engagement message']],
        ))->assertOk();

        $message->refresh();
        $this->assertStringContainsString('[131047]', $message->error_message);
        $this->assertStringContainsString('enviá una plantilla', $message->error_message);
    }

    public function test_marketing_opt_out_error_denies_previously_granted_consent(): void
    {
        $message = $this->makeOutboundMessage('wamid.OPTOUT1');
        $contact = $message->conversation->contact;
        $contact->update([
            'marketing_consent_status' => MarketingConsentStatus::Granted,
            'marketing_consent_source' => 'inbound_message',
            'marketing_consent_at' => now()->subMonth(),
        ]);

        $payload = $this->statusPayload('wamid.OPTOUT1', 'failed', [[
            'code' => 131050,
            'title' => 'Unable to deliver the message. This recipient has chosen to stop receiving marketing messages on WhatsApp from your business.',
        ]]);
        $payload['entry'][0]['changes'][0]['value']['statuses'][0]['timestamp'] = '1764000000';

        $this->postJson('/api/whatsapp-webhook', $payload)->assertOk();

        $contact->refresh();
        $this->assertSame(MarketingConsentStatus::Denied, $contact->marketing_consent_status);
        $this->assertSame('meta_131050', $contact->marketing_consent_source);
        $this->assertSame(1764000000, $contact->marketing_consent_at->getTimestamp());
        $this->assertStringContainsString('wamid.OPTOUT1', $contact->marketing_consent_evidence);
    }

    public function test_other_failures_leave_marketing_consent_untouched(): void
    {
        $message = $this->makeOutboundMessage('wamid.OTHERFAIL');
        $contact = $message->conversation->contact;
        $contact->update(['marketing_consent_status' => MarketingConsentStatus::Granted]);

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload(
            'wamid.OTHERFAIL',
            'failed',
            [['code' => 131049, 'title' => 'This message was not delivered to maintain healthy ecosystem engagement.']],
        ))->assertOk();

        $this->assertSame(MarketingConsentStatus::Granted, $contact->refresh()->marketing_consent_status);
    }

    public function test_delivered_status_sets_delivered_at(): void
    {
        $message = $this->makeOutboundMessage('wamid.DELIV1');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.DELIV1', 'delivered'))
            ->assertOk();

        $message->refresh();
        $this->assertTrue($message->isDelivered());
        $this->assertFalse($message->isFailed());
    }

    public function test_read_status_sets_delivered_and_read(): void
    {
        $message = $this->makeOutboundMessage('wamid.READ1');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.READ1', 'read'))
            ->assertOk();

        $message->refresh();
        $this->assertTrue($message->isDelivered());
        $this->assertTrue($message->isRead());
    }

    public function test_played_status_sets_delivered_read_and_played(): void
    {
        $message = $this->makeOutboundMessage('wamid.PLAY1');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.PLAY1', 'played'))
            ->assertOk();

        $message->refresh();
        // No se puede reproducir un audio sin haber abierto el chat, así que
        // `played` implica los dos estados anteriores aunque no hayan llegado.
        $this->assertTrue($message->isDelivered());
        $this->assertTrue($message->isRead());
        $this->assertTrue($message->isPlayed());
    }

    public function test_played_status_is_not_reapplied_on_duplicate_webhook(): void
    {
        Event::fake([MessageStatusUpdated::class]);
        $message = $this->makeOutboundMessage('wamid.PLAY2');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.PLAY2', 'played'))
            ->assertOk();
        Event::assertDispatchedTimes(MessageStatusUpdated::class, 1);

        $playedAt = $message->refresh()->played_at;

        // Meta reenvía statuses duplicados: no debe re-emitir ni pisar el timestamp.
        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.PLAY2', 'played'))
            ->assertOk();

        Event::assertDispatchedTimes(MessageStatusUpdated::class, 1);
        $this->assertEquals($playedAt, $message->refresh()->played_at);
    }

    public function test_read_status_after_delivered_is_skipped_when_already_read(): void
    {
        // Meta documenta que `delivered` puede no llegar nunca cuando el usuario
        // lee con el chat abierto. El estado se deriva, no se asume secuencial.
        $message = $this->makeOutboundMessage('wamid.ORDER1');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.ORDER1', 'read'))
            ->assertOk();

        $message->refresh();
        $readAt = $message->read_at;
        $this->assertTrue($message->isDelivered());

        // Un `delivered` tardío no debe pisar el read_at ya registrado.
        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.ORDER1', 'delivered'))
            ->assertOk();

        $this->assertEquals($readAt, $message->refresh()->read_at);
    }

    public function test_status_change_broadcasts_event_once_and_not_on_duplicates(): void
    {
        Event::fake([MessageStatusUpdated::class]);
        $message = $this->makeOutboundMessage('wamid.BCAST1');

        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.BCAST1', 'delivered'))
            ->assertOk();

        Event::assertDispatchedTimes(MessageStatusUpdated::class, 1);

        // Reenvío del mismo status: ya está delivered, no debe re-emitir.
        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.BCAST1', 'delivered'))
            ->assertOk();

        Event::assertDispatchedTimes(MessageStatusUpdated::class, 1);
    }

    public function test_status_for_unknown_wamid_is_ignored_without_error(): void
    {
        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.UNKNOWN', 'failed', [[
            'code' => 131053,
            'error_data' => ['details' => 'x'],
        ]]))->assertOk();

        $this->assertDatabaseCount('messages', 0);
    }

    public function test_status_pricing_from_meta_is_stored_on_the_message(): void
    {
        $message = $this->makeOutboundMessage('wamid.PRICED');

        $payload = $this->statusPayload('wamid.PRICED', 'delivered');
        $payload['entry'][0]['changes'][0]['value']['statuses'][0]['pricing'] = [
            'billable' => true,
            'pricing_model' => 'PMP',
            'type' => 'regular',
            'category' => 'MARKETING',
        ];
        $this->postJson('/api/whatsapp-webhook', $payload)->assertOk();

        $message->refresh();
        $this->assertTrue($message->pricing_billable);
        $this->assertSame('marketing', $message->pricing_category);
        $this->assertSame('PMP', $message->pricing_model);
        $this->assertSame('regular', $message->pricing_type);
        $this->assertTrue($message->isDelivered());

        // Un estado sin pricing no borra lo guardado.
        $this->postJson('/api/whatsapp-webhook', $this->statusPayload('wamid.PRICED', 'read'))->assertOk();
        $this->assertTrue($message->fresh()->pricing_billable);
    }
}

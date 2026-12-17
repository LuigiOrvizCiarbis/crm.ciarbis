<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

/**
 * Meta no manda webhook cuando el negocio lee un chat en WhatsApp Web o en la
 * app (coexistencia). Responder desde ahí (smb_message_echoes) es la única
 * señal de que lo vio: debe marcar leído lo recibido hasta ese momento.
 */
class WhatsAppNativeAppReadTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private const PHONE_NUMBER_ID = 'PHONE_NATIVE_READ';

    public function test_reply_from_native_app_marks_earlier_inbound_as_read(): void
    {
        $conversation = $this->createConversation();
        $repliedAt = now()->subMinute()->startOfSecond();
        $before = $this->receiveInbound($conversation, $repliedAt->copy()->subMinutes(5));
        $after = $this->receiveInbound($conversation, $repliedAt->copy()->addSeconds(30));
        $conversation->update(['manual_unread' => true]);

        $this->echo($conversation, $repliedAt->timestamp);

        $this->assertTrue($before->fresh()->read_at->equalTo($repliedAt));
        $this->assertNull($after->fresh()->read_at, 'lo que llegó después de la respuesta sigue sin leer');
        $this->assertFalse($conversation->fresh()->manual_unread);
    }

    private function echo(Conversation $conversation, int $timestamp): void
    {
        app(WhatsAppMessageService::class)->processSmbMessageEchoes([
            'value' => [
                'metadata' => ['phone_number_id' => self::PHONE_NUMBER_ID],
                'message_echoes' => [[
                    'id' => 'wamid.ECHO_'.uniqid(),
                    'to' => $conversation->contact->phone,
                    'timestamp' => (string) $timestamp,
                    'type' => 'text',
                    'text' => ['body' => 'Respuesta desde WhatsApp Web'],
                ]],
            ],
        ]);
    }

    private function createConversation(): Conversation
    {
        $tenant = Tenant::create(['name' => 'Acme']);
        $owner = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);

        $config = new WhatsAppConfig([
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'waba_id' => 'WABA_NATIVE_READ',
            'display_phone_number' => '+54 11 7777-7777',
        ]);
        $config->setEncryptedToken('TOKEN');
        $config->save();

        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'name' => 'WhatsApp',
            'type' => ChannelType::WHATSAPP,
            'status' => 'active',
            'whatsapp_config_id' => $config->id,
        ]);

        $contact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Jane Doe',
            'phone' => '+5491111111111',
            'source' => 'whatsapp',
        ]);

        return Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);
    }
}

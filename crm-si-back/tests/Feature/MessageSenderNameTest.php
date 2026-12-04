<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Events\MessageSent;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Varios agentes responden en el mismo canal: cada mensaje saliente humano
 * lleva `sender.name` para que la burbuja (y la cita) digan quién lo escribió.
 */
class MessageSenderNameTest extends TestCase
{
    use RefreshDatabase;

    public function test_show_attaches_agent_name_to_user_messages_in_direct_conversations(): void
    {
        [$owner, $conversation] = $this->context();
        $agent = $this->agent($conversation->tenant_id);

        $inbound = $this->message($conversation, SenderType::CONTACT, $conversation->contact_id, MessageDirection::INBOUND);
        $outbound = $this->message($conversation, SenderType::USER, $agent->id, MessageDirection::OUTBOUND);

        Sanctum::actingAs($owner);
        $messages = $this->getJson("/api/conversations/{$conversation->id}")->assertOk()->json('data.messages');

        $byId = collect($messages)->keyBy('id');
        $this->assertSame('Agente B', $byId[$outbound->id]['sender']['name']);
        $this->assertArrayNotHasKey('sender', $byId[$inbound->id]);
    }

    public function test_fetch_messages_attaches_agent_name_and_quoted_agent_name(): void
    {
        [$owner, $conversation] = $this->context();
        $agent = $this->agent($conversation->tenant_id);

        $quoted = $this->message($conversation, SenderType::USER, $agent->id, MessageDirection::OUTBOUND);
        $reply = $this->message($conversation, SenderType::USER, $owner->id, MessageDirection::OUTBOUND, [
            'reply_to_message_id' => $quoted->id,
        ]);

        Sanctum::actingAs($owner);
        $messages = $this->getJson("/api/conversations/{$conversation->id}/messages")->assertOk()->json('data');

        $row = collect($messages)->firstWhere('id', $reply->id);
        $this->assertSame($owner->name, $row['sender']['name']);
        $this->assertSame('Agente B', $row['reply_to']['sender']['name']);
    }

    public function test_agent_name_resolves_when_agent_has_another_active_workspace(): void
    {
        [$owner, $conversation] = $this->context();
        $otherTenant = $this->createTenantWithRoles('Otro '.uniqid());
        $agent = $this->agent($otherTenant->id);

        $outbound = $this->message($conversation, SenderType::USER, $agent->id, MessageDirection::OUTBOUND);

        Sanctum::actingAs($owner);
        $messages = $this->getJson("/api/conversations/{$conversation->id}")->assertOk()->json('data.messages');

        $this->assertSame('Agente B', collect($messages)->firstWhere('id', $outbound->id)['sender']['name']);
    }

    public function test_message_sent_broadcast_includes_agent_name(): void
    {
        [, $conversation] = $this->context();
        $agent = $this->agent($conversation->tenant_id);

        $message = $this->message($conversation, SenderType::USER, $agent->id, MessageDirection::OUTBOUND);

        $this->assertSame('Agente B', (new MessageSent($message))->broadcastWith()['sender']['name']);
    }

    public function test_native_app_origin_is_exposed_in_messages_quotes_and_broadcast(): void
    {
        [$owner, $conversation] = $this->context();

        $fromApp = $this->message($conversation, SenderType::USER, $owner->id, MessageDirection::OUTBOUND, [
            'sent_from_native_app' => true,
        ]);
        $reply = $this->message($conversation, SenderType::USER, $owner->id, MessageDirection::OUTBOUND, [
            'reply_to_message_id' => $fromApp->id,
        ]);

        Sanctum::actingAs($owner);
        $messages = collect($this->getJson("/api/conversations/{$conversation->id}/messages")->assertOk()->json('data'))->keyBy('id');

        $this->assertTrue($messages[$fromApp->id]['sent_from_native_app']);
        $this->assertFalse($messages[$reply->id]['sent_from_native_app']);
        $this->assertTrue($messages[$reply->id]['reply_to']['sent_from_native_app']);

        $reply->loadReplyPreview();
        $this->assertTrue((new MessageSent($reply))->broadcastWith()['reply_to']['sent_from_native_app']);
    }

    private function agent(int $tenantId): User
    {
        return User::factory()->create(['tenant_id' => $tenantId, 'name' => 'Agente B', 'role' => UserRole::ADMIN]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function message(Conversation $conversation, SenderType $type, int $senderId, MessageDirection $direction, array $attributes = []): Message
    {
        return Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => $type,
            'sender_id' => $senderId,
            'content' => 'Hola',
            'message_type' => MessageType::Text,
            'direction' => $direction,
            ...$attributes,
        ]);
    }

    /** @return array{0: User, 1: Conversation} */
    private function context(): array
    {
        $tenant = $this->createTenantWithRoles('Acme '.uniqid());
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);
        $user->assignRole('Owner');

        $config = WhatsAppConfig::create([
            'phone_number_id' => 'phone-'.uniqid(),
            'display_phone_number' => '+54 9 11 0000-0000',
            'waba_id' => 'waba-test',
            'bussines_token' => Crypt::encryptString('test-token'),
        ]);

        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp',
            'status' => 'active',
            'whatsapp_config_id' => $config->id,
        ]);

        $contact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Cliente directo',
            'phone' => '5491100000002',
            'source' => 'whatsapp',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'kind' => 'direct',
            'status' => 'open',
        ]);

        return [$user, $conversation];
    }
}

<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Services\WhatsAppMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsMessengerConversation;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

/**
 * Bloqueo de contactos: en el CRM descarta lo entrante y frena lo saliente;
 * en WhatsApp además bloquea en Meta cuando la ventana de 24 h lo permite.
 */
class ContactBlockTest extends TestCase
{
    use BuildsMessengerConversation;
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private const PHONE_NUMBER_ID = 'PHONE_BLOCK';

    private User $user;

    private Contact $contact;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        $tenant = $this->seedTenantWithRoles();
        $this->user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->user->assignRole('Owner');

        $config = WhatsAppConfig::create([
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'waba_id' => 'WABA_BLOCK',
            'bussines_token' => Crypt::encryptString('token'),
        ]);
        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $this->user->id,
            'whatsapp_config_id' => $config->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp',
            'status' => 'active',
        ]);
        $this->contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Spammer', 'phone' => '5491111111111', 'source' => 'whatsapp']);
        $this->conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $this->contact->id,
            'status' => 'open',
        ]);

        Sanctum::actingAs($this->user);
    }

    public function test_blocking_inside_the_window_also_blocks_in_whatsapp(): void
    {
        Http::fake(['https://graph.facebook.com/*/block_users' => Http::response([
            'messaging_product' => 'whatsapp',
            'block_users' => ['added_users' => [['input' => '541111111111', 'wa_id' => '5491111111111']]],
        ])]);
        $this->receiveInbound($this->conversation);

        $response = $this->postJson("/api/contacts/{$this->contact->id}/block");

        $response->assertOk()->assertJsonPath('warnings', []);
        $this->assertNotNull($response->json('data.blocked_at'));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_ends_with($request->url(), '/'.self::PHONE_NUMBER_ID.'/block_users')
            && $request['block_users'] === [['user' => '541111111111']]);
        $this->assertSame([['phone_number_id' => self::PHONE_NUMBER_ID, 'user' => '541111111111']], $this->contact->fresh()->whatsapp_blocks);
    }

    public function test_outside_the_window_it_is_blocked_only_in_the_crm(): void
    {
        Http::fake();
        $this->receiveInbound($this->conversation, now()->subHours(30));

        $response = $this->postJson("/api/contacts/{$this->contact->id}/block");

        $response->assertOk();
        $this->assertStringContainsString('últimas 24 h', $response->json('warnings.0'));
        $this->assertTrue($this->contact->fresh()->isBlocked());
        Http::assertNothingSent();
    }

    public function test_meta_rejection_is_reported_and_the_crm_block_still_applies(): void
    {
        Http::fake(['https://graph.facebook.com/*/block_users' => Http::response([
            'block_users' => ['failed_users' => [['input' => '541111111111', 'errors' => [['code' => 131047, 'error_data' => ['details' => 'User has not messaged in the last 24 hours']]]]]],
            'error' => ['message' => '(#139100) Failed to block/unblock users', 'code' => 139100],
        ], 400)]);
        $this->receiveInbound($this->conversation);

        $response = $this->postJson("/api/contacts/{$this->contact->id}/block");

        $response->assertOk();
        $this->assertStringContainsString('User has not messaged in the last 24 hours', $response->json('warnings.0'));
        $this->assertTrue($this->contact->fresh()->isBlocked());
        $this->assertNull($this->contact->fresh()->whatsapp_blocks);
    }

    public function test_inbound_messages_from_a_blocked_contact_are_discarded(): void
    {
        $this->contact->forceFill(['blocked_at' => now()])->save();

        $result = app(WhatsAppMessageService::class)->processIncomingMessage(['value' => [
            'metadata' => ['phone_number_id' => self::PHONE_NUMBER_ID],
            'contacts' => [['profile' => ['name' => 'Spammer'], 'wa_id' => '5491111111111']],
            'messages' => [[
                'id' => 'wamid.BLOCKED',
                'from' => '5491111111111',
                'timestamp' => (string) now()->timestamp,
                'type' => 'text',
                'text' => ['body' => 'hola?'],
            ]],
        ]]);

        $this->assertNull($result);
        $this->assertFalse(Message::where('external_id', 'wamid.BLOCKED')->exists());
    }

    public function test_sending_to_a_blocked_contact_is_rejected_before_calling_meta(): void
    {
        Http::fake();
        $this->receiveInbound($this->conversation);
        $this->contact->forceFill(['blocked_at' => now()])->save();

        $response = $this->postJson('/api/messages', [
            'conversation_id' => $this->conversation->id,
            'type' => 'text',
            'content' => 'Hola',
        ]);

        $response->assertStatus(422)->assertJsonPath('message', 'El contacto está bloqueado.');
        Http::assertNothingSent();
    }

    /** El desbloqueo sale de lo guardado al bloquear: el teléfono y la conversación pueden haber cambiado. */
    public function test_unblocking_uses_the_number_blocked_even_if_phone_and_conversation_changed(): void
    {
        Http::fake(['https://graph.facebook.com/*/block_users' => Http::response([
            'block_users' => ['removed_users' => [['input' => '541111111111', 'wa_id' => '5491111111111']]],
        ])]);
        $this->contact->forceFill(['blocked_at' => now(), 'whatsapp_blocks' => [['phone_number_id' => self::PHONE_NUMBER_ID, 'user' => '541111111111']], 'phone' => null])->save();
        $this->conversation->forceDelete();

        $response = $this->deleteJson("/api/contacts/{$this->contact->id}/block");

        $response->assertOk()->assertJsonPath('data.blocked_at', null)->assertJsonPath('warnings', []);
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE'
            && str_ends_with($request->url(), '/'.self::PHONE_NUMBER_ID.'/block_users')
            && $request['block_users'] === [['user' => '541111111111']]);
        $this->assertNull($this->contact->fresh()->whatsapp_blocks);
    }

    /** Si Meta no lo levanta sigue bloqueado: así el mismo botón sirve para reintentar. */
    public function test_when_meta_rejects_the_unblock_the_contact_stays_blocked(): void
    {
        Http::fake(['https://graph.facebook.com/*/block_users' => Http::response([
            'block_users' => ['failed_users' => [['input' => '541111111111', 'errors' => [['error_data' => ['details' => 'Internal error']]]]]],
        ], 400)]);
        $blocks = [['phone_number_id' => self::PHONE_NUMBER_ID, 'user' => '541111111111']];
        $this->contact->forceFill(['blocked_at' => now(), 'whatsapp_blocks' => $blocks])->save();

        $response = $this->deleteJson("/api/contacts/{$this->contact->id}/block");

        $response->assertOk();
        $this->assertNotNull($response->json('data.blocked_at'));
        $this->assertStringContainsString('Internal error', $response->json('warnings.0'));
        $this->assertStringContainsString('sigue bloqueado', $response->json('warnings.1'));
        $this->assertSame($blocks, $this->contact->fresh()->whatsapp_blocks);
    }

    /** Sin el número del negocio no hay cómo reintentar: se desbloquea en el CRM y el pendiente queda guardado. */
    public function test_a_block_on_a_disconnected_number_is_kept_but_does_not_hold_the_contact(): void
    {
        Http::fake();
        $blocks = [['phone_number_id' => 'PHONE_GONE', 'user' => '541111111111']];
        $this->contact->forceFill(['blocked_at' => now(), 'whatsapp_blocks' => $blocks])->save();

        $response = $this->deleteJson("/api/contacts/{$this->contact->id}/block");

        $response->assertOk()->assertJsonPath('data.blocked_at', null);
        $this->assertStringContainsString('ya no está conectado', $response->json('warnings.0'));
        $this->assertSame($blocks, $this->contact->fresh()->whatsapp_blocks);
        Http::assertNothingSent();
    }

    public function test_users_without_contacts_update_cannot_block(): void
    {
        Sanctum::actingAs(User::factory()->create(['tenant_id' => $this->contact->tenant_id]));

        $this->postJson("/api/contacts/{$this->contact->id}/block")->assertForbidden();
        $this->deleteJson("/api/contacts/{$this->contact->id}/block")->assertForbidden();
        $this->assertFalse($this->contact->fresh()->isBlocked());
    }

    public function test_a_contact_of_another_tenant_is_not_found(): void
    {
        $other = Contact::create(['tenant_id' => Tenant::create(['name' => 'Otro'])->id, 'name' => 'Ajeno', 'phone' => '5492222222222', 'source' => 'whatsapp']);

        $this->postJson("/api/contacts/{$other->id}/block")->assertNotFound();
        $this->assertFalse($other->fresh()->isBlocked());
    }

    /** Un número viejo que no se pudo desbloquear no se pierde si se bloquea de nuevo con otro teléfono. */
    public function test_blocking_again_with_a_new_phone_keeps_the_pending_old_number(): void
    {
        Http::fake(['https://graph.facebook.com/*/block_users' => Http::response(['block_users' => ['added_users' => [['input' => '541122222222']]]])]);
        $old = ['phone_number_id' => self::PHONE_NUMBER_ID, 'user' => '541111111111'];
        $this->contact->forceFill(['whatsapp_blocks' => [$old], 'phone' => '5491122222222'])->save();
        $this->receiveInbound($this->conversation);

        $this->postJson("/api/contacts/{$this->contact->id}/block")->assertOk();

        $this->assertSame([$old, ['phone_number_id' => self::PHONE_NUMBER_ID, 'user' => '541122222222']], $this->contact->fresh()->whatsapp_blocks);
    }

    public function test_conversation_payload_exposes_the_block(): void
    {
        $this->contact->forceFill(['blocked_at' => now()])->save();

        $this->getJson("/api/conversations/{$this->conversation->id}")
            ->assertOk()
            ->assertJson(fn ($json) => $json->whereType('data.contact.blocked_at', 'string')->etc());
    }
}

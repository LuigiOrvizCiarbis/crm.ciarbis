<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactPriority;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ConversationReplyState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Pestañas Prioritarios y Demorados + prioridades del cliente por tenant.
 */
class ConversationPriorityDelayedViewsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Channel $channel;

    private Carbon $t0;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Http::preventStrayRequests();

        $this->t0 = Carbon::parse('2026-12-17 10:00:00');
        Carbon::setTestNow($this->t0);

        $this->tenant = $this->createTenantWithRoles();
        $this->admin = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::ADMIN]);
        $this->admin->assignRole('Admin');
        $this->channel = $this->channelFor($this->tenant, $this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- Prioritarios

    public function test_inbound_from_a_flagged_priority_enters_prioritarios(): void
    {
        $vip = $this->conversationFor('VIP');
        $urgent = $this->conversationFor('urgente');
        $this->inbound($vip);
        $this->inbound($urgent);

        $this->assertSame([$vip->id, $urgent->id], $this->ids('priority'));
    }

    public function test_baja_media_alta_or_no_priority_never_enter_prioritarios(): void
    {
        foreach (['baja', 'media', 'alta', null] as $priority) {
            $this->inbound($this->conversationFor($priority));
        }

        $this->assertSame([], $this->ids('priority'));
        $this->assertCount(4, $this->ids('inbox'));
    }

    public function test_flagged_chat_without_pending_inbound_is_not_in_prioritarios(): void
    {
        $vip = $this->conversationFor('Oro');
        $this->outbound($vip);
        $this->travelSeconds(61);

        $this->assertSame([], $this->ids('priority'));
    }

    public function test_stays_59_seconds_after_the_reply_and_leaves_at_61(): void
    {
        $vip = $this->conversationFor('VIP');
        $this->inbound($vip);
        $this->travelSeconds(30);
        $this->outbound($vip);

        $this->travelSeconds(59);
        $this->assertSame([$vip->id], $this->ids('priority'));

        $this->travelSeconds(2);
        $this->assertSame([], $this->ids('priority'));
        // Es un filtro: sigue en la bandeja.
        $this->assertSame([$vip->id], $this->ids('inbox'));
    }

    public function test_client_writing_within_the_grace_minute_keeps_it_waiting(): void
    {
        $vip = $this->conversationFor('VIP');
        $this->inbound($vip);
        $this->outbound($vip);
        $this->travelSeconds(30);
        $this->inbound($vip);

        $this->travelSeconds(60);
        $this->assertSame([$vip->id], $this->ids('priority'));
        $this->assertNotNull($vip->fresh()->awaiting_reply_since);
    }

    // ---------------------------------------------------------------- Demorados

    public function test_demorados_counts_from_the_first_unanswered_inbound(): void
    {
        $chat = $this->conversationFor(null);
        $this->inbound($chat);
        $this->travelSeconds(5 * 60);
        $this->inbound($chat);

        $this->travelSeconds(2 * 60 + 59);
        $this->assertSame([], $this->ids('delayed'));

        $this->travelSeconds(1); // 8 min desde el primero (3 desde el último)
        $this->assertSame([$chat->id], $this->ids('delayed'));
        $this->assertTrue($chat->fresh()->awaiting_reply_since->equalTo($this->t0));
    }

    public function test_demorados_minutes_are_configurable_per_tenant(): void
    {
        Sanctum::actingAs($this->admin);
        $this->putJson('/api/chat-settings/delay', ['delay_minutes' => 3])
            ->assertOk()->assertJsonPath('data.delay_minutes', 3);

        $chat = $this->conversationFor(null);
        $this->inbound($chat);

        $this->travelSeconds(2 * 60 + 59);
        $this->assertSame([], $this->ids('delayed'));
        $this->travelSeconds(1);
        $this->assertSame([$chat->id], $this->ids('delayed'));

        $this->getJson('/api/contact-priorities')->assertOk()->assertJsonPath('meta.delay_minutes', 3);
    }

    public function test_grace_minute_applies_only_when_the_chat_was_delayed(): void
    {
        $delayed = $this->conversationFor(null);
        $quick = $this->conversationFor(null);
        $this->inbound($delayed);
        $this->inbound($quick);

        $this->travelSeconds(2 * 60);
        $this->outbound($quick); // esperó 2 min: no estaba demorado

        $this->travelSeconds(8 * 60);
        $this->outbound($delayed); // esperó 10 min

        $this->travelSeconds(59);
        $this->assertSame([$delayed->id], $this->ids('delayed'));

        $this->travelSeconds(2);
        $this->assertSame([], $this->ids('delayed'));
    }

    public function test_both_tabs_are_empty_once_everything_is_answered(): void
    {
        $vip = $this->conversationFor('VIP');
        $plain = $this->conversationFor('media');
        $this->inbound($vip);
        $this->inbound($plain);
        $this->travelSeconds(20 * 60);

        $this->assertSame([$vip->id], $this->ids('priority'));
        $this->assertSame([$vip->id, $plain->id], $this->ids('delayed'));

        $this->outbound($vip);
        $this->outbound($plain);
        $this->travelSeconds(61);

        $this->assertSame([], $this->ids('priority'));
        $this->assertSame([], $this->ids('delayed'));
        $counts = $this->counts();
        $this->assertSame(0, $counts['priority']);
        $this->assertSame(0, $counts['delayed']);
    }

    public function test_archived_chats_never_show_in_the_new_tabs(): void
    {
        $vip = $this->conversationFor('VIP');
        $this->inbound($vip);
        $this->travelSeconds(30 * 60);
        $vip->update(['archived_at' => now()]);

        $this->assertSame([], $this->ids('priority'));
        $this->assertSame([], $this->ids('delayed'));
        $this->assertSame([$vip->id], $this->ids('archived'));
    }

    public function test_counts_match_the_lists(): void
    {
        $vip = $this->conversationFor('VIP');
        $urgent = $this->conversationFor('urgente');
        $plain = $this->conversationFor(null);
        $answered = $this->conversationFor('Oro');
        $this->inbound($vip);
        $this->inbound($plain);
        $this->inbound($answered);
        $this->outbound($answered);
        $this->travelSeconds(9 * 60);
        $this->inbound($urgent);

        $counts = $this->counts();
        $this->assertSame(count($this->ids('priority')), $counts['priority']);
        $this->assertSame(count($this->ids('delayed')), $counts['delayed']);
        $this->assertSame(2, $counts['priority']);
        $this->assertSame(2, $counts['delayed']);
        $this->assertSame(4, $counts['inbox']);
    }

    // ---------------------------------------------------------------- Qué cuenta

    public function test_failed_deleted_and_mail_child_messages_do_not_count(): void
    {
        $chat = $this->conversationFor('VIP');
        $this->inbound($chat);

        $failed = $this->outbound($chat);
        $failed->markAsFailed('ventana cerrada');
        $this->assertNotNull($chat->fresh()->awaiting_reply_since);

        $parent = $this->outbound($chat);
        $this->assertNull($chat->fresh()->awaiting_reply_since);
        $this->travelSeconds(61);

        // Un hijo de mail entrante no reabre la espera.
        $this->message($chat, MessageDirection::INBOUND, SenderType::CONTACT, ['mail_parent_message_id' => $parent->id]);
        $this->assertNull($chat->fresh()->awaiting_reply_since);

        // Un entrante borrado tampoco.
        $deleted = $this->inbound($chat);
        $this->assertNotNull($chat->fresh()->awaiting_reply_since);
        $deleted->delete();
        $this->assertNull($chat->fresh()->awaiting_reply_since);
    }

    public function test_ai_or_system_outbound_counts_as_a_reply(): void
    {
        $chat = $this->conversationFor('VIP');
        $this->inbound($chat);
        $this->message($chat, MessageDirection::OUTBOUND, SenderType::SYSTEM);

        $fresh = $chat->fresh();
        $this->assertNull($fresh->awaiting_reply_since);
        $this->assertNotNull($fresh->last_replied_at);
    }

    public function test_bulk_recompute_matches_the_per_message_state(): void
    {
        $a = $this->conversationFor('VIP');
        $this->inbound($a);
        $this->travelSeconds(9 * 60);
        $this->outbound($a);
        $this->travelSeconds(10);
        $this->inbound($a);

        $expected = $a->fresh()->only(['awaiting_reply_since', 'last_replied_at', 'last_reply_wait_started_at']);
        DB::table('conversations')->update(['awaiting_reply_since' => null, 'last_replied_at' => null, 'last_reply_wait_started_at' => null]);

        app(ConversationReplyState::class)->recomputeAll();

        $this->assertEquals($expected, $a->fresh()->only(['awaiting_reply_since', 'last_replied_at', 'last_reply_wait_started_at']));
        $this->assertTrue($expected['last_reply_wait_started_at']->equalTo($this->t0));
    }

    // ---------------------------------------------------------------- Prioridades

    public function test_tenant_gets_default_priorities(): void
    {
        Sanctum::actingAs($this->admin);

        $data = $this->getJson('/api/contact-priorities')->assertOk()->json('data');

        $this->assertSame(['Baja', 'Media', 'Alta', 'Urgente', 'Bronce', 'Plata', 'Oro', 'Diamante', 'VIP'], array_column($data, 'name'));
        $flags = array_column($data, 'goes_to_priority', 'name');
        $this->assertSame([false, false, false, true, true, true, true, true, true], array_values($flags));
        $this->assertSame([true, true, true, true, false, false, false, false, false], array_column($data, 'is_system'));
    }

    public function test_defaults_are_created_lazily_for_tenants_without_them(): void
    {
        DB::table('contact_priorities')->where('tenant_id', $this->tenant->id)->delete();
        Sanctum::actingAs($this->admin);

        $this->assertCount(9, $this->getJson('/api/contact-priorities')->assertOk()->json('data'));
    }

    public function test_system_priorities_cannot_be_renamed_deleted_or_toggled(): void
    {
        Sanctum::actingAs($this->admin);
        $urgent = $this->priority('urgente');
        $baja = $this->priority('baja');

        $this->putJson("/api/contact-priorities/{$urgent->id}", ['name' => 'Urgentísimo'])->assertStatus(422);
        $this->putJson("/api/contact-priorities/{$urgent->id}", ['goes_to_priority' => false])->assertStatus(422);
        $this->putJson("/api/contact-priorities/{$baja->id}", ['goes_to_priority' => true])->assertStatus(422);
        $this->deleteJson("/api/contact-priorities/{$baja->id}")->assertStatus(422);

        // Color y orden sí se pueden cambiar.
        $this->putJson("/api/contact-priorities/{$baja->id}", ['color' => '#123456'])->assertOk()->assertJsonPath('data.color', '#123456');

        $this->assertSame('Urgente', $urgent->fresh()->name);
        $this->assertTrue($urgent->fresh()->goes_to_priority);
        $this->assertFalse($baja->fresh()->goes_to_priority);
    }

    public function test_custom_priorities_can_be_created_renamed_toggled_and_deleted(): void
    {
        Sanctum::actingAs($this->admin);

        $created = $this->postJson('/api/contact-priorities', ['name' => 'Platino', 'color' => '#e5e4e2'])
            ->assertCreated()->json('data');
        $this->assertTrue($created['goes_to_priority']);
        $this->assertFalse($created['is_system']);

        $this->postJson('/api/contact-priorities', ['name' => 'vip'])->assertStatus(422);

        $this->putJson("/api/contact-priorities/{$created['id']}", ['name' => 'Platino+', 'goes_to_priority' => false])
            ->assertOk()->assertJsonPath('data.name', 'Platino+')->assertJsonPath('data.goes_to_priority', false);

        $contact = Contact::create(['tenant_id' => $this->tenant->id, 'name' => 'Ana', 'source' => 'whatsapp']);
        $this->putJson("/api/contacts/{$contact->id}/priority", ['priority_id' => $created['id']])->assertOk();

        $this->deleteJson("/api/contact-priorities/{$created['id']}")->assertNoContent();
        $this->assertNull($contact->fresh()->priority_id);
    }

    public function test_only_managers_can_manage_priorities(): void
    {
        $member = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::EMPLOYEE]);
        $member->assignRole('Member');
        Sanctum::actingAs($member);

        $this->getJson('/api/contact-priorities')->assertOk();
        $this->postJson('/api/contact-priorities', ['name' => 'Nueva'])->assertForbidden();
        $this->putJson('/api/contact-priorities/'.$this->priority('VIP')->id, ['name' => 'X'])->assertForbidden();
        $this->deleteJson('/api/contact-priorities/'.$this->priority('VIP')->id)->assertForbidden();
        $this->putJson('/api/chat-settings/delay', ['delay_minutes' => 5])->assertForbidden();
    }

    public function test_setting_a_contact_priority_applies_to_all_its_chats(): void
    {
        $contact = Contact::create(['tenant_id' => $this->tenant->id, 'name' => 'Multi', 'source' => 'whatsapp']);
        $other = $this->channelFor($this->tenant, $this->admin, ChannelType::INSTAGRAM);
        $wa = $this->conversation($contact, $this->channel);
        $ig = $this->conversation($contact, $other);
        $this->inbound($wa);
        $this->inbound($ig);
        $this->assertSame([], $this->ids('priority'));

        Sanctum::actingAs($this->admin);
        $this->putJson("/api/contacts/{$contact->id}/priority", ['priority_id' => $this->priority('VIP')->id])
            ->assertOk()->assertJsonPath('data.priority.name', 'VIP');

        $this->assertSame([$wa->id, $ig->id], $this->ids('priority'));
        $row = collect($this->getJson('/api/conversations?view=priority')->json('data'))->firstWhere('id', $wa->id);
        $this->assertSame('VIP', $row['contact']['priority']['name']);
        $this->assertSame('VIP', $this->getJson("/api/conversations/{$wa->id}")->json('data.contact.priority.name'));

        $this->putJson("/api/contacts/{$contact->id}/priority", ['priority_id' => null])->assertOk();
        $this->assertSame([], $this->ids('priority'));
    }

    public function test_tenant_isolation(): void
    {
        $otherTenant = $this->createTenantWithRoles('Otro');
        $otherAdmin = User::factory()->create(['tenant_id' => $otherTenant->id, 'role' => UserRole::ADMIN]);
        $otherAdmin->assignRole('Admin');
        $otherChannel = $this->channelFor($otherTenant, $otherAdmin);
        $foreignPriority = ContactPriority::withoutGlobalScopes()->where('tenant_id', $otherTenant->id)->where('name', 'VIP')->first();
        $foreignContact = Contact::withoutGlobalScopes()->create(['tenant_id' => $otherTenant->id, 'name' => 'Ajeno', 'source' => 'whatsapp', 'priority_id' => null]);
        DB::table('contacts')->where('id', $foreignContact->id)->update(['priority_id' => $foreignPriority->id]);
        $foreignChat = $this->conversation($foreignContact, $otherChannel);
        $this->inbound($foreignChat);
        $this->travelSeconds(20 * 60);

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);
        $mine = $this->conversationFor(null);
        Sanctum::actingAs($this->admin);

        $this->assertSame([], $this->ids('priority'));
        $this->assertSame([], $this->ids('delayed'));
        $this->assertNotContains('Ajeno', array_column($this->getJson('/api/contact-priorities')->json('data'), 'name'));

        $this->putJson("/api/contact-priorities/{$foreignPriority->id}", ['name' => 'Hackeado'])->assertNotFound();
        $this->deleteJson("/api/contact-priorities/{$foreignPriority->id}")->assertNotFound();
        $this->putJson("/api/contacts/{$mine->contact_id}/priority", ['priority_id' => $foreignPriority->id])->assertStatus(422);
        $this->putJson("/api/contacts/{$foreignContact->id}/priority", ['priority_id' => null])->assertNotFound();

        $this->assertSame('VIP', $foreignPriority->fresh()->name);
        $this->assertSame($foreignPriority->id, $foreignContact->fresh()->priority_id);
    }

    // ---------------------------------------------------------------- helpers

    private function channelFor(Tenant $tenant, User $owner, ChannelType $type = ChannelType::WHATSAPP): Channel
    {
        return Channel::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'type' => $type,
            'name' => $type->value,
            'status' => 'active',
        ]);
    }

    private function priority(string $nameOrKey): ContactPriority
    {
        return ContactPriority::withoutGlobalScopes()
            ->where('tenant_id', $this->tenant->id)
            ->where(fn ($q) => $q->where('system_key', $nameOrKey)->orWhere('name', $nameOrKey))
            ->firstOrFail();
    }

    private function conversationFor(?string $priority): Conversation
    {
        $contact = Contact::create(['tenant_id' => $this->tenant->id, 'name' => 'Cliente '.($priority ?? 'sin'), 'source' => 'whatsapp']);
        if ($priority !== null) {
            $contact->forceFill(['priority_id' => $this->priority($priority)->id])->save();
        }

        return $this->conversation($contact, $this->channel);
    }

    private function conversation(Contact $contact, Channel $channel): Conversation
    {
        return Conversation::withoutGlobalScopes()->create([
            'tenant_id' => $contact->tenant_id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            'last_message_at' => now(),
        ]);
    }

    private function inbound(Conversation $conversation): Message
    {
        return $this->message($conversation, MessageDirection::INBOUND, SenderType::CONTACT);
    }

    private function outbound(Conversation $conversation): Message
    {
        return $this->message($conversation, MessageDirection::OUTBOUND, SenderType::USER, ['sender_id' => $this->admin->id]);
    }

    /** @param  array<string, mixed>  $extra */
    private function message(Conversation $conversation, MessageDirection $direction, SenderType $sender, array $extra = []): Message
    {
        return Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'direction' => $direction,
            'sender_type' => $sender,
            'content' => 'hola',
            'message_type' => MessageType::Text,
            ...$extra,
        ]);
    }

    private function travelSeconds(int $seconds): void
    {
        Carbon::setTestNow(now()->addSeconds($seconds));
    }

    /** @return list<int> */
    private function ids(string $view): array
    {
        Sanctum::actingAs($this->admin);

        return collect($this->getJson("/api/conversations?view={$view}&per_page=100")->assertOk()->json('data'))
            ->pluck('id')->sort()->values()->all();
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        Sanctum::actingAs($this->admin);

        return $this->getJson('/api/conversations/counts')->assertOk()->json('data.views');
    }
}

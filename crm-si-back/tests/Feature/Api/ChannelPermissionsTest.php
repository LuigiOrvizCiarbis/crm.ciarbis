<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Events\ChannelAccessChanged;
use App\Events\TenantMessageReceived;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\HumanHandoffService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsNotificationWorkspace;
use Tests\TestCase;

class ChannelPermissionsTest extends TestCase
{
    use BuildsNotificationWorkspace;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $admin;

    private User $seller;

    private Channel $sales;

    private Channel $support;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createWorkspace();
        $this->owner = $this->addMember($this->tenant);
        $this->admin = $this->addMember($this->tenant, 'Admin');
        $this->seller = $this->addMember($this->tenant, 'Member');
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);

        // Los conecta el owner, como pasa en la práctica.
        $this->sales = $this->channel('Ventas');
        $this->support = $this->channel('Soporte');
    }

    public function test_new_channel_defaults_to_the_account_owner_and_its_connector_sees_it(): void
    {
        $channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->seller->id,
            'type' => ChannelType::INSTAGRAM,
            'name' => 'IG del vendedor',
            'status' => 'active',
        ]);

        $this->assertSame($this->owner->id, $channel->responsible_user_id);
        $this->assertTrue($channel->users()->whereKey($this->seller->id)->exists());
    }

    public function test_grid_lists_members_and_connected_channels(): void
    {
        $this->sales->users()->attach($this->seller->id);
        Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Viejo',
            'status' => 'disconnected',
        ]);
        Sanctum::actingAs($this->owner);

        $response = $this->getJson('/api/channel-permissions')->assertOk();

        $users = collect($response->json('users'))->keyBy('id');
        $this->assertTrue($users[$this->owner->id]['sees_all']);
        $this->assertTrue($users[$this->admin->id]['sees_all']);
        $this->assertFalse($users[$this->seller->id]['sees_all']);

        $channels = collect($response->json('channels'))->keyBy('id');
        $this->assertSame([$this->sales->id, $this->support->id], $channels->keys()->sort()->values()->all());
        $this->assertContains($this->seller->id, $channels[$this->sales->id]['user_ids']);
        $this->assertNotContains($this->seller->id, $channels[$this->support->id]['user_ids']);
        $this->assertSame($this->owner->id, $channels[$this->sales->id]['responsible_user_id']);
    }

    public function test_members_without_the_permission_cannot_manage_the_grid(): void
    {
        Sanctum::actingAs($this->seller);

        $this->getJson('/api/channel-permissions')->assertForbidden();
        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->sales->id, 'user_ids' => [$this->seller->id], 'responsible_user_id' => $this->seller->id],
        ]])->assertForbidden();
    }

    public function test_seller_only_sees_chats_counters_and_channels_of_ticked_channels(): void
    {
        $this->sales->users()->attach($this->seller->id);
        $inSales = $this->conversation($this->sales, '+5491100000001');
        $inSupport = $this->conversation($this->support, '+5491100000002');
        // Asignado de antes en un canal que no tiene tildado: tampoco lo ve.
        $inSupport->update(['assigned_to' => $this->seller->id, 'manual_unread' => true]);
        $inSales->update(['manual_unread' => true]);
        Sanctum::actingAs($this->seller);

        $ids = collect($this->getJson('/api/conversations')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$inSales->id], $ids->all());
        $this->getJson("/api/conversations/{$inSupport->id}")->assertForbidden();

        $channelIds = collect($this->getJson('/api/channels')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$this->sales->id], $channelIds->all());

        $this->assertSame([$this->sales->id => 1], $this->getJson('/api/conversations/counts')->assertOk()->json('data.channels'));
    }

    public function test_owner_and_admin_see_every_channel(): void
    {
        $this->conversation($this->sales, '+5491100000001');
        $this->conversation($this->support, '+5491100000002');

        foreach ([$this->owner, $this->admin] as $user) {
            Sanctum::actingAs($user);
            $this->assertCount(2, $this->getJson('/api/conversations')->assertOk()->json('data'));
        }
    }

    public function test_new_chats_go_to_the_responsible_and_changing_it_does_not_reassign_existing_ones(): void
    {
        Event::fake([ChannelAccessChanged::class]);
        $before = $this->conversation($this->sales, '+5491100000001');
        $this->assertSame($this->owner->id, $before->assigned_to);

        Sanctum::actingAs($this->owner);
        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->sales->id, 'user_ids' => [$this->seller->id], 'responsible_user_id' => $this->seller->id],
        ]])->assertOk();

        $after = $this->conversation($this->sales, '+5491100000002');
        $this->assertSame($this->seller->id, $after->assigned_to);
        $this->assertSame($this->owner->id, $before->fresh()->assigned_to);
        Event::assertDispatched(ChannelAccessChanged::class, fn (ChannelAccessChanged $event) => $event->userId === $this->seller->id);
    }

    public function test_responsible_must_see_the_channel(): void
    {
        Sanctum::actingAs($this->owner);

        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->sales->id, 'user_ids' => [], 'responsible_user_id' => $this->seller->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors('channels.0.responsible_user_id');

        // Quien ve todo por rol puede ser responsable sin tildarlo.
        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->sales->id, 'user_ids' => [], 'responsible_user_id' => $this->admin->id],
        ]])->assertOk();
        $this->assertSame($this->admin->id, $this->sales->fresh()->responsible_user_id);
    }

    public function test_only_workspace_members_can_be_ticked(): void
    {
        $outsider = $this->addMember($this->createWorkspace(), 'Member');
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);
        Sanctum::actingAs($this->owner);

        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->sales->id, 'user_ids' => [$outsider->id], 'responsible_user_id' => $this->owner->id],
        ]])->assertUnprocessable()->assertJsonValidationErrors('channels.0.user_ids');
    }

    public function test_removing_a_channel_hands_open_chats_to_the_responsible_and_drops_its_notifications(): void
    {
        Event::fake([ChannelAccessChanged::class]);
        $this->sales->users()->attach($this->seller->id);
        $open = $this->conversation($this->sales, '+5491100000001');
        $closed = $this->conversation($this->sales, '+5491100000002');
        $open->update(['assigned_to' => $this->seller->id]);
        $closed->update(['assigned_to' => $this->seller->id, 'status' => 'closed']);
        $open->users()->attach($this->seller->id);
        $kept = $this->conversation($this->support, '+5491100000003');
        $this->notification($this->seller, $open);
        $keptNotification = $this->notification($this->seller, $kept);

        Sanctum::actingAs($this->owner);
        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->sales->id, 'user_ids' => [], 'responsible_user_id' => $this->owner->id],
        ]])->assertOk();

        $this->assertSame($this->owner->id, $open->fresh()->assigned_to);
        $this->assertSame($this->seller->id, $closed->fresh()->assigned_to);
        $this->assertFalse($open->users()->whereKey($this->seller->id)->exists());
        $this->assertSame([$keptNotification->id], UserNotification::withoutGlobalScopes()->where('user_id', $this->seller->id)->pluck('id')->all());
        Event::assertDispatched(ChannelAccessChanged::class, fn (ChannelAccessChanged $event) => $event->userId === $this->seller->id);
    }

    public function test_chats_can_only_be_assigned_to_someone_who_sees_the_channel(): void
    {
        $conversation = $this->conversation($this->sales, '+5491100000001');
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/conversations/{$conversation->id}/users/add", ['user_id' => $this->seller->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('user_id');

        $this->sales->users()->attach($this->seller->id);
        $this->postJson("/api/conversations/{$conversation->id}/users/add", ['user_id' => $this->seller->id])->assertOk();
        $this->assertSame($this->seller->id, $conversation->fresh()->assigned_to);
    }

    public function test_bulk_assign_skips_chats_of_channels_the_assignee_does_not_see(): void
    {
        $this->sales->users()->attach($this->seller->id);
        $inSales = $this->conversation($this->sales, '+5491100000001');
        $inSupport = $this->conversation($this->support, '+5491100000002');
        Sanctum::actingAs($this->owner);

        $this->postJson('/api/conversations/bulk-assign', ['ids' => [$inSales->id, $inSupport->id], 'user_id' => $this->seller->id])
            ->assertOk()
            ->assertJson(['updated' => 1, 'failed' => 1, 'outside_channel_access' => 1]);
        $this->assertSame($this->owner->id, $inSupport->fresh()->assigned_to);
    }

    public function test_assignee_picker_lists_only_who_sees_the_channel(): void
    {
        $this->sales->users()->attach($this->seller->id);
        Sanctum::actingAs($this->owner);

        $sales = collect($this->getJson("/api/users?channel_id={$this->sales->id}")->assertOk()->json('data'))->pluck('id')->sort()->values();
        $support = collect($this->getJson("/api/users?channel_id={$this->support->id}")->assertOk()->json('data'))->pluck('id')->sort()->values();

        $this->assertEquals(collect([$this->owner->id, $this->admin->id, $this->seller->id])->sort()->values(), $sales);
        $this->assertEquals(collect([$this->owner->id, $this->admin->id])->sort()->values(), $support);
    }

    public function test_handoff_notifies_the_chat_assignee_and_the_channel_responsible(): void
    {
        Queue::fake();
        $this->sales->users()->attach($this->seller->id);
        $this->sales->update(['responsible_user_id' => $this->admin->id]);
        $conversation = $this->conversation($this->sales, '+5491100000001');
        $conversation->update(['assigned_to' => $this->seller->id]);

        app(HumanHandoffService::class)->create($conversation);

        $notified = UserNotification::withoutGlobalScopes()->where('type', 'handoff.requested')->pluck('user_id')->sort()->values()->all();
        $this->assertSame(collect([$this->admin->id, $this->seller->id])->sort()->values()->all(), $notified);
    }

    public function test_removing_the_responsible_from_the_workspace_returns_the_channel_to_the_owner(): void
    {
        $this->sales->users()->attach($this->seller->id);
        $this->sales->update(['responsible_user_id' => $this->seller->id]);
        Sanctum::actingAs($this->owner);

        $this->deleteJson("/api/workspaces/{$this->tenant->id}/members/{$this->seller->id}")->assertSuccessful();

        $this->assertSame($this->owner->id, $this->sales->fresh()->responsible_user_id);
    }

    public function test_messages_broadcast_only_on_their_crm_channel(): void
    {
        $conversation = $this->conversation($this->sales, '+5491100000001');
        $message = $this->inbound($conversation);

        $channels = (new TenantMessageReceived($message, $this->tenant->id))->broadcastOn();

        $this->assertSame("private-tenant.{$this->tenant->id}.channel.{$this->sales->id}", $channels[0]->name);
    }

    public function test_a_new_channel_is_announced_to_everyone_who_sees_it(): void
    {
        Event::fake([ChannelAccessChanged::class]);

        $this->channel('Nuevo');

        $announced = Event::dispatched(ChannelAccessChanged::class)->map(fn (array $args) => $args[0]->userId)->sort()->values()->all();
        $this->assertSame(collect([$this->owner->id, $this->admin->id])->sort()->values()->all(), $announced);
    }

    public function test_new_chat_alert_reaches_who_sees_all_by_default_and_respects_the_preference(): void
    {
        $this->sales->users()->attach($this->seller->id);
        $this->sales->update(['responsible_user_id' => $this->seller->id]);
        // El Admin lo apagó; el Owner no lo tocó (default de su rol: prendido).
        $this->admin->forceFill(['preferences' => ['notifications' => ['types' => ['conversation.created' => false]]]])->save();
        $conversation = $this->conversation($this->sales, '+5491100000001');
        $this->assertSame($this->seller->id, $conversation->assigned_to);

        $this->inbound($conversation);
        $this->inbound($conversation);

        $created = UserNotification::withoutGlobalScopes()->where('type', 'conversation.created');
        $this->assertSame([$this->owner->id], (clone $created)->pluck('user_id')->all());
        $this->assertSame('Ventas', $created->first()->data['channel_name']);
        $this->assertSame(1, UserNotification::withoutGlobalScopes()->where('user_id', $this->seller->id)->where('type', 'message.received')->count());
    }

    public function test_new_chat_preference_defaults_by_role_and_saves_only_explicit_choices(): void
    {
        Sanctum::actingAs($this->seller);
        $this->assertFalse($this->getJson('/api/user')->assertOk()->json('user.preferences.notifications.types')['conversation.created']);

        $this->putJson('/api/profile/notification-preferences', ['types' => ['task.assigned' => false]])->assertOk();
        $this->assertSame(['task.assigned' => false], $this->seller->fresh()->preferences['notifications']['types']);

        Sanctum::actingAs($this->owner);
        $this->assertTrue($this->getJson('/api/user')->assertOk()->json('user.preferences.notifications.types')['conversation.created']);
    }

    public function test_responsible_hears_about_the_channel_and_the_chats_handed_over(): void
    {
        $this->sales->users()->attach([$this->seller->id]);
        $beto = $this->addMember($this->tenant, 'Member');
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);
        $this->sales->users()->attach($beto->id);
        foreach (['+5491100000001', '+5491100000002'] as $phone) {
            $this->conversation($this->sales, $phone)->update(['assigned_to' => $beto->id]);
        }
        Sanctum::actingAs($this->owner);

        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->sales->id, 'user_ids' => [$this->seller->id], 'responsible_user_id' => $this->seller->id],
        ]])->assertOk();

        $types = UserNotification::withoutGlobalScopes()->where('user_id', $this->seller->id)->get()->keyBy('type');
        $this->assertSame('Ventas', $types['channel.responsible_assigned']->data['channel_name']);
        $this->assertSame(2, $types['channel.chats_handed_over']->data['count']);

        // Quien se nombra a sí mismo no se avisa.
        $this->putJson('/api/channel-permissions', ['channels' => [
            ['id' => $this->support->id, 'user_ids' => [], 'responsible_user_id' => $this->owner->id],
        ]])->assertOk();
        $this->assertSame(0, UserNotification::withoutGlobalScopes()->where('user_id', $this->owner->id)->count());
    }

    public function test_groups_go_to_their_creator_or_the_responsible(): void
    {
        $this->sales->users()->attach($this->seller->id);
        $fromCrm = Conversation::create(['tenant_id' => $this->tenant->id, 'channel_id' => $this->sales->id, 'kind' => 'group', 'assigned_to' => $this->seller->id, 'status' => 'open']);
        $fromPhone = Conversation::create(['tenant_id' => $this->tenant->id, 'channel_id' => $this->sales->id, 'kind' => 'group', 'status' => 'open']);

        $this->assertSame($this->seller->id, $fromCrm->assigned_to);
        $this->assertSame($this->owner->id, $fromPhone->assigned_to);
    }

    public function test_dashboard_channel_filter_only_accepts_channels_the_user_sees(): void
    {
        $this->sales->users()->attach($this->seller->id);
        Sanctum::actingAs($this->seller);

        $this->getJson("/api/dashboard/metrics?canal={$this->sales->id}")->assertOk();
        $this->getJson("/api/dashboard/metrics?canal={$this->support->id}")->assertUnprocessable()->assertJsonValidationErrors('canal');
    }

    private function channel(string $name): Channel
    {
        return Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'type' => ChannelType::WHATSAPP,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function conversation(Channel $channel, string $phone): Conversation
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Lead '.$phone,
            'phone' => $phone,
            'source' => 'whatsapp',
        ]);

        return Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            'last_message_at' => now(),
        ]);
    }

    private function inbound(Conversation $conversation): Message
    {
        return Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::CONTACT,
            'sender_id' => $conversation->contact_id,
            'content' => 'Hola, ¿tienen stock?',
            'message_type' => MessageType::Text,
            'direction' => MessageDirection::INBOUND,
            'delivered_at' => now(),
        ]);
    }

    private function notification(User $user, Conversation $conversation): UserNotification
    {
        return UserNotification::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $user->id,
            'type' => 'message.received',
            'data' => ['conversation_id' => $conversation->id],
        ]);
    }
}

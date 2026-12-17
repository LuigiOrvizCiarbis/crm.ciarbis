<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ConversationChannelFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_channel_filter_excludes_other_channel_conversations_assigned_to_channel_owner(): void
    {
        $tenant = $this->createTenantWithRoles();

        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::ADMIN,
        ]);
        // Listar conversaciones se autoriza por permisos de Spatie; el enum
        // `role` por sí solo no habilita nada.
        $admin->assignRole('Admin');

        $seller = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::EMPLOYEE,
        ]);
        $seller->assignRole('Member');

        $selectedChannel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $seller->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Seller channel',
            'status' => 'active',
        ]);

        $otherChannel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Other channel',
            'status' => 'active',
        ]);

        $directContact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Direct Contact',
            'phone' => '+5491111111111',
            'source' => 'whatsapp',
        ]);

        $assignedContact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Assigned Contact',
            'phone' => '+5492222222222',
            'source' => 'whatsapp',
        ]);

        $directConversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $selectedChannel->id,
            'contact_id' => $directContact->id,
            'status' => 'open',
            'last_message_at' => now()->subMinute(),
        ]);

        $assignedConversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $otherChannel->id,
            'contact_id' => $assignedContact->id,
            'assigned_to' => $seller->id,
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        Sanctum::actingAs($admin);

        $response = $this->getJson("/api/conversations?channel_ids={$selectedChannel->id}");

        $response->assertOk();

        $ids = collect($response->json('data'))->pluck('id');

        $this->assertTrue($ids->contains($directConversation->id));
        $this->assertFalse($ids->contains($assignedConversation->id));

        $channels = collect($this->getJson('/api/channels')->assertOk()->json('data'))->keyBy('id');
        $this->assertSame(1, $channels[$selectedChannel->id]['conversations_count']);
        $this->assertSame(1, $channels[$otherChannel->id]['conversations_count']);
    }

    public function test_unread_count_summary_counts_visible_unread_messages_without_returning_conversations(): void
    {
        $tenant = $this->createTenantWithRoles();

        $seller = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::EMPLOYEE,
        ]);
        $seller->assignRole('Member');

        $otherSeller = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::EMPLOYEE,
        ]);
        $otherSeller->assignRole('Member');

        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $seller->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Seller channel',
            'status' => 'active',
        ]);

        $otherChannel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $otherSeller->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Other channel',
            'status' => 'active',
        ]);

        $visibleContact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Visible Contact',
            'phone' => '+5491111111111',
            'source' => 'whatsapp',
        ]);

        $hiddenContact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Hidden Contact',
            'phone' => '+5492222222222',
            'source' => 'whatsapp',
        ]);

        $visibleConversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $visibleContact->id,
            'status' => 'open',
        ]);
        $visibleConversation->users()->attach($seller->id);

        $hiddenConversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $otherChannel->id,
            'contact_id' => $hiddenContact->id,
            'status' => 'open',
        ]);
        $hiddenConversation->users()->attach($otherSeller->id);

        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $visibleConversation->id,
            'sender_type' => SenderType::CONTACT,
            'sender_id' => $visibleContact->id,
            'content' => 'Unread inbound',
            'direction' => MessageDirection::INBOUND,
        ]);

        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $visibleConversation->id,
            'sender_type' => SenderType::CONTACT,
            'sender_id' => $visibleContact->id,
            'content' => 'Read inbound',
            'direction' => MessageDirection::INBOUND,
            'read_at' => now(),
        ]);

        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $visibleConversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $seller->id,
            'content' => 'Unread outbound',
            'direction' => MessageDirection::OUTBOUND,
        ]);

        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $hiddenConversation->id,
            'sender_type' => SenderType::CONTACT,
            'sender_id' => $hiddenContact->id,
            'content' => 'Hidden unread inbound',
            'direction' => MessageDirection::INBOUND,
        ]);

        Sanctum::actingAs($seller);

        $this->getJson('/api/conversations?summary=unread_count')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 1)
            ->assertJsonMissingPath('data.0.id');
    }

    public function test_cursor_pagination_returns_each_conversation_once_in_last_message_order(): void
    {
        $tenant = $this->createTenantWithRoles();
        $admin = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::ADMIN,
        ]);
        $admin->assignRole('Admin');

        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $admin->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Inbox',
            'status' => 'active',
        ]);

        $conversationIds = collect([3, 2, 1])->map(function (int $minutesAgo) use ($tenant, $channel): int {
            $contact = Contact::create([
                'tenant_id' => $tenant->id,
                'name' => "Contact {$minutesAgo}",
                'phone' => "+54911000000{$minutesAgo}",
                'source' => 'whatsapp',
            ]);

            return Conversation::create([
                'tenant_id' => $tenant->id,
                'channel_id' => $channel->id,
                'contact_id' => $contact->id,
                'status' => 'open',
                'last_message_at' => now()->subMinutes($minutesAgo),
            ])->id;
        });

        Sanctum::actingAs($admin);

        $firstPage = $this->getJson('/api/conversations?cursor_mode=1&per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data');
        $cursor = $firstPage->json('meta.next_cursor');

        $this->assertNotEmpty($cursor);

        $secondPage = $this->getJson('/api/conversations?cursor='.urlencode($cursor).'&per_page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        $returnedIds = collect($firstPage->json('data'))->pluck('id')
            ->merge(collect($secondPage->json('data'))->pluck('id'));

        $this->assertSame($conversationIds->reverse()->values()->all(), $returnedIds->all());
    }

    public function test_channel_ids_filter_list_and_counts_and_channel_counts_ignore_selection_and_view(): void
    {
        $tenant = $this->createTenantWithRoles();
        $seller = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::EMPLOYEE]);
        $seller->assignRole('Member');
        $other = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::EMPLOYEE]);
        $other->assignRole('Member');

        $makeChannel = fn (User $owner, string $name) => Channel::create([
            'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'type' => ChannelType::WHATSAPP, 'name' => $name, 'status' => 'active',
        ]);
        $first = $makeChannel($seller, 'First');
        $second = $makeChannel($seller, 'Second');
        $hidden = $makeChannel($other, 'Hidden');

        $makeConversation = function (Channel $channel, bool $unread) use ($tenant): Conversation {
            $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'C'.uniqid(), 'phone' => '+549'.random_int(1000000000, 9999999999), 'source' => 'whatsapp']);
            $conversation = Conversation::create([
                'tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open', 'last_message_at' => now(),
            ]);
            if ($unread) {
                Message::create([
                    'tenant_id' => $tenant->id, 'conversation_id' => $conversation->id, 'sender_type' => SenderType::CONTACT,
                    'sender_id' => $contact->id, 'content' => 'Hola', 'direction' => MessageDirection::INBOUND,
                ]);
            }

            return $conversation;
        };
        $firstUnread = $makeConversation($first, true);
        $firstRead = $makeConversation($first, false);
        $secondUnread = $makeConversation($second, true);
        $makeConversation($hidden, true);

        Sanctum::actingAs($seller);

        $ids = collect($this->getJson("/api/conversations?channel_ids={$first->id}")->assertOk()->json('data'))->pluck('id')->sort()->values();
        $this->assertSame(collect([$firstUnread->id, $firstRead->id])->sort()->values()->all(), $ids->all());

        $both = collect($this->getJson("/api/conversations?channel_ids={$first->id},{$second->id}")->assertOk()->json('data'));
        $this->assertCount(3, $both);

        $this->assertSame([], $this->getJson("/api/conversations?channel_ids={$hidden->id}")->assertOk()->json('data'));

        $counts = $this->getJson("/api/conversations/counts?channel_ids={$first->id}&view=archived")->assertOk();
        $counts->assertJsonPath('data.views.inbox', 2);
        $counts->assertJsonPath('data.views.unread', 1);
        $channels = $counts->json('data.channels');
        $this->assertSame(1, $channels[$first->id]);
        $this->assertSame(1, $channels[$second->id]);
        $this->assertArrayNotHasKey($hidden->id, $channels);

        $this->getJson("/api/conversations/counts?channel_ids={$hidden->id}")
            ->assertOk()
            ->assertJsonPath('data.views.inbox', 0);
    }

    public function test_channel_ids_is_validated(): void
    {
        $tenant = $this->createTenantWithRoles();
        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);
        $admin->assignRole('Admin');
        Sanctum::actingAs($admin);

        $this->getJson('/api/conversations?channel_ids=1,abc')->assertUnprocessable()->assertJsonValidationErrors('channel_ids');
        $this->getJson('/api/conversations/counts?channel_ids=1,')->assertUnprocessable();
        $this->getJson('/api/conversations?channel_ids='.implode(',', range(1, 201)))->assertUnprocessable();
        $this->getJson('/api/conversations?channel_ids='.implode(',', range(1, 200)))->assertOk();
    }
}

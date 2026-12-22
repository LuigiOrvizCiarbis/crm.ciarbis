<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Un Member no tiene permisos de canales: /api/channels le responde 403 y el front no lo pide.
 * El menú "Canales" de Chats se arma con el canal que viaja en cada conversación que ya puede ver,
 * así que esa conversación tiene que traer su canal, y nunca uno de un chat que no le toca.
 */
class MemberChannelVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_member_cannot_list_channels_but_gets_the_channel_of_each_visible_conversation(): void
    {
        $tenant = $this->createTenantWithRoles();

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);
        $admin->assignRole('Admin');
        $member = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::EMPLOYEE]);
        $member->assignRole('Member');

        $mine = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $admin->id, 'type' => ChannelType::WHATSAPP, 'name' => 'Ventas', 'status' => 'active']);
        $hidden = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $admin->id, 'type' => ChannelType::WHATSAPP, 'name' => 'Mayoristas', 'status' => 'active']);

        $assigned = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $mine->id,
            'contact_id' => Contact::create(['tenant_id' => $tenant->id, 'name' => 'Cliente A', 'phone' => '+5491111111111', 'source' => 'whatsapp'])->id,
            'assigned_to' => $member->id,
            'status' => 'open',
            'last_message_at' => now(),
        ]);
        Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $hidden->id,
            'contact_id' => Contact::create(['tenant_id' => $tenant->id, 'name' => 'Cliente B', 'phone' => '+5492222222222', 'source' => 'whatsapp'])->id,
            'assigned_to' => $admin->id,
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        Sanctum::actingAs($member);

        $this->getJson('/api/channels')->assertForbidden();

        $conversations = collect($this->getJson('/api/conversations')->assertOk()->json('data'));
        $this->assertSame([$assigned->id], $conversations->pluck('id')->all());

        $channel = $conversations->first()['channel'] ?? null;
        $this->assertNotNull($channel, 'La conversación tiene que traer su canal para armar el menú "Canales".');
        $this->assertSame($mine->id, $channel['id']);
        $this->assertSame('Ventas', $channel['name']);
        $this->assertSame('active', $channel['status'], 'Sin el estado, el menú "Canales" lo muestra como desconectado.');
        $this->assertNotContains('Mayoristas', $conversations->pluck('channel.name')->all());
    }
}

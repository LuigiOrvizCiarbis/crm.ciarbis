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
 * Quién ve cada canal (Ajustes > Equipo > Permisos por canal): el rol Member trae
 * «Ver canales asignados», así que un Member tildado en un canal lo lista en Chats
 * y ve sus chats; uno sin tildar no ve ni el canal ni sus chats.
 */
class MemberChannelVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_ticked_member_sees_the_channel_and_its_chats_and_unticked_member_does_not(): void
    {
        $tenant = $this->createTenantWithRoles();

        $admin = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);
        $admin->assignRole('Admin');
        $ticked = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::EMPLOYEE]);
        $ticked->assignRole('Member');
        $unticked = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::EMPLOYEE]);
        $unticked->assignRole('Member');

        $this->assertTrue($ticked->can('channels.view_assigned'), 'El rol Member trae «Ver canales asignados».');
        $this->assertFalse($ticked->can('channels.view_any'), 'El rol Member no trae «Ver todos los canales».');

        $ventas = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $admin->id, 'type' => ChannelType::WHATSAPP, 'name' => 'Ventas', 'status' => 'active']);
        Channel::create(['tenant_id' => $tenant->id, 'user_id' => $admin->id, 'type' => ChannelType::WHATSAPP, 'name' => 'Mayoristas', 'status' => 'active']);
        $ventas->users()->attach($ticked->id);

        // El chat está asignado al admin: el Member tildado lo ve por el canal, no por asignación.
        $chat = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $ventas->id,
            'contact_id' => Contact::create(['tenant_id' => $tenant->id, 'name' => 'Cliente A', 'phone' => '+5491111111111', 'source' => 'whatsapp'])->id,
            'assigned_to' => $admin->id,
            'status' => 'open',
            'last_message_at' => now(),
        ]);

        Sanctum::actingAs($ticked);
        $this->assertSame(['Ventas'], collect($this->getJson('/api/channels')->assertOk()->json('data'))->pluck('name')->all());
        $conversations = collect($this->getJson('/api/conversations')->assertOk()->json('data'));
        $this->assertSame([$chat->id], $conversations->pluck('id')->all());
        $this->assertSame('active', $conversations->first()['channel']['status'] ?? null, 'Sin el estado, el menú «Canales» lo muestra como desconectado.');

        Sanctum::actingAs($unticked);
        $this->assertSame([], collect($this->getJson('/api/channels')->assertOk()->json('data'))->pluck('name')->all());
        $this->assertSame([], collect($this->getJson('/api/conversations')->assertOk()->json('data'))->pluck('id')->all());
    }
}

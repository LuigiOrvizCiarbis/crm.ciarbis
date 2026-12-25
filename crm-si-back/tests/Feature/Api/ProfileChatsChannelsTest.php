<?php

namespace Tests\Feature\Api;

use App\Enums\UserRole;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileChatsChannelsTest extends TestCase
{
    use RefreshDatabase;

    private function actingUser(): User
    {
        $tenant = $this->createTenantWithRoles();
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::EMPLOYEE]);
        $user->assignRole('Member');
        Sanctum::actingAs($user);

        return $user;
    }

    /** @return array<string, mixed> Lo guardado en la fila, sin el contexto de workspace del pedido. */
    private function storedPreferences(User $user): array
    {
        return User::withoutGlobalScopes()->findOrFail($user->id)->preferences ?? [];
    }

    public function test_stores_and_clears_selection(): void
    {
        $user = $this->actingUser();

        $this->putJson('/api/profile/chats-channels', ['selection' => ['types' => ['whatsapp', 'mail'], 'channel_ids' => [7, 3]]])
            ->assertOk()
            ->assertJsonPath('data.preferences.chats_channels', ['types' => ['whatsapp', 'mail'], 'channel_ids' => [7, 3]])
            ->assertJsonPath('data.preferences.locale', $user->preferencesWithDefaults()['locale'])
            ->assertJsonMissingPath('data.preferences.'.User::CHATS_CHANNELS_BY_WORKSPACE);

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('user.preferences.chats_channels', ['types' => ['whatsapp', 'mail'], 'channel_ids' => [7, 3]]);

        $this->putJson('/api/profile/chats-channels', ['selection' => null])
            ->assertOk()
            ->assertJsonMissingPath('data.preferences.chats_channels');

        $this->assertArrayNotHasKey(User::CHATS_CHANNELS_BY_WORKSPACE, $this->storedPreferences($user));
    }

    public function test_stores_only_channels_or_only_types(): void
    {
        $this->actingUser();

        $this->putJson('/api/profile/chats-channels', ['selection' => ['types' => [], 'channel_ids' => [8, 20]]])
            ->assertOk()
            ->assertJsonPath('data.preferences.chats_channels', ['types' => [], 'channel_ids' => [8, 20]]);

        $this->putJson('/api/profile/chats-channels', ['selection' => ['types' => ['instagram'], 'channel_ids' => []]])
            ->assertOk()
            ->assertJsonPath('data.preferences.chats_channels', ['types' => ['instagram'], 'channel_ids' => []]);
    }

    public function test_each_workspace_keeps_its_own_selection(): void
    {
        $first = $this->createTenantWithRoles('Primero');
        $second = $this->createTenantWithRoles('Segundo');
        $user = User::factory()->create(['tenant_id' => $first->id]);
        TenantMembership::create(['tenant_id' => $second->id, 'user_id' => $user->id, 'joined_at' => now()]);
        Sanctum::actingAs($user);

        $this->withHeader('X-Workspace-Id', (string) $first->id)
            ->putJson('/api/profile/chats-channels', ['selection' => ['types' => [], 'channel_ids' => [11]]])
            ->assertOk();
        $this->withHeader('X-Workspace-Id', (string) $second->id)
            ->putJson('/api/profile/chats-channels', ['selection' => ['types' => ['whatsapp'], 'channel_ids' => []]])
            ->assertOk()
            ->assertJsonPath('data.preferences.chats_channels', ['types' => ['whatsapp'], 'channel_ids' => []]);

        // Elegir en el segundo no pisa al primero, ni le cambia al usuario su workspace guardado.
        $this->withHeader('X-Workspace-Id', (string) $first->id)
            ->getJson('/api/user')
            ->assertJsonPath('user.preferences.chats_channels', ['types' => [], 'channel_ids' => [11]]);
        $this->assertSame($first->id, User::withoutGlobalScopes()->findOrFail($user->id)->tenant_id);

        // Volver a "Todos" en el segundo deja intacto el primero.
        $this->withHeader('X-Workspace-Id', (string) $second->id)
            ->putJson('/api/profile/chats-channels', ['selection' => null])
            ->assertOk()
            ->assertJsonMissingPath('data.preferences.chats_channels');
        $this->withHeader('X-Workspace-Id', (string) $second->id)
            ->getJson('/api/user')
            ->assertJsonMissingPath('user.preferences.chats_channels');
        $this->withHeader('X-Workspace-Id', (string) $first->id)
            ->getJson('/api/user')
            ->assertJsonPath('user.preferences.chats_channels', ['types' => [], 'channel_ids' => [11]]);
    }

    public function test_validates_selection(): void
    {
        $this->actingUser();

        $invalid = [
            [],
            ['selection' => ['types' => ['telegram'], 'channel_ids' => []]],
            ['selection' => ['types' => ['whatsapp', 'whatsapp'], 'channel_ids' => []]],
            ['selection' => ['types' => [], 'channel_ids' => [0]]],
            ['selection' => ['types' => [], 'channel_ids' => [4, 4]]],
            ['selection' => ['types' => [], 'channel_ids' => range(1, 201)]],
            ['selection' => ['types' => []]],
            ['selection' => ['types' => [], 'channel_ids' => [], 'extra' => 1]],
        ];

        foreach ($invalid as $body) {
            $this->putJson('/api/profile/chats-channels', $body)->assertUnprocessable();
        }
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SidebarPreferenceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Tenant} */
    private function userWithRole(string $role, string $tenantName = 'Acme'): array
    {
        $tenant = $this->createTenantWithRoles($tenantName);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole($role);

        return [$user, $tenant];
    }

    /** @return array<string, mixed> */
    private function storedPreferences(User $user): array
    {
        return User::withoutGlobalScopes()->findOrFail($user->id)->preferences ?? [];
    }

    public function test_user_saves_and_resets_own_width_and_collapsed_state(): void
    {
        [$member] = $this->userWithRole('Member');
        Sanctum::actingAs($member);

        $this->putJson('/api/profile/sidebar', ['width' => 300, 'collapsed' => true])
            ->assertOk()
            ->assertJsonPath('data.preferences.sidebar_width', 300)
            ->assertJsonPath('data.preferences.sidebar_collapsed', true)
            ->assertJsonPath('data.preferences.locale', 'es');

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('user.preferences.sidebar_width', 300)
            ->assertJsonPath('user.preferences.sidebar_collapsed', true);

        // Sólo el estado contraído: el ancho queda como estaba.
        $this->putJson('/api/profile/sidebar', ['collapsed' => false])
            ->assertOk()
            ->assertJsonPath('data.preferences.sidebar_width', 300)
            ->assertJsonPath('data.preferences.sidebar_collapsed', false);

        // "Volver al predeterminado".
        $this->putJson('/api/profile/sidebar', ['width' => null])
            ->assertOk()
            ->assertJsonMissingPath('data.preferences.sidebar_width');

        $this->assertArrayNotHasKey('sidebar_width', $this->storedPreferences($member));
        $this->assertFalse($this->storedPreferences($member)['sidebar_collapsed']);
    }

    public function test_user_width_is_validated(): void
    {
        [$member] = $this->userWithRole('Member');
        Sanctum::actingAs($member);

        $this->putJson('/api/profile/sidebar', ['width' => 120])->assertUnprocessable();
        $this->putJson('/api/profile/sidebar', ['width' => 900])->assertUnprocessable();
        $this->putJson('/api/profile/sidebar', ['width' => 'ancho'])->assertUnprocessable();
        $this->putJson('/api/profile/sidebar', ['collapsed' => 'quizas'])->assertUnprocessable();

        $this->assertArrayNotHasKey('sidebar_width', $this->storedPreferences($member));
    }

    public function test_user_saves_validates_and_resets_chat_list_width(): void
    {
        [$member] = $this->userWithRole('Member');
        Sanctum::actingAs($member);

        $this->putJson('/api/profile/sidebar', ['chat_list_width' => 480])
            ->assertOk()
            ->assertJsonPath('data.preferences.chat_list_width', 480);
        $this->assertSame(480, $this->storedPreferences($member)['chat_list_width']);

        $this->putJson('/api/profile/sidebar', ['chat_list_width' => 299])->assertUnprocessable();
        $this->putJson('/api/profile/sidebar', ['chat_list_width' => 721])->assertUnprocessable();
        $this->assertSame(480, $this->storedPreferences($member)['chat_list_width']);

        $this->putJson('/api/profile/sidebar', ['chat_list_width' => null])->assertOk();
        $this->assertArrayNotHasKey('chat_list_width', $this->storedPreferences($member));
    }

    public function test_saving_preferences_does_not_change_the_users_stored_workspace(): void
    {
        $first = $this->createTenantWithRoles('Primero');
        $second = $this->createTenantWithRoles('Segundo');
        $user = User::factory()->create(['tenant_id' => $first->id]);
        TenantMembership::create(['tenant_id' => $second->id, 'user_id' => $user->id, 'joined_at' => now()]);
        Sanctum::actingAs($user);

        $this->withHeader('X-Workspace-Id', (string) $second->id)
            ->putJson('/api/profile/sidebar', ['width' => 280])
            ->assertOk();

        $this->assertSame($first->id, User::withoutGlobalScopes()->findOrFail($user->id)->tenant_id);
        $this->assertSame(280, $this->storedPreferences($user)['sidebar_width']);
    }

    public function test_owner_sets_and_resets_tenant_default_and_user_payload_includes_it(): void
    {
        [$owner, $tenant] = $this->userWithRole('Owner');
        Sanctum::actingAs($owner);

        $this->putJson('/api/workspace/sidebar-width', ['width' => 320])
            ->assertOk()
            ->assertJsonPath('data.sidebar_width', 320);

        $this->assertSame(320, $tenant->fresh()->sidebar_width);
        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('user.tenant.sidebar_width', 320);

        $this->putJson('/api/workspace/sidebar-width', ['width' => null])
            ->assertOk()
            ->assertJsonPath('data.sidebar_width', null);

        $this->assertNull($tenant->fresh()->sidebar_width);
    }

    public function test_admin_can_set_tenant_default(): void
    {
        [$admin, $tenant] = $this->userWithRole('Admin');
        Sanctum::actingAs($admin);

        $this->putJson('/api/workspace/sidebar-width', ['width' => 260])->assertOk();

        $this->assertSame(260, $tenant->fresh()->sidebar_width);
    }

    public function test_member_cannot_set_tenant_default(): void
    {
        [$member, $tenant] = $this->userWithRole('Member');
        Sanctum::actingAs($member);

        $this->putJson('/api/workspace/sidebar-width', ['width' => 260])->assertForbidden();

        $this->assertNull($tenant->fresh()->sidebar_width);
    }

    public function test_tenant_default_is_validated(): void
    {
        [$owner, $tenant] = $this->userWithRole('Owner');
        Sanctum::actingAs($owner);

        $this->putJson('/api/workspace/sidebar-width', [])->assertUnprocessable();
        $this->putJson('/api/workspace/sidebar-width', ['width' => 179])->assertUnprocessable();
        $this->putJson('/api/workspace/sidebar-width', ['width' => 401])->assertUnprocessable();

        $this->assertNull($tenant->fresh()->sidebar_width);
    }

    public function test_tenant_default_only_changes_the_active_workspace(): void
    {
        [$owner, $tenant] = $this->userWithRole('Owner', 'Primero');
        [, $other] = $this->userWithRole('Owner', 'Otro');
        Sanctum::actingAs($owner);

        $this->putJson('/api/workspace/sidebar-width', ['width' => 300])->assertOk();

        $this->assertSame(300, $tenant->fresh()->sidebar_width);
        $this->assertNull($other->fresh()->sidebar_width);

        // Un workspace del que no es miembro no se puede elegir por header.
        $this->withHeader('X-Workspace-Id', (string) $other->id)
            ->putJson('/api/workspace/sidebar-width', ['width' => 220])
            ->assertStatus(403);

        $this->assertNull($other->fresh()->sidebar_width);
    }
}

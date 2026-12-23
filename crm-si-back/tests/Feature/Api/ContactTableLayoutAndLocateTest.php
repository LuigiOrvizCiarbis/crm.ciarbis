<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ContactTableLayoutAndLocateTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sets_workspace_default_and_member_overrides_own(): void
    {
        [$owner, $tenant] = $this->owner();
        $layout = ['order' => ['name', 'custom:apellido', 'phone', 'actions'], 'widths' => ['name' => '240px']];

        $this->putJson('/api/contacts/table-layout/default', $layout)->assertOk();
        $this->assertSame($layout, $tenant->fresh()->contacts_table_layout);

        $member = $this->member($tenant);
        // Member arranca sin el permiso; el owner se lo activa al rol.
        $member->roles()->first()->givePermissionTo('contacts.customize_columns');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Sanctum::actingAs($member->fresh());
        $this->putJson('/api/contacts/table-layout/default', $layout)->assertForbidden();

        $this->getJson('/api/contacts/table-layout')->assertOk()
            ->assertJsonPath('data.tenant_default.order.1', 'custom:apellido')
            ->assertJsonPath('data.user', null)
            ->assertJsonPath('data.can_customize', true)
            ->assertJsonPath('data.can_set_default', false);

        $mine = ['order' => ['phone', 'name'], 'widths' => []];
        $this->putJson('/api/contacts/table-layout', $mine)->assertOk();
        $this->getJson('/api/contacts/table-layout')->assertJsonPath('data.user.order', ['phone', 'name']);

        $this->deleteJson('/api/contacts/table-layout')->assertOk();
        $this->getJson('/api/contacts/table-layout')->assertJsonPath('data.user', null);
    }

    public function test_only_owner_and_admin_customize_columns_by_default(): void
    {
        [, $tenant] = $this->owner();
        $member = $this->member($tenant);
        Sanctum::actingAs($member);

        $this->putJson('/api/contacts/table-layout', ['order' => ['name'], 'widths' => []])->assertForbidden();
        $this->getJson('/api/contacts/table-layout')->assertJsonPath('data.can_customize', false);

        $admin = User::factory()->create(['tenant_id' => $tenant->id]);
        $admin->assignRole('Admin');
        Sanctum::actingAs($admin);
        $this->getJson('/api/contacts/table-layout')->assertJsonPath('data.can_customize', true);
        $this->putJson('/api/contacts/table-layout', ['order' => ['name'], 'widths' => []])->assertOk();
    }

    public function test_layout_rejects_bad_ids(): void
    {
        $this->owner();
        $this->putJson('/api/contacts/table-layout', ['order' => ['name; drop'], 'widths' => []])->assertStatus(422);
        $this->putJson('/api/contacts/table-layout', ['order' => ['name'], 'widths' => ['name' => 'huge']])->assertStatus(422);
    }

    public function test_list_state_is_remembered_per_user(): void
    {
        $this->owner();
        $state = ['per_page' => 100, 'page' => 5, 'sort_by' => 'name', 'sort_dir' => 'asc', 'filters' => 'search=ana&origins=3'];

        $this->putJson('/api/contacts/list-state', $state)->assertOk();
        $this->getJson('/api/contacts/table-layout')->assertJsonPath('data.list_state', $state);

        $this->putJson('/api/contacts/list-state', [...$state, 'per_page' => 33])->assertStatus(422);
    }

    public function test_locate_by_letter_follows_sort_direction(): void
    {
        [, $tenant] = $this->owner();
        foreach (['Ana', 'Bruno', 'Carla', 'Diego', 'Mario', 'Marta', 'Zoe'] as $name) {
            Contact::create(['tenant_id' => $tenant->id, 'name' => $name, 'source' => 'manual']);
        }

        $this->getJson('/api/contacts/locate?letter=M&sort_by=name&sort_dir=asc&per_page=2')->assertOk()
            ->assertJsonPath('data.position', 5)
            ->assertJsonPath('data.page', 3)
            ->assertJsonPath('data.exact', true);

        // Desc: Zoe, Marta, Mario… → la primera M está en la posición 2.
        $this->getJson('/api/contacts/locate?letter=m&sort_by=name&sort_dir=desc&per_page=2')->assertOk()
            ->assertJsonPath('data.position', 2)
            ->assertJsonPath('data.page', 1);

        $this->getJson('/api/contacts/locate?letter=K&sort_by=name&sort_dir=asc&per_page=2')->assertOk()
            ->assertJsonPath('data.exact', false)
            ->assertJsonPath('data.position', 5);

        $this->getJson('/api/contacts/locate?date=2026-01-01&sort_by=name&sort_dir=asc')->assertStatus(422);
    }

    public function test_locate_by_date(): void
    {
        [, $tenant] = $this->owner();
        foreach (['2026-12-01', '2026-12-10', '2026-12-10', '2026-12-20'] as $i => $day) {
            $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => "C{$i}", 'source' => 'manual']);
            Contact::withoutTimestamps(fn () => $contact->forceFill(['updated_at' => Carbon::parse($day.' 12:00:00')])->save());
        }

        // Desc (más nuevos primero): 20, 10, 10, 01 → el 10/12 empieza en la posición 2.
        $this->getJson('/api/contacts/locate?date=2026-12-10&sort_by=updated_at&sort_dir=desc&per_page=20')->assertOk()
            ->assertJsonPath('data.position', 2)
            ->assertJsonPath('data.exact', true);

        $this->getJson('/api/contacts/locate?date=2026-12-10&sort_by=updated_at&sort_dir=asc&per_page=20')->assertOk()
            ->assertJsonPath('data.position', 2);

        $this->getJson('/api/contacts/locate?letter=a&sort_by=updated_at&sort_dir=asc')->assertStatus(422);
    }

    /** @return array{0: User, 1: Tenant} */
    private function owner(): array
    {
        $tenant = $this->createTenantWithRoles('Acme '.uniqid());
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole('Owner');
        Sanctum::actingAs($user);

        return [$user, $tenant];
    }

    private function member(Tenant $tenant): User
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $member = User::factory()->create(['tenant_id' => $tenant->id]);
        $member->assignRole('Member');

        return $member;
    }
}

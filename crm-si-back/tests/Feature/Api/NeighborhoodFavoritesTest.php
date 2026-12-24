<?php

namespace Tests\Feature\Api;

use App\Models\Locality;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class NeighborhoodFavoritesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Locality $mdp;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->tenant = $this->createTenantWithRoles();
        $this->mdp = Locality::where('slug', 'mar-del-plata')->firstOrFail();
    }

    #[Test]
    public function the_owner_defines_the_default_favorites_for_everyone(): void
    {
        $admin = $this->user('Admin');
        $seller = $this->user('Member');

        $this->actingAs($admin)
            ->putJson($this->url(), ['names' => ['La Perla', 'Plaza Mitre', 'Güemes']])
            ->assertOk()
            ->assertJsonPath('scope', 'default')
            ->assertJsonPath('can_manage_default', true);

        $this->actingAs($seller)->getJson($this->url())
            ->assertOk()
            ->assertJsonPath('scope', 'personal')
            ->assertJsonPath('data', [
                ['name' => 'La Perla', 'locked' => true],
                ['name' => 'Plaza Mitre', 'locked' => true],
                ['name' => 'Güemes', 'locked' => true],
            ]);
    }

    #[Test]
    public function a_seller_reorders_and_adds_only_for_himself_and_cannot_drop_defaults(): void
    {
        $admin = $this->user('Admin');
        $seller = $this->user('Member');
        $other = $this->user('Member');
        $this->actingAs($admin)->putJson($this->url(), ['names' => ['La Perla', 'Plaza Mitre']])->assertOk();

        // Reordena, suma Chauvín y "saca" La Perla: La Perla vuelve al final.
        $this->actingAs($seller)
            ->putJson($this->url(), ['names' => ['Chauvín', 'Plaza Mitre']])
            ->assertOk()
            ->assertJsonPath('data', [
                ['name' => 'Chauvín', 'locked' => false],
                ['name' => 'Plaza Mitre', 'locked' => true],
                ['name' => 'La Perla', 'locked' => true],
            ]);

        // El default y los demás no cambian.
        $this->actingAs($other)->getJson($this->url())
            ->assertJsonPath('data', [
                ['name' => 'La Perla', 'locked' => true],
                ['name' => 'Plaza Mitre', 'locked' => true],
            ]);
        $this->actingAs($admin)->getJson($this->url())
            ->assertJsonPath('data', [
                ['name' => 'La Perla', 'locked' => false],
                ['name' => 'Plaza Mitre', 'locked' => false],
            ]);

        // Si el owner saca Plaza Mitre del default, al vendedor también se le va;
        // Chauvín, que sumó él, queda.
        $this->actingAs($admin)->putJson($this->url(), ['names' => ['La Perla']])->assertOk();
        $this->actingAs($seller)->getJson($this->url())
            ->assertJsonPath('data', [
                ['name' => 'Chauvín', 'locked' => false],
                ['name' => 'La Perla', 'locked' => true],
            ]);
    }

    #[Test]
    public function a_seller_enabled_by_the_owner_has_his_own_list_without_the_default(): void
    {
        $admin = $this->user('Admin');
        $seller = $this->user('Member');
        $this->actingAs($admin)->putJson($this->url(), ['names' => ['La Perla', 'Plaza Mitre']])->assertOk();

        $this->actingAs($admin)
            ->putJson("/api/neighborhood-favorites/owners/{$seller->id}", ['enabled' => true])
            ->assertOk();
        $this->actingAs($admin)->getJson('/api/neighborhood-favorites/owners')
            ->assertOk()
            ->assertJsonFragment(['id' => $seller->id, 'own_favorites' => true]);

        $this->actingAs($seller)->getJson($this->url())
            ->assertJsonPath('scope', 'own')
            ->assertJsonPath('data', []);

        $this->actingAs($seller)
            ->putJson($this->url(), ['names' => ['Punta Mogotes', 'San Carlos', 'Puerto']])
            ->assertOk()
            ->assertJsonPath('data.0', ['name' => 'Punta Mogotes', 'locked' => false]);

        // Puede sacar cualquiera de los suyos.
        $this->actingAs($seller)->putJson($this->url(), ['names' => ['Puerto']])
            ->assertJsonPath('data', [['name' => 'Puerto', 'locked' => false]]);

        // El default sigue igual.
        $this->actingAs($admin)->getJson($this->url())->assertJsonCount(2, 'data');
    }

    #[Test]
    public function only_managers_can_enable_own_favorites(): void
    {
        $seller = $this->user('Member');
        $other = $this->user('Member');

        $this->actingAs($seller)->getJson('/api/neighborhood-favorites/owners')->assertForbidden();
        $this->actingAs($seller)
            ->putJson("/api/neighborhood-favorites/owners/{$other->id}", ['enabled' => true])
            ->assertForbidden();
    }

    #[Test]
    public function favorites_are_per_company(): void
    {
        $admin = $this->user('Admin');
        $this->actingAs($admin)->putJson($this->url(), ['names' => ['La Perla']])->assertOk();

        $otherTenant = $this->createTenantWithRoles();
        $foreign = User::factory()->create(['tenant_id' => $otherTenant->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($otherTenant->id);
        $foreign->assignRole('Member');

        $this->actingAs($foreign)->getJson($this->url())->assertJsonPath('data', []);
    }

    #[Test]
    public function anyone_can_add_a_missing_neighborhood_for_the_company(): void
    {
        $seller = $this->user('Member');

        $this->actingAs($seller)
            ->postJson("/api/localities/{$this->mdp->id}/neighborhoods", ['name' => '  Barrio   Nuevo '])
            ->assertCreated()
            ->assertJsonPath('data', ['id' => null, 'name' => 'Barrio Nuevo', 'custom' => true]);

        // Repetido (sin importar mayúsculas) no se duplica; uno oficial devuelve el oficial.
        $this->actingAs($seller)
            ->postJson("/api/localities/{$this->mdp->id}/neighborhoods", ['name' => 'barrio nuevo'])
            ->assertOk();
        $this->actingAs($seller)
            ->postJson("/api/localities/{$this->mdp->id}/neighborhoods", ['name' => 'la perla'])
            ->assertOk()
            ->assertJsonPath('data.name', 'La Perla')
            ->assertJsonPath('data.custom', false);

        $names = array_column(
            $this->actingAs($seller)->getJson("/api/localities/{$this->mdp->id}/neighborhoods")->json('data'),
            'name',
        );
        $this->assertSame('Barrio Nuevo', end($names));
        $this->assertSame(1, count(array_keys($names, 'Barrio Nuevo', true)));

        // Otra empresa no lo ve.
        $otherTenant = $this->createTenantWithRoles();
        $foreign = User::factory()->create(['tenant_id' => $otherTenant->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($otherTenant->id);
        $foreign->assignRole('Member');
        $foreignNames = array_column(
            $this->actingAs($foreign)->getJson("/api/localities/{$this->mdp->id}/neighborhoods")->json('data'),
            'name',
        );
        $this->assertNotContains('Barrio Nuevo', $foreignNames);
    }

    #[Test]
    public function mar_del_plata_relevant_order_keeps_every_official_neighborhood_once(): void
    {
        $names = $this->mdp->neighborhoods()->pluck('name')->all();

        $this->assertSame(array_unique($names), $names);
        foreach (['Sierra de los Padres', 'Estación Camet', 'Santa Clara del Mar', 'Batán - La Avispa', 'Playa Chapadmalal', 'Los Troncos'] as $expected) {
            $this->assertContains($expected, $names);
        }
        // Las zonas de ruta van al final.
        $this->assertSame('Santa Clara del Mar', end($names));
    }

    private function url(): string
    {
        return "/api/localities/{$this->mdp->id}/favorites";
    }

    private function user(string $role): User
    {
        $user = User::factory()->create(['tenant_id' => $this->tenant->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);
        $user->assignRole($role);

        return $user;
    }
}

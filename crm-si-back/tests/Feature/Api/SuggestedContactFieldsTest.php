<?php

namespace Tests\Feature\Api;

use App\Enums\ContactFieldType;
use App\Models\ContactField;
use App\Models\Locality;
use App\Models\SuggestedContactField;
use App\Models\User;
use App\Support\ContactFieldRegistry;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class SuggestedContactFieldsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    #[Test]
    public function it_lists_suggested_fields_grouped_by_industry_in_order(): void
    {
        $user = $this->admin();

        $response = $this->actingAs($user)->getJson('/api/contact-fields/suggested')->assertOk();

        $this->assertSame(['inmobiliaria', 'automotriz'], array_column($response->json('data'), 'key'));

        $inmo = $response->json('data.0.fields');
        $this->assertSame(['tipo_cliente', 'tipo_propiedad', 'cuenta_con', 'busca', 'busca_zona'], array_column($inmo, 'key'));
        $this->assertSame(
            ['Departamento', 'PH', 'Dúplex', 'Casa', 'Chalet', 'Desarrollo Pozo', 'Lote'],
            $inmo[1]['options']['choices'],
        );
        $this->assertSame(['picker' => 'zone'], $inmo[4]['options']);
        $this->assertNull($inmo[0]['added_field_id']);

        $auto = $response->json('data.1.fields');
        $this->assertSame(['Auto', 'SUV', 'Utilitario', 'Pick-UP', 'Moto'], $auto[0]['options']['choices']);
    }

    #[Test]
    public function applying_a_suggestion_creates_a_regular_editable_field(): void
    {
        $user = $this->admin();
        $suggestion = SuggestedContactField::where('key', 'tipo_propiedad')->firstOrFail();

        $created = $this->actingAs($user)
            ->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")
            ->assertCreated()
            ->json('data');

        $field = ContactField::withoutGlobalScopes()->findOrFail($created['id']);
        $this->assertSame($user->tenant_id, $field->tenant_id);
        $this->assertSame(ContactFieldType::Select, $field->type);
        $this->assertSame('Tipo propiedad', $field->label);

        // Queda marcado como agregado.
        $this->actingAs($user)->getJson('/api/contact-fields/suggested')
            ->assertJsonPath('data.0.fields.1.added_field_id', $field->id);

        // Aplicarlo de nuevo no lo duplica.
        $this->actingAs($user)
            ->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")
            ->assertStatus(409);

        // Se edita como cualquier campo: renombrar, sacar y sumar opciones.
        $this->actingAs($user)->putJson("/api/contact-fields/{$field->id}", [
            'label' => 'Tipo de inmueble',
            'options' => ['choices' => ['Departamento', 'Casa', 'Local']],
        ])->assertOk();

        $field->refresh();
        $this->assertSame('Tipo de inmueble', $field->label);
        $this->assertSame(['Departamento', 'Casa', 'Local'], $field->options['choices']);

        // La plantilla global no cambia.
        $this->assertSame('Tipo propiedad', $suggestion->fresh()->label);
    }

    #[Test]
    public function a_deleted_suggestion_can_be_added_again_with_a_fresh_key(): void
    {
        $user = $this->admin();
        $suggestion = SuggestedContactField::where('key', 'tipo_propiedad')->firstOrFail();

        $first = $this->actingAs($user)->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")->json('data');
        $this->actingAs($user)->deleteJson("/api/contact-fields/{$first['id']}")->assertOk();

        $second = $this->actingAs($user)->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")
            ->assertCreated()
            ->json('data');

        $this->assertSame('tipo_propiedad_2', $second['key']);
        $this->actingAs($user)->getJson('/api/contact-fields/suggested')
            ->assertJsonPath('data.0.fields.1.added_field_id', $second['id']);
    }

    #[Test]
    public function a_suggestion_with_a_fixed_field_key_adds_its_choices_to_the_fixed_field(): void
    {
        $user = $this->admin();
        $suggestion = SuggestedContactField::where('key', 'tipo_cliente')->firstOrFail();
        $fixed = ContactField::withoutGlobalScopes()
            ->where('tenant_id', $user->tenant_id)->where('key', 'tipo_cliente')->firstOrFail();
        $this->assertTrue($fixed->is_system);

        $this->actingAs($user)->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")
            ->assertOk()
            ->assertJsonPath('data.id', $fixed->id);
        // Dos veces no duplica opciones ni crea otro campo.
        $this->actingAs($user)->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")->assertOk();

        $choices = $fixed->fresh()->options['choices'];
        $this->assertSame([...ContactFieldRegistry::fixed()[6]['options']['choices'], ...$suggestion->options['choices']], $choices);
        $this->assertSame(1, ContactField::withoutGlobalScopes()->where('tenant_id', $user->tenant_id)->where('key', 'like', 'tipo_cliente%')->count());

        $this->actingAs($user)->getJson('/api/contact-fields/suggested')
            ->assertJsonPath('data.0.fields.0.added_field_id', $fixed->id);
    }

    #[Test]
    public function the_zone_field_keeps_its_picker_after_being_edited(): void
    {
        $user = $this->admin();
        $suggestion = SuggestedContactField::where('key', 'busca_zona')->firstOrFail();

        $created = $this->actingAs($user)->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")->json('data');
        $this->actingAs($user)->putJson("/api/contact-fields/{$created['id']}", [
            'label' => 'Zona buscada',
            'options' => null,
        ])->assertOk();

        $field = ContactField::withoutGlobalScopes()->findOrFail($created['id']);
        $this->assertSame(ContactFieldType::Text, $field->type);
        $this->assertSame(['picker' => 'zone'], $field->options);
    }

    #[Test]
    public function only_managers_can_apply_suggestions(): void
    {
        $tenant = $this->createTenantWithRoles();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $suggestion = SuggestedContactField::firstOrFail();

        $this->actingAs($user)->postJson("/api/contact-fields/suggested/{$suggestion->id}/apply")->assertForbidden();
    }

    #[Test]
    public function localities_and_neighborhoods_are_listed_in_their_order(): void
    {
        $user = $this->admin();

        $localities = $this->actingAs($user)->getJson('/api/localities')->assertOk()->json('data');
        $this->assertSame('Mar del Plata', $localities[0]['name']);
        $names = array_column($localities, 'name');
        foreach (['Ciudad Autónoma de Buenos Aires', 'Córdoba', 'Rosario'] as $expected) {
            $this->assertContains($expected, $names);
        }

        $mdp = Locality::where('slug', 'mar-del-plata')->firstOrFail();
        $hoods = $this->actingAs($user)->getJson("/api/localities/{$mdp->id}/neighborhoods")->assertOk()->json('data');
        $this->assertSame(
            // Orden Relevantes: top (11), Cerca/Vista al mar, b1 (La Perla y vecinos) y b2 (Constitución a Joaquina Acevedo, costa a Carballo).
            ['Chauvín', 'Plaza Colón', 'Plaza Mitre', 'Macrocentro', 'Microcentro', 'Güemes',
                'Los Troncos', 'Playa Grande', 'Varese', 'Lomas de Stella Maris', 'San Carlos',
                'Cerca del mar', 'Vista al mar',
                'La Perla', 'Villa Primera', 'Nueva Pompeya', 'Parque Luro', 'Los Pinares',
                'Constitución', 'Caisamar'],
            array_slice(array_column($hoods, 'name'), 0, 20),
        );
        // Los barrios prioritarios no se repiten en el resto de la lista.
        $this->assertSame(count($hoods), count(array_unique(array_column($hoods, 'name'))));

        $search = $this->actingAs($user)->getJson('/api/localities?q=ROSA')->json('data');
        $this->assertSame(['Rosario'], array_column($search, 'name'));
    }

    #[Test]
    public function the_reference_seeder_is_idempotent(): void
    {
        $localities = Locality::count();
        $suggested = SuggestedContactField::count();

        $this->seed(ReferenceDataSeeder::class);

        $this->assertSame($localities, Locality::count());
        $this->assertSame($suggested, SuggestedContactField::count());
    }

    private function admin(): User
    {
        $tenant = $this->createTenantWithRoles();
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $user->assignRole('Admin');

        return $user;
    }
}

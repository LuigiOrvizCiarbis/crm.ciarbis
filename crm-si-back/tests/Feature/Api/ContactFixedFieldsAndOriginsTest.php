<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\ContactOrigin;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ContactFieldRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ContactFixedFieldsAndOriginsTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_tenant_gets_fixed_fields_and_default_origins(): void
    {
        $tenant = $this->createTenantWithRoles();

        $fields = ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('is_system', true)->pluck('key')->all();
        $this->assertEqualsCanonicalizing(ContactFieldRegistry::fixedKeys(), $fields);
        $city = ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'ciudad')->first();
        $this->assertSame(['picker' => 'city'], $city->options);

        $origins = ContactOrigin::withoutGlobalScopes()->where('tenant_id', $tenant->id)->orderBy('position')->get();
        $this->assertSame(['Manual', 'Importado', 'Referido', 'Calle', 'Evento'], $origins->pluck('name')->all());
        $this->assertSame(['manual', 'imported', 'custom', 'custom', 'custom'], $origins->pluck('kind')->all());
        $this->assertSame('manual', $origins->first()->kind);
    }

    public function test_existing_field_with_same_key_becomes_fixed_keeping_type_and_data(): void
    {
        $tenant = $this->createTenantWithRoles();
        // Simula un tenant previo a los fijos: su "tipo_cliente" propio, select con sus opciones.
        ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->forceDelete();
        $own = ContactField::create([
            'tenant_id' => $tenant->id, 'key' => 'tipo_cliente', 'label' => 'Tipo Cliente', 'type' => 'select',
            'options' => ['choices' => ['AA', 'C']], 'display_order' => 0,
        ]);
        $deleted = ContactField::create(['tenant_id' => $tenant->id, 'key' => 'ciudad', 'label' => 'Ciudad', 'type' => 'text', 'display_order' => 1]);
        $deleted->delete();
        $other = ContactField::create(['tenant_id' => $tenant->id, 'key' => 'barrio', 'label' => 'Barrio', 'type' => 'text', 'display_order' => 0]);
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Ana', 'source' => 'manual', 'custom_data' => ['tipo_cliente' => 'AA', 'ciudad' => 'MDP']]);

        ContactField::ensureFixedFor($tenant->id);
        ContactField::ensureFixedFor($tenant->id); // idempotente

        $own->refresh();
        $this->assertTrue($own->is_system);
        $this->assertSame('select', $own->type->value);
        // Sus opciones quedan primero; las de fábrica se suman desactivadas.
        $this->assertSame(['AA', 'C', ...ContactFieldRegistry::TIPO_CLIENTE_CHOICES], $own->options['choices']);
        $this->assertSame(ContactFieldRegistry::TIPO_CLIENTE_CHOICES, $own->options['disabled_choices']);
        $restored = ContactField::withoutGlobalScopes()->find($deleted->id);
        $this->assertNull($restored->deleted_at, 'el borrado se restaura');
        $this->assertSame('city', $restored->options['picker'], 'Ciudad usa el selector de ciudades');
        $this->assertSame(1, ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'tipo_cliente')->count());
        $this->assertGreaterThanOrEqual(count(ContactFieldRegistry::fixed()), $other->fresh()->display_order, 'los propios van detrás de los fijos');
        $this->assertSame(['tipo_cliente' => 'AA', 'ciudad' => 'MDP'], $contact->fresh()->custom_data);
    }

    public function test_fixed_field_cannot_be_deleted_but_can_be_renamed(): void
    {
        [$owner, $tenant] = $this->owner();
        $field = ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'empresa')->firstOrFail();

        $this->deleteJson("/api/contact-fields/{$field->id}")->assertStatus(422);
        $this->putJson("/api/contact-fields/{$field->id}", ['label' => 'Compañía'])->assertOk();
        $this->assertSame('Compañía', $field->fresh()->label);

        $listed = collect($this->getJson('/api/contact-fields')->assertOk()->json('data'))->firstWhere('key', 'empresa');
        $this->assertTrue($listed['is_system']);
    }

    public function test_origins_crud_rules(): void
    {
        [$owner, $tenant] = $this->owner();
        $manual = ContactOrigin::where('kind', 'manual')->firstOrFail();
        $calle = ContactOrigin::where('name', 'Calle')->firstOrFail();
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Ana', 'source' => 'manual', 'contact_origin_id' => $calle->id]);

        $imported = ContactOrigin::where('kind', 'imported')->firstOrFail();
        $this->getJson('/api/contact-origins')->assertOk()->assertJsonCount(5, 'data');
        $this->postJson('/api/contact-origins', ['name' => 'Feria'])->assertCreated();
        $this->postJson('/api/contact-origins', ['name' => 'Feria'])->assertStatus(422);
        $this->putJson("/api/contact-origins/{$manual->id}", ['name' => 'Carga manual'])->assertOk();
        $this->deleteJson("/api/contact-origins/{$manual->id}")->assertStatus(422);
        $this->putJson("/api/contact-origins/{$imported->id}", ['name' => 'Desde Excel'])->assertOk();
        $this->deleteJson("/api/contact-origins/{$imported->id}")->assertStatus(422);
        $this->deleteJson("/api/contact-origins/{$calle->id}")->assertOk();

        $this->assertSame($manual->id, $contact->fresh()->contact_origin_id, 'los contactos del origen borrado pasan a Manual');
    }

    public function test_member_cannot_manage_origins(): void
    {
        [, $tenant] = $this->owner();
        $member = $this->member($tenant);
        Sanctum::actingAs($member);

        $this->getJson('/api/contact-origins')->assertOk();
        $this->postJson('/api/contact-origins', ['name' => 'Feria'])->assertForbidden();
    }

    public function test_first_conversation_sets_channel_origin_and_filter_combines_channels_and_origins(): void
    {
        [$owner, $tenant] = $this->owner();
        $wp1 = $this->channel($tenant, $owner, 'WP Ventas');
        $wp2 = $this->channel($tenant, $owner, 'WP Postventa');
        $referido = ContactOrigin::where('name', 'Referido')->firstOrFail();

        $fromWp1 = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Uno', 'source' => 'whatsapp']);
        Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $wp1->id, 'contact_id' => $fromWp1->id, 'status' => 'open']);
        Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $wp2->id, 'contact_id' => $fromWp1->id, 'status' => 'open']);
        $fromWp2 = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Dos', 'source' => 'whatsapp']);
        Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $wp2->id, 'contact_id' => $fromWp2->id, 'status' => 'open']);
        $referred = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Tres', 'source' => 'manual', 'contact_origin_id' => $referido->id]);

        $this->assertSame($wp1->id, $fromWp1->fresh()->origin_channel_id, 'queda el canal del primer chat');

        $ids = fn (string $query) => collect($this->getJson("/api/contacts?{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $this->assertSame([$fromWp1->id], $ids("origin_channels={$wp1->id}"));
        // Uno entró por WP Ventas pero también chateó por WP Postventa: el filtro lo encuentra por los dos.
        $this->assertEqualsCanonicalizing([$fromWp1->id, $fromWp2->id, $referred->id], $ids("origin_channels={$wp2->id}&origins={$referido->id}"));
        $this->assertEqualsCanonicalizing([$fromWp1->id, $fromWp2->id], $ids('origin_types=whatsapp'));
        $this->assertSame([], $ids('origin_types=instagram'));

        $row = collect($this->getJson('/api/contacts')->json('data'))->firstWhere('id', $fromWp1->id);
        $this->assertSame(['kind' => 'channel', 'id' => $wp1->id, 'name' => 'WP Ventas', 'channel_type' => ChannelType::WHATSAPP->value], $row['origin']);
        $this->assertSame([['id' => $wp2->id, 'name' => 'WP Postventa', 'channel_type' => ChannelType::WHATSAPP->value]], $row['other_channels'], 'también en');

        $counts = $this->getJson('/api/contacts/origin-counts?origin_channels='.$wp1->id)->assertOk()->json('data');
        $this->assertEquals([$wp1->id => 1, $wp2->id => 2], $counts['channels'], 'cuenta por cualquier canal con chat e ignora el propio filtro de Origen');
        $this->assertSame(['whatsapp' => 2], $counts['types']);
        $this->assertSame(1, $counts['origins'][$referido->id]);
    }

    public function test_contact_origin_is_exclusive_and_new_manual_contacts_default_to_manual(): void
    {
        [$owner, $tenant] = $this->owner();
        $wp = $this->channel($tenant, $owner, 'WP');
        $evento = ContactOrigin::where('name', 'Evento')->firstOrFail();

        $id = $this->postJson('/api/contacts', ['name' => 'Nuevo'])->assertCreated()->json('data.id');
        $this->assertSame(ContactOrigin::where('kind', 'manual')->value('id'), Contact::find($id)->contact_origin_id);

        $this->putJson("/api/contacts/{$id}", ['origin_channel_id' => $wp->id])->assertOk()->assertJsonPath('data.origin.name', 'WP');
        $contact = Contact::find($id);
        $this->assertNull($contact->contact_origin_id);
        $this->assertSame('whatsapp', $contact->source);

        $this->putJson("/api/contacts/{$id}", ['contact_origin_id' => $evento->id])->assertOk()->assertJsonPath('data.origin.kind', 'custom');
        $this->assertNull(Contact::find($id)->origin_channel_id);

        $otherTenant = $this->createTenantWithRoles('Otro');
        $foreign = ContactOrigin::withoutGlobalScopes()->where('tenant_id', $otherTenant->id)->value('id');
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $this->putJson("/api/contacts/{$id}", ['contact_origin_id' => $foreign])->assertStatus(422);
    }

    public function test_merge_command_moves_values_into_fixed_field_only_with_apply(): void
    {
        $tenant = $this->createTenantWithRoles();
        ContactField::create(['tenant_id' => $tenant->id, 'key' => 'tipo_de_client', 'label' => 'Tipo de Client', 'type' => 'select', 'options' => ['choices' => ['Gastro', 'Tienda']], 'display_order' => 20]);
        $a = Contact::create(['tenant_id' => $tenant->id, 'name' => 'A', 'source' => 'manual', 'custom_data' => ['tipo_de_client' => 'Gastro']]);
        $b = Contact::create(['tenant_id' => $tenant->id, 'name' => 'B', 'source' => 'manual', 'custom_data' => ['tipo_de_client' => 'Tienda', 'tipo_cliente' => 'Empresa']]);

        $this->artisan('contacts:merge-field-into-fixed', ['tenant' => $tenant->id, 'from' => 'tipo_de_client', 'to' => 'tipo_cliente'])->assertSuccessful();
        $this->assertArrayNotHasKey('tipo_cliente', $a->fresh()->custom_data, 'sin --apply no cambia nada');

        $this->artisan('contacts:merge-field-into-fixed', ['tenant' => $tenant->id, 'from' => 'tipo_de_client', 'to' => 'tipo_cliente', '--apply' => true])->assertSuccessful();
        $this->assertSame('Gastro', $a->fresh()->custom_data['tipo_cliente']);
        $this->assertSame('Empresa', $b->fresh()->custom_data['tipo_cliente'], 'no pisa lo que ya tenía');
        $this->assertNotNull(ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'tipo_de_client')->first()->deleted_at);
        $choices = ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'tipo_cliente')->first()->options['choices'];
        $this->assertContains('Gastro', $choices);

        $this->artisan('contacts:merge-field-into-fixed', ['tenant' => $tenant->id, 'from' => 'tipo_de_client', 'to' => 'barrio'])->assertFailed();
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

    private function channel(Tenant $tenant, User $user, string $name): Channel
    {
        return Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => $name,
            'status' => 'active',
        ]);
    }
}

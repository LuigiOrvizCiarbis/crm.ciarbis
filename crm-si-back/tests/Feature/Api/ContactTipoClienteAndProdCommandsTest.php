<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Support\ContactFieldRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** V5.15.2: opciones de fábrica de Tipo de cliente, permiso de columnas y comandos para los tenants de prod. */
class ContactTipoClienteAndProdCommandsTest extends TestCase
{
    use RefreshDatabase;

    private const FACTORY = ContactFieldRegistry::TIPO_CLIENTE_CHOICES;

    public function test_new_tenant_gets_the_eight_factory_choices_enabled(): void
    {
        $tenant = $this->createTenantWithRoles('Nuevo '.uniqid());
        $field = $this->tipoCliente($tenant);

        $this->assertSame(self::FACTORY, $field->options['choices']);
        $this->assertSame([], $field->options['disabled_choices'] ?? []);
        $this->assertSame('Responsable Inscripto', self::FACTORY[1]);
    }

    public function test_existing_choices_are_kept_and_missing_factory_ones_come_disabled(): void
    {
        $tenant = $this->createTenantWithRoles('Viejo '.uniqid());
        ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'tipo_cliente')->forceDelete();
        ContactField::create(['tenant_id' => $tenant->id, 'key' => 'tipo_cliente', 'label' => 'Tipo', 'type' => 'select',
            'options' => ['choices' => ['Consumidor Final', 'Tienda Nube']], 'display_order' => 0]);

        ContactField::ensureFixedFor($tenant->id);
        ContactField::ensureFixedFor($tenant->id); // idempotente
        $field = $this->tipoCliente($tenant);

        // "Consumidor Final" cuenta como la de fábrica (sin distinguir mayúsculas): no se duplica.
        $this->assertSame(['Consumidor Final', 'Tienda Nube', ...array_slice(self::FACTORY, 1)], $field->options['choices']);
        $this->assertSame(array_slice(self::FACTORY, 1), $field->options['disabled_choices']);
    }

    public function test_factory_choices_can_be_disabled_but_not_deleted_and_tenant_ones_are_free(): void
    {
        [$owner, $tenant] = $this->owner();
        $field = $this->tipoCliente($tenant);
        $url = "/api/contact-fields/{$field->id}";

        $listed = collect($this->getJson('/api/contact-fields')->json('data'))->firstWhere('key', 'tipo_cliente');
        $this->assertSame(self::FACTORY, $listed['locked_choices']);

        // Borrar o renombrar una de fábrica: no.
        $this->putJson($url, ['options' => ['choices' => array_slice(self::FACTORY, 1)]])->assertStatus(422);
        $this->putJson($url, ['options' => ['choices' => ['Consumidor Final', ...array_slice(self::FACTORY, 1)]]])->assertStatus(422);

        // Desactivar varias y sumar una propia: sí.
        $this->putJson($url, ['options' => [
            'choices' => [...self::FACTORY, 'Gastronómico'],
            'disabled_choices' => ['Partner', 'Mayorista', 'Gastronómico'],
        ]])->assertOk()->assertJsonPath('data.options.disabled_choices', ['Partner', 'Mayorista']);

        // Renombrar y borrar la propia: sí; sin disabled_choices en el pedido, se conservan.
        $this->putJson($url, ['options' => ['choices' => [...self::FACTORY, 'Gastronomía']]])->assertOk()
            ->assertJsonPath('data.options.disabled_choices', ['Partner', 'Mayorista']);
        $this->putJson($url, ['options' => ['choices' => self::FACTORY, 'disabled_choices' => []]])->assertOk()
            ->assertJsonPath('data.options.choices', self::FACTORY)
            ->assertJsonPath('data.options.disabled_choices', []);
    }

    public function test_migration_replaces_provisional_choices_and_takes_columns_permission_from_member(): void
    {
        $tenant = $this->createTenantWithRoles('Staging '.uniqid());
        $field = $this->tipoCliente($tenant);
        $field->update(['options' => ['choices' => ['Particular', 'Empresa', 'Revendedor']]]);
        Contact::create(['tenant_id' => $tenant->id, 'name' => 'A', 'source' => 'manual', 'custom_data' => ['tipo_cliente' => 'Empresa']]);
        $member = Role::where('name', 'Member')->where('tenant_id', $tenant->id)->first() ?? Role::where('name', 'Member')->firstOrFail();
        $member->givePermissionTo('contacts.customize_columns');

        $migration = require database_path('migrations/2026_12_23_100000_tipo_cliente_factory_choices_and_columns_permission.php');
        $migration->up();
        $migration->up(); // idempotente

        $this->assertSame([...self::FACTORY, 'Empresa'], $field->fresh()->options['choices']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertFalse($member->fresh()->hasPermissionTo('contacts.customize_columns'));
        $this->assertTrue(Role::where('name', 'Admin')->first()->hasPermissionTo('contacts.customize_columns'));
    }

    /** Caso Pampa y Novillo (21): select con un typo, el fijo restaurado ya tiene sus opciones. */
    public function test_merge_select_with_typo_fix_keeps_every_choice(): void
    {
        $tenant = $this->createTenantWithRoles('Pampa '.uniqid());
        ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'tipo_cliente')->forceDelete();
        ContactField::create(['tenant_id' => $tenant->id, 'key' => 'tipo_cliente', 'label' => 'Tipo cliente', 'type' => 'select', 'display_order' => 0,
            'options' => ['choices' => ['Consumidor Final', 'Tienda Nube', 'Gastronómico']]])->delete();
        ContactField::create(['tenant_id' => $tenant->id, 'key' => 'tipo_de_client', 'label' => 'Tipo de client', 'type' => 'select', 'display_order' => 9,
            'options' => ['choices' => ['Tienda Nube', 'Gstronómico', 'Consumidor Final'], 'choice_colors' => ['Gstronómico' => '#fbff1a']]]);
        ContactField::ensureFixedFor($tenant->id);
        $tienda = $this->contact($tenant, ['tipo_de_client' => 'Tienda Nube']);
        $final = $this->contact($tenant, ['tipo_de_client' => 'Consumidor Final']);
        $kept = $this->contact($tenant, ['tipo_de_client' => 'Consumidor Final', 'tipo_cliente' => 'Tienda Nube']);
        $args = ['tenant' => $tenant->id, 'from' => 'tipo_de_client', 'to' => 'tipo_cliente', '--map' => ['Gstronómico=>Gastronómico']];

        $this->artisan('contacts:merge-field-into-fixed', $args)
            ->expectsOutputToContain('Contactos que se actualizan: 2 de 3')
            ->assertSuccessful();
        $this->assertArrayNotHasKey('tipo_cliente', $tienda->fresh()->custom_data);

        $this->artisan('contacts:merge-field-into-fixed', [...$args, '--apply' => true])->assertSuccessful();
        $this->assertSame('Tienda Nube', $tienda->fresh()->custom_data['tipo_cliente']);
        $this->assertSame('Consumidor Final', $final->fresh()->custom_data['tipo_cliente']);
        $this->assertSame('Tienda Nube', $kept->fresh()->custom_data['tipo_cliente'], 'no pisa');
        $choices = $this->tipoCliente($tenant)->options['choices'];
        $this->assertContains('Gastronómico', $choices);
        $this->assertNotContains('Gstronómico', $choices);
        $this->assertSame(1, count(array_filter($choices, fn ($c) => mb_strtolower($c) === 'consumidor final')));

        // Idempotente: el campo viejo ya está archivado.
        $this->artisan('contacts:merge-field-into-fixed', [...$args, '--apply' => true])->assertSuccessful();
    }

    /** Caso Demo Company (1): texto en minúsculas → opción nueva del tenant; fecha sin valores. */
    public function test_merge_text_into_select_and_empty_date(): void
    {
        $tenant = $this->createTenantWithRoles('Demo '.uniqid());
        ContactField::create(['tenant_id' => $tenant->id, 'key' => 'tipo_de_client', 'label' => 'Tipo de client', 'type' => 'text', 'display_order' => 9]);
        ContactField::create(['tenant_id' => $tenant->id, 'key' => 'fecha_de_nacimiento', 'label' => 'Fecha de nacimiento', 'type' => 'date', 'display_order' => 10]);
        $a = $this->contact($tenant, ['tipo_de_client' => 'tienda nube']);

        $this->artisan('contacts:merge-field-into-fixed', ['tenant' => $tenant->id, 'from' => 'tipo_de_client', 'to' => 'tipo_cliente', '--map' => ['tienda nube=>Tienda Nube'], '--apply' => true])->assertSuccessful();
        $this->artisan('contacts:merge-field-into-fixed', ['tenant' => $tenant->id, 'from' => 'fecha_de_nacimiento', 'to' => 'cumpleanos', '--apply' => true])->assertSuccessful();

        $this->assertSame('Tienda Nube', $a->fresh()->custom_data['tipo_cliente']);
        $this->assertSame([...self::FACTORY, 'Tienda Nube'], $this->tipoCliente($tenant)->options['choices']);
        $this->assertSame(0, ContactField::where('tenant_id', $tenant->id)->whereIn('key', ['tipo_de_client', 'fecha_de_nacimiento'])->count(), 'quedan archivados');
    }

    /** Caso Papierttei (42): select → Ciudad (texto con selector). */
    public function test_merge_select_into_city_text(): void
    {
        $tenant = $this->createTenantWithRoles('Papier '.uniqid());
        ContactField::create(['tenant_id' => $tenant->id, 'key' => 'ciudad_2', 'label' => 'Ciudad', 'type' => 'select', 'display_order' => 9,
            'options' => ['choices' => ['Mar del Plata', 'CABA']]]);
        $a = $this->contact($tenant, ['ciudad_2' => 'Mar del Plata']);

        $this->artisan('contacts:merge-field-into-fixed', ['tenant' => $tenant->id, 'from' => 'ciudad_2', 'to' => 'ciudad', '--apply' => true])->assertSuccessful();

        $this->assertSame('Mar del Plata', $a->fresh()->custom_data['ciudad']);
        $this->assertSame(['picker' => 'city'], ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'ciudad')->first()->options);
    }

    public function test_prune_demo_keeps_the_valuable_contacts_and_leaves_no_orphans(): void
    {
        [$owner, $tenant] = $this->owner();
        $channel = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $owner->id, 'type' => ChannelType::WHATSAPP, 'name' => 'WA', 'status' => 'active']);
        $stage = Pipeline::defaultFor($tenant->id)->stages()->orderBy('sort_order')->firstOrFail();

        $withOpp = $this->contact($tenant, []);
        Opportunity::create(['tenant_id' => $tenant->id, 'contact_id' => $withOpp->id, 'pipeline_stage_id' => $stage->id, 'title' => 'Venta', 'value' => 0, 'currency' => 'ARS', 'last_activity_at' => now()]);
        $withChat = $this->contact($tenant, []);
        $this->chat($tenant, $channel, $withChat, now()->subDay());
        $plain = collect(range(1, 6))->map(fn () => $this->contact($tenant, []));
        // Uno de los que se van: chat viejo con mensajes y una tarea; sin actividad reciente.
        $doomed = $this->contact($tenant, []);
        $oldChat = $this->chat($tenant, $channel, $doomed, now()->subYears(2));
        Task::create(['tenant_id' => $tenant->id, 'contact_id' => $doomed->id, 'conversation_id' => $oldChat->id, 'name' => 'Llamar']);
        DB::table('contacts')->where('id', $doomed->id)->update(['updated_at' => now()->subYears(3)]);
        DB::table('conversations')->where('id', $oldChat->id)->update(['last_message_at' => now()->subYears(2), 'updated_at' => now()->subYears(2)]);

        // 9 contactos: quedan 2 (el del chat reciente y el de la oportunidad más activa). Simulación primero.
        $this->artisan('contacts:prune-demo', ['tenant' => $tenant->id, '--keep' => 2, '--dry-run' => true])
            ->expectsOutputToContain('quedan 2, se borran 7')
            ->assertSuccessful();
        $this->assertSame(9, Contact::where('tenant_id', $tenant->id)->count());
        $this->artisan('contacts:prune-demo', ['tenant' => $tenant->id, '--keep' => 2, '--apply' => true])->assertFailed();

        $this->artisan('contacts:prune-demo', ['tenant' => $tenant->id, '--keep' => 2, '--apply' => true, '--confirm' => $tenant->name])->assertSuccessful();

        $ids = Contact::where('tenant_id', $tenant->id)->pluck('id');
        $this->assertCount(2, $ids);
        $this->assertContains($withOpp->id, $ids);
        $this->assertContains($withChat->id, $ids);
        $this->assertNotContains($doomed->id, $ids, 'menos actividad: se va');
        $this->assertSame(0, Opportunity::withoutGlobalScopes()->where('contact_id', $doomed->id)->count());
        $this->assertSame(0, Task::withoutGlobalScopes()->where('conversation_id', $oldChat->id)->count());
        $this->assertSame(0, Message::withoutGlobalScopes()->whereNull('conversation_id')->count(), 'sin mensajes huérfanos');
        $this->assertSame(0, Message::withoutGlobalScopes()->where('conversation_id', $oldChat->id)->count());
        $this->assertSame(0, Task::withoutGlobalScopes()->where('tenant_id', $tenant->id)->whereNull('contact_id')->count(), 'sin tareas huérfanas');
        $this->assertSame(0, Conversation::withoutGlobalScopes()->where('id', $oldChat->id)->count());

        // Volver a correrlo no borra más.
        $this->artisan('contacts:prune-demo', ['tenant' => $tenant->id, '--keep' => 2, '--apply' => true, '--confirm' => $tenant->name])->assertSuccessful();
        $this->assertSame(2, Contact::where('tenant_id', $tenant->id)->count());
    }

    private function tipoCliente(Tenant $tenant): ContactField
    {
        return ContactField::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('key', 'tipo_cliente')->firstOrFail();
    }

    private function contact(Tenant $tenant, array $customData): Contact
    {
        return Contact::create(['tenant_id' => $tenant->id, 'name' => 'C'.uniqid(), 'source' => 'manual', 'custom_data' => $customData]);
    }

    private function chat(Tenant $tenant, Channel $channel, Contact $contact, $at): Conversation
    {
        $conversation = Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open', 'last_message_at' => $at]);
        Message::create(['tenant_id' => $tenant->id, 'conversation_id' => $conversation->id, 'sender_type' => SenderType::CONTACT,
            'content' => 'hola', 'message_type' => MessageType::Text, 'direction' => MessageDirection::INBOUND]);

        return $conversation;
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
}

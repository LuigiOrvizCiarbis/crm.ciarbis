<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

/**
 * Chats V5.17.0: dato junto al nombre en la lista de chats, por defecto para toda la
 * empresa. Lo pone sólo el Owner (si no lo pone, no hay ninguno); lo del usuario pisa
 * al de la empresa, y "_none" es el "Ninguno" explícito del usuario.
 */
class ChatListCompanyDefaultTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenantWithRoles('Acme '.uniqid());
        $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->owner->assignRole('Owner');

        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Contacto Uno',
            'phone' => '+5491100000001',
            'source' => 'manual',
            'external_id' => 'CONTACT_'.uniqid(),
        ]);
        $contact->forceFill(['custom_data' => ['empresa' => 'Ferretería Norte']])->save();
        $channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp '.uniqid(),
            'status' => 'active',
            'whatsapp_config_id' => WhatsAppConfig::create(['phone_number_id' => 'PHONE_'.uniqid(), 'waba_id' => 'WABA_'.uniqid(), 'bussines_token' => Crypt::encryptString('token')])->id,
        ]);
        $this->receiveInbound(Conversation::create(['tenant_id' => $this->tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']));
    }

    public function test_without_company_default_there_is_none(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson('/api/user')->assertOk()->assertJsonPath('user.tenant.chat_list_extra_field', null);
        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonMissingPath('data.0.contact.custom_data');
    }

    public function test_owner_sets_the_company_default_and_it_applies_to_users_without_their_own(): void
    {
        Sanctum::actingAs($this->owner);

        $this->putJson('/api/workspace/chat-list-extra-field', ['chat_list_extra_field' => 'empresa'])
            ->assertOk()
            ->assertJsonPath('data.chat_list_extra_field', 'empresa');

        $this->assertSame('empresa', $this->tenant->fresh()->chat_list_extra_field);
        $this->getJson('/api/user')->assertOk()->assertJsonPath('user.tenant.chat_list_extra_field', 'empresa');
        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonPath('data.0.contact.custom_data.empresa', 'Ferretería Norte');

        // null = vuelve a no haber ninguno por defecto.
        $this->putJson('/api/workspace/chat-list-extra-field', ['chat_list_extra_field' => null])
            ->assertOk()
            ->assertJsonPath('data.chat_list_extra_field', null);
        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonMissingPath('data.0.contact.custom_data');
    }

    public function test_user_choice_overrides_company_default_and_none_hides_it(): void
    {
        $this->tenant->update(['chat_list_extra_field' => 'empresa']);
        Sanctum::actingAs($this->owner);

        // "Ninguno" explícito del usuario: no viaja custom_data aunque la empresa tenga dato.
        $this->putJson('/api/profile/sidebar', ['chat_list_extra_field' => '_none'])
            ->assertOk()
            ->assertJsonPath('data.preferences.chat_list_extra_field', '_none');
        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonMissingPath('data.0.contact.custom_data');

        // Mail propio: tampoco hace falta custom_data.
        $this->putJson('/api/profile/sidebar', ['chat_list_extra_field' => 'email'])->assertOk();
        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonMissingPath('data.0.contact.custom_data');

        // Sin elección propia vuelve al de la empresa.
        $this->putJson('/api/profile/sidebar', ['chat_list_extra_field' => null])->assertOk();
        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonPath('data.0.contact.custom_data.empresa', 'Ferretería Norte');
    }

    public function test_fixed_contact_field_travels_as_its_own_column(): void
    {
        // "source" es un campo fijo del contacto (columna real): viaja sin custom_data.
        $this->tenant->update(['chat_list_extra_field' => 'source']);
        Sanctum::actingAs($this->owner);

        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonPath('data.0.contact.source', 'manual')
            ->assertJsonMissingPath('data.0.contact.custom_data');
    }

    public function test_only_the_owner_can_set_the_company_default(): void
    {
        $admin = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $admin->assignRole('Admin');
        Sanctum::actingAs($admin);

        $this->putJson('/api/workspace/chat-list-extra-field', ['chat_list_extra_field' => 'empresa'])->assertForbidden();
        $this->assertNull($this->tenant->fresh()->chat_list_extra_field);
    }

    public function test_company_default_is_validated(): void
    {
        Sanctum::actingAs($this->owner);

        $this->putJson('/api/workspace/chat-list-extra-field', ['chat_list_extra_field' => 'Empresa; drop'])->assertUnprocessable();
        $this->putJson('/api/workspace/chat-list-extra-field', ['chat_list_extra_field' => '_none'])->assertUnprocessable();
        $this->putJson('/api/workspace/chat-list-extra-field', [])->assertUnprocessable();
    }
}

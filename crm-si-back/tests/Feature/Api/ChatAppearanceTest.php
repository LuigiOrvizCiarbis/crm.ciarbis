<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\ChatAppearanceRule;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ChatAppearanceTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Tenant} */
    private function userWithRole(string $role, ?Tenant $tenant = null): array
    {
        $tenant ??= $this->createTenantWithRoles('Acme '.uniqid());
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole($role);

        return [$user, $tenant];
    }

    private function channel(Tenant $tenant, User $owner): Channel
    {
        return Channel::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'user_id' => $owner->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp Ventas CABA',
            'status' => 'active',
        ]);
    }

    private function conversation(Tenant $tenant, Channel $channel): Conversation
    {
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Ana', 'source' => 'whatsapp']);

        return Conversation::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            'last_message_at' => now(),
        ]);
    }

    public function test_user_saves_partial_rules_for_several_scopes_and_lists_them_with_tenant_rules(): void
    {
        [$owner, $tenant] = $this->userWithRole('Owner');
        [$member] = $this->userWithRole('Member', $tenant);
        $channel = $this->channel($tenant, $owner);
        $conversation = $this->conversation($tenant, $channel);

        Sanctum::actingAs($owner);
        $this->putJson('/api/chat-appearance', [
            'layer' => 'tenant',
            'scopes' => [['type' => 'general']],
            'appearance' => ['outgoing_bubble' => '#112233', 'background_preset' => 'dots'],
        ])->assertOk();

        Sanctum::actingAs($member);
        $response = $this->putJson('/api/chat-appearance', [
            'layer' => 'user',
            'scopes' => [
                ['type' => 'chat', 'value' => $conversation->id],
                ['type' => 'channel', 'value' => (string) $channel->id],
                ['type' => 'view', 'value' => 'priority'],
            ],
            'appearance' => ['incoming_bubble' => '#ABCDEF'],
        ])->assertOk();

        $rules = collect($response->json('data'));
        $this->assertCount(4, $rules);
        $chatRule = $rules->firstWhere('scope_type', 'chat');
        $this->assertSame('user', $chatRule['layer']);
        $this->assertSame((string) $conversation->id, $chatRule['scope_value']);
        // Sólo la propiedad enviada: el resto queda para el alcance siguiente.
        $this->assertSame('#abcdef', $chatRule['incoming_bubble']);
        $this->assertNull($chatRule['outgoing_bubble']);
        $this->assertNull($chatRule['background_preset']);

        $general = $rules->firstWhere('scope_type', 'general');
        $this->assertSame('tenant', $general['layer']);
        $this->assertNull($general['scope_value']);
        $this->assertSame('#112233', $general['outgoing_bubble']);

        // Una segunda edición del mismo alcance actualiza la misma fila y conserva lo que no se mandó.
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user',
            'scopes' => [['type' => 'chat', 'value' => $conversation->id]],
            'appearance' => ['outgoing_bubble' => '#000000'],
        ])->assertOk();

        $stored = ChatAppearanceRule::withoutGlobalScopes()
            ->where('user_id', $member->id)->where('scope_type', 'chat')->get();
        $this->assertCount(1, $stored);
        $this->assertSame('#abcdef', $stored->first()->incoming_bubble);
        $this->assertSame('#000000', $stored->first()->outgoing_bubble);

        $this->getJson('/api/chat-appearance')
            ->assertOk()
            ->assertJsonPath('meta.can_manage_tenant', false)
            ->assertJsonCount(4, 'data');
    }

    public function test_users_do_not_see_other_users_rules(): void
    {
        [$first, $tenant] = $this->userWithRole('Member');
        [$second] = $this->userWithRole('Member', $tenant);

        Sanctum::actingAs($first);
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user',
            'scopes' => [['type' => 'general']],
            'appearance' => ['background_color' => '#101010'],
        ])->assertOk();

        Sanctum::actingAs($second);
        $this->getJson('/api/chat-appearance')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_only_owner_or_admin_can_write_the_tenant_layer(): void
    {
        [$member, $tenant] = $this->userWithRole('Member');
        [$admin] = $this->userWithRole('Admin', $tenant);

        Sanctum::actingAs($member);
        $payload = [
            'layer' => 'tenant',
            'scopes' => [['type' => 'general']],
            'appearance' => ['outgoing_bubble' => '#112233'],
        ];
        $this->putJson('/api/chat-appearance', $payload)->assertForbidden();
        $this->postJson('/api/chat-appearance/reset', ['layer' => 'tenant', 'scopes' => [['type' => 'general']]])->assertForbidden();
        $this->assertSame(0, ChatAppearanceRule::withoutGlobalScopes()->count());

        Sanctum::actingAs($admin);
        $this->getJson('/api/chat-appearance')->assertOk()->assertJsonPath('meta.can_manage_tenant', true);
        $this->putJson('/api/chat-appearance', $payload)->assertOk();
        $this->assertSame(1, ChatAppearanceRule::withoutGlobalScopes()->whereNull('user_id')->count());

        // El operador no puede borrar la de la empresa, pero sí la ve.
        Sanctum::actingAs($member);
        $this->getJson('/api/chat-appearance')->assertOk()->assertJsonPath('data.0.layer', 'tenant');
    }

    public function test_values_are_validated(): void
    {
        [$member] = $this->userWithRole('Member');
        Sanctum::actingAs($member);

        $base = ['layer' => 'user', 'scopes' => [['type' => 'general']]];
        $this->putJson('/api/chat-appearance', [...$base, 'appearance' => ['outgoing_bubble' => 'red']])->assertUnprocessable();
        $this->putJson('/api/chat-appearance', [...$base, 'appearance' => ['outgoing_bubble' => '#12345']])->assertUnprocessable();
        $this->putJson('/api/chat-appearance', [...$base, 'appearance' => ['background_color' => '#12345g']])->assertUnprocessable();
        $this->putJson('/api/chat-appearance', [...$base, 'appearance' => ['background_preset' => 'beach']])->assertUnprocessable();
        $this->putJson('/api/chat-appearance', [...$base, 'appearance' => ['background_image_path' => '../.env']])->assertUnprocessable();
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'scopes' => [['type' => 'view', 'value' => 'review']], 'appearance' => ['outgoing_bubble' => '#123456'],
        ])->assertUnprocessable();
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'scopes' => [['type' => 'chat']], 'appearance' => ['outgoing_bubble' => '#123456'],
        ])->assertUnprocessable();

        $this->assertSame(0, ChatAppearanceRule::withoutGlobalScopes()->count());
    }

    public function test_chats_and_channels_of_another_tenant_are_rejected_and_rules_stay_isolated(): void
    {
        [$owner, $tenant] = $this->userWithRole('Owner');
        [$otherOwner, $otherTenant] = $this->userWithRole('Owner');
        $foreignChannel = $this->channel($otherTenant, $otherOwner);
        $foreignConversation = $this->conversation($otherTenant, $foreignChannel);

        Sanctum::actingAs($owner);
        foreach ([['type' => 'chat', 'value' => $foreignConversation->id], ['type' => 'channel', 'value' => $foreignChannel->id]] as $scope) {
            $this->putJson('/api/chat-appearance', [
                'layer' => 'user', 'scopes' => [$scope], 'appearance' => ['outgoing_bubble' => '#123456'],
            ])->assertUnprocessable();
        }

        $this->putJson('/api/chat-appearance', [
            'layer' => 'tenant', 'scopes' => [['type' => 'general']], 'appearance' => ['outgoing_bubble' => '#123456'],
        ])->assertOk();

        Sanctum::actingAs($otherOwner);
        $this->getJson('/api/chat-appearance')->assertOk()->assertJsonCount(0, 'data');
        // Restablecer en el otro tenant no toca la regla de este.
        $this->postJson('/api/chat-appearance/reset', ['layer' => 'tenant', 'scopes' => [['type' => 'general']]])->assertOk();
        $this->assertSame(1, ChatAppearanceRule::withoutGlobalScopes()->where('tenant_id', $tenant->id)->count());
    }

    public function test_reset_removes_only_the_chosen_scopes_of_the_chosen_layer(): void
    {
        [$owner] = $this->userWithRole('Owner');
        Sanctum::actingAs($owner);

        foreach (['tenant', 'user'] as $layer) {
            $this->putJson('/api/chat-appearance', [
                'layer' => $layer,
                'scopes' => [['type' => 'general'], ['type' => 'view', 'value' => 'inbox']],
                'appearance' => ['background_color' => '#202020'],
            ])->assertOk();
        }

        $this->postJson('/api/chat-appearance/reset', [
            'layer' => 'user', 'scopes' => [['type' => 'view', 'value' => 'inbox']],
        ])->assertOk()->assertJsonCount(3, 'data');

        $this->assertSame(0, ChatAppearanceRule::withoutGlobalScopes()
            ->where('user_id', $owner->id)->where('scope_type', 'view')->count());
        $this->assertSame(1, ChatAppearanceRule::withoutGlobalScopes()
            ->whereNull('user_id')->where('scope_type', 'view')->count());

        // Dejar todas las propiedades en null equivale a restablecer.
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'scopes' => [['type' => 'general']], 'appearance' => ['background_color' => null],
        ])->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_rules_are_kept_per_theme_and_reset_only_touches_that_theme(): void
    {
        [$owner] = $this->userWithRole('Owner');
        Sanctum::actingAs($owner);

        // Sin tema (clientes viejos) se guarda para claro.
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'scopes' => [['type' => 'general']],
            'appearance' => ['background_color' => '#eee7dd'],
        ])->assertOk()->assertJsonPath('data.0.theme', 'light');

        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'theme' => 'dark', 'scopes' => [['type' => 'general']],
            'appearance' => ['background_color' => '#111827'],
        ])->assertOk()->assertJsonCount(2, 'data');

        $rules = ChatAppearanceRule::withoutGlobalScopes()->where('user_id', $owner->id)->pluck('background_color', 'theme');
        $this->assertSame('#eee7dd', $rules['light']);
        $this->assertSame('#111827', $rules['dark']);

        $this->postJson('/api/chat-appearance/reset', [
            'layer' => 'user', 'theme' => 'dark', 'scopes' => [['type' => 'general']],
        ])->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.theme', 'light');

        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'theme' => 'sepia', 'scopes' => [['type' => 'general']],
            'appearance' => ['background_color' => '#111827'],
        ])->assertUnprocessable()->assertJsonValidationErrors('theme');
    }

    public function test_uploaded_background_is_stored_per_tenant_and_only_own_paths_are_accepted(): void
    {
        Storage::fake('public');
        [$member, $tenant] = $this->userWithRole('Member');
        [$other, $otherTenant] = $this->userWithRole('Member');
        Sanctum::actingAs($member);

        $this->postJson('/api/chat-appearance/images', ['image' => UploadedFile::fake()->create('fondo.gif', 10, 'image/gif')])
            ->assertUnprocessable();
        $this->postJson('/api/chat-appearance/images', ['image' => UploadedFile::fake()->image('grande.jpg')->size(3000)])
            ->assertUnprocessable();

        $path = $this->postJson('/api/chat-appearance/images', ['image' => UploadedFile::fake()->image('fondo.png', 800, 600)])
            ->assertCreated()
            ->json('data.path');
        $this->assertStringStartsWith("chat-backgrounds/{$tenant->id}/", $path);
        Storage::disk('public')->assertExists($path);

        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'scopes' => [['type' => 'general']], 'appearance' => ['background_image_path' => $path, 'background_preset' => null],
        ])->assertOk()
            ->assertJsonPath('data.0.background_image_path', $path)
            ->assertJsonPath('data.0.background_preset', null);
        $this->assertStringEndsWith('/storage/'.$path, ChatAppearanceRule::withoutGlobalScopes()->first()->toApi()['background_image_url']);

        // Elegir un prediseñado reemplaza la imagen y la borra del disco si ya no la usa nadie.
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'scopes' => [['type' => 'general']], 'appearance' => ['background_preset' => 'waves', 'background_image_path' => null],
        ])->assertOk()->assertJsonPath('data.0.background_preset', 'waves');
        Storage::disk('public')->assertMissing($path);

        // Una imagen de otro tenant no se puede usar.
        Sanctum::actingAs($other);
        $foreign = $this->postJson('/api/chat-appearance/images', ['image' => UploadedFile::fake()->image('otro.webp', 100, 100)])
            ->assertCreated()->json('data.path');
        $this->assertStringStartsWith("chat-backgrounds/{$otherTenant->id}/", $foreign);
        Sanctum::actingAs($member);
        $this->putJson('/api/chat-appearance', [
            'layer' => 'user', 'scopes' => [['type' => 'general']], 'appearance' => ['background_image_path' => $foreign],
        ])->assertUnprocessable();
    }
}

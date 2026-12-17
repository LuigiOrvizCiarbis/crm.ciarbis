<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\TemplateCategory;
use App\Enums\TemplateStatus;
use App\Enums\UserRole;
use App\Models\Channel;
use App\Models\MediaAsset;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use App\Services\WhatsAppTemplateService;
use App\Support\PermissionCatalog;
use App\Support\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class WhatsAppTemplateCreationTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_can_create_a_named_template_and_it_is_persisted_as_pending(): void
    {
        [$user, $channel] = $this->context();
        Http::fake([
            'https://graph.facebook.com/*/waba-test/message_templates' => Http::response([
                'id' => 'meta-template-1', 'status' => 'PENDING', 'category' => 'UTILITY',
            ], 200),
        ]);
        Sanctum::actingAs($user);

        $response = $this->postJson("/api/channels/{$channel->id}/templates", [
            'name' => 'order_ready',
            'language' => 'es_AR',
            'category' => 'UTILITY',
            'parameter_format' => 'named',
            'components' => [[
                'type' => 'BODY',
                'text' => 'Hola {{nombre}}, tu pedido está listo.',
                'example' => ['body_text_named_params' => [['param_name' => 'nombre', 'example' => 'Ana']]],
            ]],
        ]);

        $response->assertCreated()->assertJsonPath('status', 'PENDING');
        $this->assertDatabaseHas('whatsapp_templates', [
            'whatsapp_config_id' => $channel->whatsapp_config_id,
            'external_id' => 'meta-template-1',
            'status' => 'PENDING',
        ]);
    }

    public function test_template_creation_requires_examples_for_named_variables(): void
    {
        [$user, $channel] = $this->context();
        Sanctum::actingAs($user);

        $this->postJson("/api/channels/{$channel->id}/templates", [
            'name' => 'order_ready', 'language' => 'es_AR', 'category' => 'UTILITY',
            'components' => [['type' => 'BODY', 'text' => 'Hola {{nombre}}']],
        ])->assertStatus(422);
    }

    public function test_marketing_template_with_only_a_catalog_button_is_sent_to_meta_with_its_fixed_text(): void
    {
        [$user, $channel] = $this->context();
        Http::fake(['https://graph.facebook.com/*/waba-test/message_templates' => Http::response(['id' => 'meta-catalog', 'status' => 'PENDING', 'category' => 'MARKETING'])]);
        Sanctum::actingAs($user);

        $this->postJson("/api/channels/{$channel->id}/templates", $this->catalogTemplate('MARKETING'))->assertCreated();

        // Meta rechaza otro texto en el botón de catálogo: se manda siempre el suyo.
        Http::assertSent(fn ($request) => $request['components'][1]['buttons'] === [['type' => 'CATALOG', 'text' => 'View catalog']]);
    }

    public function test_catalog_button_must_be_alone_in_a_marketing_template_without_header(): void
    {
        [$user, $channel] = $this->context();
        Http::fake();
        Sanctum::actingAs($user);

        $utility = $this->catalogTemplate('UTILITY');
        $withOtherButton = $this->catalogTemplate('MARKETING');
        $withOtherButton['components'][1]['buttons'][] = ['type' => 'URL', 'text' => 'Ver la web', 'url' => 'https://www.taquitoygambeta.com'];
        $withHeader = $this->catalogTemplate('MARKETING');
        array_unshift($withHeader['components'], ['type' => 'HEADER', 'format' => 'TEXT', 'text' => 'Novedades']);

        foreach ([$utility, $withOtherButton, $withHeader] as $payload) {
            $this->postJson("/api/channels/{$channel->id}/templates", $payload)->assertStatus(422);
        }
        Http::assertNothingSent();
    }

    private function catalogTemplate(string $category): array
    {
        return [
            'name' => 'novedades_catalogo', 'language' => 'es_AR', 'category' => $category,
            'components' => [
                ['type' => 'BODY', 'text' => 'Llegaron camisetas nuevas. Mirá el catálogo.'],
                ['type' => 'BUTTONS', 'buttons' => [['type' => 'CATALOG', 'text' => 'Ver catálogo']]],
            ],
        ];
    }

    public function test_header_example_can_come_from_a_workspace_file_but_not_from_another_tenant(): void
    {
        [$user, $channel] = $this->context();
        config(['services.facebook.app_id' => 'app-1']);
        Storage::fake('public');
        Storage::disk('public')->put('media-assets/portada.png', 'png-bytes');
        $asset = MediaAsset::create(['tenant_id' => $channel->tenant_id, 'name' => 'portada.png', 'path' => 'media-assets/portada.png', 'mime_type' => 'image/png', 'size' => 9]);
        $foreign = MediaAsset::create(['tenant_id' => Tenant::create(['name' => 'Otra'])->id, 'name' => 'x.png', 'path' => 'media-assets/portada.png', 'mime_type' => 'image/png', 'size' => 9]);
        Http::fake([
            'https://graph.facebook.com/*/app-1/uploads' => Http::response(['id' => 'upload:1']),
            'https://graph.facebook.com/*/upload:1' => Http::response(['h' => '4::handle']),
        ]);
        Sanctum::actingAs($user);

        $this->postJson("/api/channels/{$channel->id}/templates/media", ['media_asset_id' => $foreign->id])->assertUnprocessable();
        $this->postJson("/api/channels/{$channel->id}/templates/media", ['media_asset_id' => $asset->id])
            ->assertCreated()->assertJsonPath('header_handle', '4::handle');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/app-1/uploads')
            && $request['file_type'] === 'image/png' && $request['file_length'] === 9);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/upload:1') && $request->body() === 'png-bytes');
    }

    public function test_uploaded_header_file_becomes_the_template_default_header(): void
    {
        [$user, $channel] = $this->context();
        config(['services.facebook.app_id' => 'app-1']);
        Storage::fake('public');
        Http::fake([
            'https://graph.facebook.com/*/app-1/uploads' => Http::response(['id' => 'upload:1']),
            'https://graph.facebook.com/*/upload:1' => Http::response(['h' => '4::handle']),
            'https://graph.facebook.com/*/waba-test/message_templates' => Http::response(['id' => 'meta-promo', 'status' => 'APPROVED', 'category' => 'MARKETING']),
        ]);
        $foreign = MediaAsset::create(['tenant_id' => Tenant::create(['name' => 'Otra'])->id, 'name' => 'x.png', 'path' => 'media-assets/x.png', 'mime_type' => 'image/png', 'size' => 9]);
        Sanctum::actingAs($user);

        $assetId = $this->postJson("/api/channels/{$channel->id}/templates/media", ['file' => UploadedFile::fake()->create('promo.png', 10, 'image/png')])
            ->assertCreated()
            ->json('media_asset_id');
        $asset = MediaAsset::findOrFail($assetId);
        $this->assertSame(MediaAsset::PURPOSE_TEMPLATE_HEADER, $asset->purpose);
        Storage::disk('public')->assertExists($asset->path);

        $payload = [
            'name' => 'promo', 'language' => 'es_AR', 'category' => 'MARKETING',
            'components' => [
                ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => ['4::handle']]],
                ['type' => 'BODY', 'text' => 'Llegó la promo.'],
            ],
        ];
        $this->postJson("/api/channels/{$channel->id}/templates", [...$payload, 'header_media_asset_id' => $foreign->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['header_media_asset_id']);
        $this->postJson("/api/channels/{$channel->id}/templates", [...$payload, 'header_media_asset_id' => $assetId])->assertCreated();

        $this->getJson("/api/channels/{$channel->id}/templates")
            ->assertOk()
            ->assertJsonPath('0.default_header_asset_id', $assetId)
            ->assertJsonMissingPath('0.header_media_asset_id');
    }

    public function test_header_example_from_a_url_is_kept_as_the_template_default_header(): void
    {
        [$user, $channel] = $this->context();
        config(['services.facebook.app_id' => 'app-1']);
        Storage::fake('public');
        // IP pública literal: PublicUrlGuard no necesita DNS real.
        Http::fake([
            'https://93.184.216.34/promo.png' => Http::response('png-bytes', 200, ['Content-Type' => 'image/png']),
            'https://93.184.216.34/pagina' => Http::response('<html>', 200, ['Content-Type' => 'text/html']),
            'https://graph.facebook.com/*/app-1/uploads' => Http::response(['id' => 'upload:1']),
            'https://graph.facebook.com/*/upload:1' => Http::response(['h' => '4::handle']),
        ]);
        Sanctum::actingAs($user);

        $this->postJson("/api/channels/{$channel->id}/templates/media", ['url' => 'https://93.184.216.34/pagina'])->assertUnprocessable();
        $assetId = $this->postJson("/api/channels/{$channel->id}/templates/media", ['url' => 'https://93.184.216.34/promo.png'])
            ->assertCreated()
            ->assertJsonPath('header_handle', '4::handle')
            ->json('media_asset_id');

        $asset = MediaAsset::findOrFail($assetId);
        $this->assertSame(['promo.png', 'image/png', MediaAsset::PURPOSE_TEMPLATE_HEADER], [$asset->name, $asset->mime_type, $asset->purpose]);
        $this->assertSame('png-bytes', Storage::disk('public')->get($asset->path));
    }

    public function test_sync_keeps_the_meta_header_example_as_the_default_header_of_templates_without_one(): void
    {
        [$user, $channel] = $this->context();
        Storage::fake('public');
        $imageHeader = fn (string $url) => [['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => [$url]]], ['type' => 'BODY', 'text' => 'Promo']];
        Http::fake([
            'https://graph.facebook.com/*/waba-test/message_templates*' => Http::response(['data' => [
                ['id' => 'meta-promo', 'name' => 'promo', 'language' => 'es_AR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => $imageHeader('https://scontent.whatsapp.net/promo.jpg')],
                ['id' => 'meta-flyer', 'name' => 'flyer', 'language' => 'es_AR', 'status' => 'APPROVED', 'category' => 'MARKETING', 'components' => $imageHeader('https://scontent.whatsapp.net/vencido')],
            ]]),
            'https://scontent.whatsapp.net/promo.jpg' => Http::response('jpg-bytes', 200, ['Content-Type' => 'image/jpeg']),
            'https://scontent.whatsapp.net/vencido' => Http::response('URL signature expired', 403, ['Content-Type' => 'text/plain']),
        ]);
        Sanctum::actingAs($user);

        $this->postJson("/api/channels/{$channel->id}/templates/sync")->assertOk();
        $this->postJson("/api/channels/{$channel->id}/templates/sync")->assertOk();

        $templates = collect($this->getJson("/api/channels/{$channel->id}/templates")->assertOk()->json())->keyBy('name');
        $this->assertNull($templates['flyer']['default_header_asset_id']);
        $asset = MediaAsset::findOrFail($templates['promo']['default_header_asset_id']);
        $this->assertSame(['promo.jpg', 'image/jpeg', MediaAsset::PURPOSE_TEMPLATE_HEADER], [$asset->name, $asset->mime_type, $asset->purpose]);
        $this->assertSame('jpg-bytes', Storage::disk('public')->get($asset->path));
        $this->assertCount(1, Http::recorded(fn ($request) => $request->url() === 'https://scontent.whatsapp.net/promo.jpg'));
    }

    public function test_meta_creation_error_includes_the_specific_user_message(): void
    {
        [$user, $channel] = $this->context();
        Http::fake([
            'https://graph.facebook.com/*/waba-test/message_templates' => Http::response([
                'error' => [
                    'message' => 'Invalid parameter',
                    'error_user_msg' => 'New Spanish (ARG) content cannot be added while the existing content is being deleted.',
                ],
            ], 400),
        ]);

        try {
            app(WhatsAppTemplateService::class)->createTemplate($channel->whatsappConfig, $user->tenant_id, [
                'name' => 'invoice_test',
                'language' => 'es_AR',
                'category' => 'UTILITY',
                'components' => [['type' => 'BODY', 'text' => 'Hola']],
            ]);
            $this->fail('La creación debía fallar.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('New Spanish (ARG) content cannot be added', $exception->getMessage());
            $this->assertStringNotContainsString('Invalid parameter', $exception->getMessage());
        }
    }

    public function test_member_can_list_templates_for_a_channel_they_own_without_channel_permission(): void
    {
        [$owner, $channel] = $this->context();
        $member = User::factory()->create(['tenant_id' => $owner->tenant_id, 'role' => UserRole::EMPLOYEE]);
        $member->assignRole('Member');
        $channel->update(['user_id' => $member->id]);
        WhatsAppTemplate::create([
            'tenant_id' => $owner->tenant_id,
            'whatsapp_config_id' => $channel->whatsapp_config_id,
            'external_id' => 'meta-member-template',
            'name' => 'member_visible',
            'language' => 'es_AR',
            'category' => TemplateCategory::Utility,
            'status' => TemplateStatus::Approved,
            'components' => [['type' => 'BODY', 'text' => 'Hola']],
        ]);

        Sanctum::actingAs($member);

        $this->getJson("/api/channels/{$channel->id}/templates")
            ->assertOk()
            ->assertJsonPath('0.name', 'member_visible');
    }

    /** @return array{0: User, 1: Channel} */
    private function context(): array
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        foreach (PermissionCatalog::all() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $registrar->forgetCachedPermissions();
        $tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        app(RoleProvisioner::class)->provisionDefaultRoles($tenant);
        $registrar->setPermissionsTeamId($tenant->id);
        $user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);
        $user->assignRole('Owner');
        $config = WhatsAppConfig::create([
            'phone_number_id' => '123456789', 'display_phone_number' => '+54 9 11 0000-0000',
            'waba_id' => 'waba-test', 'bussines_token' => Crypt::encryptString('test-token'),
        ]);

        return [$user, Channel::create([
            'tenant_id' => $tenant->id, 'user_id' => $user->id, 'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp', 'status' => 'active', 'whatsapp_config_id' => $config->id,
        ])];
    }
}

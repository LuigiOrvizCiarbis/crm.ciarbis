<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\ContactFieldType;
use App\Enums\UserRole;
use App\Models\AdReferral;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Embudo con «Sin etapa», etiquetas, anuncios y campos custom de Métricas:
 * todos responden a los filtros del encabezado, fecha incluida.
 */
class DashboardBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $seller;

    private Channel $whatsapp;

    private Channel $instagram;

    private PipelineStage $firstStage;

    private Pipeline $pipeline;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenantWithRoles();
        $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::ADMIN]);
        $this->owner->assignRole('Owner');
        $this->seller = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::ADMIN]);

        $this->whatsapp = $this->channel(ChannelType::WHATSAPP, 'WhatsApp');
        $this->instagram = $this->channel(ChannelType::INSTAGRAM, 'Instagram');

        $this->pipeline = Pipeline::defaultFor($this->tenant->id);
        $this->firstStage = PipelineStage::withoutGlobalScopes()
            ->where('pipeline_id', $this->pipeline->id)
            ->orderBy('sort_order')
            ->firstOrFail();

        Sanctum::actingAs($this->owner);
    }

    public function test_funnel_adds_without_stage_row_and_follows_date_and_filters(): void
    {
        $chat = $this->conversation($this->whatsapp, now());
        $this->opportunity($this->firstStage->id, now(), $chat, $this->seller);
        $this->opportunity($this->firstStage->id, now(), null, $this->owner);
        $this->opportunity(null, now(), null, $this->seller);
        // Del año pasado: queda fuera de «este mes».
        $this->opportunity(null, now()->subYear(), null, $this->seller);

        $group = collect($this->metrics()->json('funnel'))->firstWhere('pipeline_id', $this->pipeline->id);
        $first = collect($group['stages'])->firstWhere('id', $this->firstStage->id);

        $this->assertSame(3, $group['total']);
        $this->assertSame(2, $first['count']);
        $this->assertEquals(66.7, $first['percent']);
        $this->assertSame(1, $group['without_stage']['count']);
        $this->assertEquals(33.3, $group['without_stage']['percent']);

        // Vendedor: sólo las suyas.
        $group = collect($this->metrics(['owner' => $this->seller->id])->json('funnel'))->firstWhere('pipeline_id', $this->pipeline->id);
        $this->assertSame(2, $group['total']);

        // Canal: sólo la que vino por WhatsApp.
        $group = collect($this->metrics(['canal' => $this->instagram->id])->json('funnel'))->firstWhere('pipeline_id', $this->pipeline->id);
        $this->assertSame(0, $group['total']);

        // Año pasado: aparece la vieja sin etapa.
        $lastYear = now()->subYear();
        $group = collect($this->metrics([
            'periodo' => 'personalizado',
            'desde' => $lastYear->copy()->startOfMonth()->toDateString(),
            'hasta' => $lastYear->copy()->endOfMonth()->toDateString(),
        ])->json('funnel'))->firstWhere('pipeline_id', $this->pipeline->id);
        $this->assertSame(1, $group['total']);
        $this->assertSame(1, $group['without_stage']['count']);
    }

    public function test_tags_count_chats_and_opportunities_with_percent_ignoring_tag_filter(): void
    {
        $vip = Tag::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'slug' => 'vip', 'color' => '#ff0000']);
        $mayorista = Tag::create(['tenant_id' => $this->tenant->id, 'name' => 'Mayorista', 'slug' => 'mayorista', 'color' => '#00ff00']);

        $tagged = $this->conversation($this->whatsapp, now());
        $tagged->tags()->attach([$vip->id, $mayorista->id], ['tenant_id' => $this->tenant->id]);
        $this->conversation($this->whatsapp, now())->tags()->attach($vip->id, ['tenant_id' => $this->tenant->id]);
        $this->conversation($this->instagram, now());
        $this->conversation($this->whatsapp, now()->subYear())->tags()->attach($mayorista->id, ['tenant_id' => $this->tenant->id]);

        // Una por su conversación y otra con la etiqueta propia: las dos cuentan.
        $this->opportunity($this->firstStage->id, now(), $tagged, $this->owner);
        $this->opportunity($this->firstStage->id, now(), null, $this->owner)->tags()->attach($vip->id, ['tenant_id' => $this->tenant->id]);

        $tags = $this->metrics(['etiqueta' => $mayorista->id])->json('tags');

        $this->assertSame(3, $tags['conversations']['total']);
        $this->assertSame(['VIP', 'Mayorista'], array_column($tags['conversations']['rows'], 'name'));
        $this->assertSame([2, 1], array_column($tags['conversations']['rows'], 'count'));
        $this->assertEquals([66.7, 33.3], array_column($tags['conversations']['rows'], 'percent'));

        $vipOpportunities = collect($tags['opportunities']['rows'])->firstWhere('name', 'VIP');
        $this->assertSame(2, $tags['opportunities']['total']);
        $this->assertSame(2, $vipOpportunities['count']);
        $this->assertEquals(100.0, $vipOpportunities['percent']);

        // El canal sí se respeta.
        $tags = $this->metrics(['canal' => $this->instagram->id])->json('tags');
        $this->assertSame(1, $tags['conversations']['total']);
        $this->assertSame([], $tags['conversations']['rows']);
    }

    public function test_ads_group_chats_by_ad_and_respect_channel_and_date(): void
    {
        $this->referral($this->conversation($this->whatsapp, now()), 'ad-1', 'Promo verano', now());
        $this->referral($this->conversation($this->whatsapp, now()), 'ad-1', 'Promo verano', now());
        $this->referral($this->conversation($this->instagram, now()), 'ad-2', 'Liquidación', now());
        $this->referral($this->conversation($this->whatsapp, now()->subYear()), 'ad-3', 'Viejo', now()->subYear());

        $ads = $this->metrics()->json('ads');

        $this->assertSame(3, $ads['total']);
        $this->assertSame(['ad-1', 'ad-2'], array_column($ads['rows'], 'ad_id'));
        $this->assertSame('Promo verano', $ads['rows'][0]['headline']);
        $this->assertSame([2, 1], array_column($ads['rows'], 'count'));
        $this->assertEquals([66.7, 33.3], array_column($ads['rows'], 'percent'));

        $ads = $this->metrics(['canal' => $this->instagram->id])->json('ads');
        $this->assertSame(1, $ads['total']);
        $this->assertSame(['ad-2'], array_column($ads['rows'], 'ad_id'));
    }

    public function test_custom_fields_count_each_choice_with_percent(): void
    {
        ContactField::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->forceDelete(); // tenant sin los campos fijos
        ContactField::create([
            'tenant_id' => $this->tenant->id,
            'key' => 'tipo_cliente',
            'label' => 'Tipos de clientes',
            'type' => ContactFieldType::Select,
            'options' => ['choices' => ['Mayorista', 'Minorista']],
            'display_order' => 1,
        ]);
        ContactField::create([
            'tenant_id' => $this->tenant->id,
            'key' => 'notas',
            'label' => 'Notas',
            'type' => ContactFieldType::Text,
            'display_order' => 2,
        ]);

        $this->contact(['tipo_cliente' => 'Mayorista']);
        $this->contact(['tipo_cliente' => 'Mayorista']);
        $this->contact(['tipo_cliente' => 'Minorista']);
        $this->contact([]);
        $this->contact(['tipo_cliente' => 'Minorista'], now()->subYear());

        $fields = $this->metrics()->json('custom_fields');

        $this->assertCount(1, $fields);
        $this->assertSame('Tipos de clientes', $fields[0]['label']);
        $this->assertSame(4, $fields[0]['total']);
        $this->assertSame(['Mayorista', 'Minorista'], array_column($fields[0]['rows'], 'value'));
        $this->assertSame([2, 1], array_column($fields[0]['rows'], 'count'));
        $this->assertEquals([50.0, 25.0], array_column($fields[0]['rows'], 'percent'));
        $this->assertSame(1, $fields[0]['empty']['count']);

        // Con canal: sólo contactos con conversaciones de ese canal en el período.
        $withChat = $this->contact(['tipo_cliente' => 'Minorista'], now()->subYear());
        $this->conversation($this->instagram, now(), $withChat);

        $fields = $this->metrics(['canal' => $this->instagram->id])->json('custom_fields');
        $this->assertSame(1, $fields[0]['total']);
        $this->assertSame([0, 1], array_column($fields[0]['rows'], 'count'));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function metrics(array $query = []): TestResponse
    {
        return $this->getJson('/api/dashboard/metrics?'.http_build_query($query))->assertOk();
    }

    private function channel(ChannelType $type, string $name): Channel
    {
        return Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'type' => $type,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $customData
     */
    private function contact(array $customData, $createdAt = null): Contact
    {
        $contact = new Contact([
            'tenant_id' => $this->tenant->id,
            'name' => 'Contacto '.uniqid(),
            'source' => 'manual',
            'custom_data' => $customData,
        ]);
        $contact->forceFill(['created_at' => $createdAt ?? now(), 'updated_at' => $createdAt ?? now()])->save();

        return $contact;
    }

    private function conversation(Channel $channel, $at, ?Contact $contact = null): Conversation
    {
        $conversation = new Conversation([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => ($contact ?? $this->contact([], $at))->id,
            'last_message_at' => $at,
        ]);
        $conversation->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $conversation;
    }

    private function opportunity(?int $stageId, $at, ?Conversation $conversation, User $assignee): Opportunity
    {
        $opportunity = new Opportunity([
            'tenant_id' => $this->tenant->id,
            'pipeline_id' => $this->pipeline->id,
            'contact_id' => $conversation?->contact_id ?? $this->contact([], $at)->id,
            'conversation_id' => $conversation?->id,
            'pipeline_stage_id' => $stageId,
            'assigned_to' => $assignee->id,
            'title' => 'Oportunidad',
            'status' => 'open',
            'source_type' => $conversation ? 'conversation' : 'manual',
            'value' => 100,
            'last_activity_at' => $at,
        ]);
        $opportunity->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        return $opportunity;
    }

    private function referral(Conversation $conversation, string $adId, string $headline, $at): void
    {
        AdReferral::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $conversation->channel_id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'platform' => 'whatsapp',
            'source_type' => 'ad',
            'ad_id' => $adId,
            'headline' => $headline,
            'dedupe_key' => uniqid('ref-', true),
            'referred_at' => $at,
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\TemplateCategory;
use App\Enums\TemplateStatus;
use App\Enums\UserRole;
use App\Models\BroadcastCampaign;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class DashboardSellersTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $juan;

    private User $keila;

    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-20 12:00:00');

        $this->tenant = $this->createTenantWithRoles();
        $this->owner = $this->makeUser('Owner', 'Owner');
        $this->juan = $this->makeUser('Member', 'Juan');
        $this->keila = $this->makeUser('Member', 'Keila');
        $this->channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp',
            'status' => 'active',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_replies_are_credited_to_author_excluding_ai_broadcast_and_inbound(): void
    {
        $a = $this->makeConversation($this->juan);
        $b = $this->makeConversation($this->keila);
        $c = $this->makeConversation($this->juan);

        $this->message($a, 'user', 'outbound', '2026-11-10 10:00:00', $this->juan);
        $this->message($b, 'user', 'outbound', '2026-11-10 11:00:00', $this->juan);
        $this->message($b, 'user', 'outbound', '2026-11-10 12:00:00', $this->keila);

        // Nada de esto es una respuesta de vendedor.
        $this->message($c, 'system', 'outbound', '2026-11-11 10:00:00');
        $this->message($c, 'contact', 'inbound', '2026-11-11 10:05:00');
        $broadcastMessage = $this->message($c, 'user', 'outbound', '2026-11-11 10:10:00', $this->juan);
        $campaign = $this->makeCampaign();
        $campaign->recipients()->create(['conversation_id' => $c->id, 'contact_id' => $c->contact_id, 'message_id' => $broadcastMessage]);

        $data = $this->sellers();

        $this->assertSame(2, $this->row($data, $this->juan)['attended']);
        $this->assertSame(1, $this->row($data, $this->keila)['attended']);
        $this->assertSame(2, $data['totals']['attended']);

        // Con vendedor elegido cuentan sus respuestas, aunque el chat sea de otro.
        $this->assertSame([$this->juan->id], array_column($this->sellers(['owner' => $this->juan->id])['sellers'], 'user_id'));
        $this->assertSame(2, $this->sellers(['owner' => $this->juan->id])['sellers'][0]['attended']);
    }

    public function test_native_app_echo_is_credited_to_assigned_seller(): void
    {
        $conversation = $this->makeConversation($this->keila);
        $this->message($conversation, 'user', 'outbound', '2026-11-10 10:00:00', $this->owner, native: true);

        $data = $this->sellers();

        $this->assertSame([$this->keila->id], array_column($data['sellers'], 'user_id'));
        $this->assertSame(1, $this->row($data, $this->keila)['attended']);
    }

    public function test_buckets_count_distinct_conversations(): void
    {
        $a = $this->makeConversation($this->juan);
        $b = $this->makeConversation($this->juan);
        $this->message($a, 'user', 'outbound', '2026-11-03 10:00:00', $this->juan);
        $this->message($a, 'user', 'outbound', '2026-11-03 18:00:00', $this->juan);
        $this->message($a, 'user', 'outbound', '2026-11-04 10:00:00', $this->juan);
        $this->message($b, 'user', 'outbound', '2026-11-18 10:00:00', $this->juan);

        $daily = $this->sellers(['agrupar' => 'dia']);
        $this->assertSame('dia', $daily['granularity']);
        $this->assertCount(30, $daily['buckets']);
        $responded = array_combine(array_column($daily['buckets'], 'key'), $this->row($daily, $this->juan)['responded']);
        $this->assertSame(1, $responded['2026-11-03']);
        $this->assertSame(1, $responded['2026-11-04']);
        $this->assertSame(1, $responded['2026-11-18']);
        $this->assertSame(3, array_sum($responded));

        $fortnight = $this->sellers(['agrupar' => 'quincena']);
        $this->assertSame(['2026-11-01', '2026-11-16'], array_column($fortnight['buckets'], 'key'));
        $this->assertSame(['2026-11-15', '2026-11-30'], array_column($fortnight['buckets'], 'end'));
        $this->assertSame([1, 1], $this->row($fortnight, $this->juan)['responded']);

        $monthly = $this->sellers(['agrupar' => 'mes']);
        $this->assertSame([2], $this->row($monthly, $this->juan)['responded']);
        $this->assertSame(2, $this->row($monthly, $this->juan)['attended']);
    }

    public function test_replied_and_initiated_split_who_started_the_contact(): void
    {
        // Cliente escribe, Juan responde en dos mensajes seguidos: una Respondida, no una Emitida.
        $a = $this->makeConversation($this->juan);
        $this->message($a, 'contact', 'inbound', '2026-11-03 09:00:00');
        $this->message($a, 'user', 'outbound', '2026-11-03 09:10:00', $this->juan);
        $this->message($a, 'user', 'outbound', '2026-11-03 09:12:00', $this->juan);
        // Tres horas después, sin que el cliente escriba: seguimiento dentro de las 24 h = Emitida.
        $this->message($a, 'user', 'outbound', '2026-11-03 12:30:00', $this->juan);

        // Juan escribe primero (plantilla o saludo automático, sin mensaje del cliente): Emitida.
        $b = $this->makeConversation($this->juan);
        $this->message($b, 'user', 'outbound', '2026-11-04 10:00:00', $this->juan);

        // El cliente escribió hace más de 24 h y nadie contestó: escribir ahora es emitir.
        $c = $this->makeConversation($this->keila);
        $this->message($c, 'contact', 'inbound', '2026-11-01 08:00:00');
        $this->message($c, 'user', 'outbound', '2026-11-05 10:00:00', $this->keila);

        // La IA contestó primero, pero ninguna persona: la respuesta de Keila sigue siendo Respondida.
        $d = $this->makeConversation($this->keila);
        $this->message($d, 'contact', 'inbound', '2026-11-05 11:00:00');
        $this->message($d, 'system', 'outbound', '2026-11-05 11:00:30');
        $this->message($d, 'user', 'outbound', '2026-11-05 13:00:00', $this->keila);

        $data = $this->sellers(['agrupar' => 'dia']);
        $keys = array_column($data['buckets'], 'key');
        $juan = $this->row($data, $this->juan);
        $keila = $this->row($data, $this->keila);
        $byDay = fn (array $values) => array_filter(array_combine($keys, $values));

        $this->assertSame(['2026-11-03' => 1], $byDay($juan['replied']));
        $this->assertSame(['2026-11-03' => 1, '2026-11-04' => 1], $byDay($juan['initiated']));
        $this->assertSame(1, $juan['replied_total']);
        $this->assertSame(2, $juan['initiated_total']);

        $this->assertSame(['2026-11-05' => 1], $byDay($keila['replied']));
        $this->assertSame(['2026-11-05' => 1], $byDay($keila['initiated']));
        $this->assertSame(1, $keila['replied_total']);
        $this->assertSame(1, $keila['initiated_total']);
    }

    public function test_day_granularity_over_62_days_falls_back_to_week(): void
    {
        // Exactamente 62 días (1/7–31/8) sigue siendo diario.
        $exact = $this->sellers(['periodo' => 'personalizado', 'desde' => '2026-07-01', 'hasta' => '2026-08-31', 'agrupar' => 'dia']);
        $this->assertSame('dia', $exact['granularity']);
        $this->assertCount(62, $exact['buckets']);

        // 63 días pasa a semanal.
        $this->assertSame('semana', $this->sellers(['periodo' => 'personalizado', 'desde' => '2026-07-01', 'hasta' => '2026-09-01', 'agrupar' => 'dia'])['granularity']);

        $data = $this->sellers(['periodo' => 'personalizado', 'desde' => '2026-08-01', 'hasta' => '2026-11-20', 'agrupar' => 'dia']);

        $this->assertSame('semana', $data['granularity']);
        // 2026-08-01 es sábado: la primera semana queda recortada al inicio del rango.
        $this->assertSame(['key' => '2026-08-01', 'start' => '2026-08-01', 'end' => '2026-08-02'], $data['buckets'][0]);
        $this->assertSame('2026-08-03', $data['buckets'][1]['key']);
        $this->assertSame('2026-11-20', end($data['buckets'])['end']);
    }

    public function test_funnel_and_effectiveness_ranking(): void
    {
        $interested = $this->stage('Interesado');
        $won = $this->stage('Cliente Convertido/Ganado');
        $lost = $this->stage('Perdido/No le interesa');
        $lead = $this->stage('Lead/Prospecto');

        foreach ([$interested, $won, $lost] as $stage) {
            $conversation = $this->makeConversation($this->juan);
            $this->makeOpportunity($conversation, $stage, $this->juan);
            $this->message($conversation, 'user', 'outbound', '2026-11-10 10:00:00', $this->juan);
        }
        $withoutOpportunity = $this->makeConversation($this->juan, $lead);
        $this->message($withoutOpportunity, 'user', 'outbound', '2026-11-10 10:00:00', $this->juan);

        $keilaWon = $this->makeConversation($this->keila);
        $this->makeOpportunity($keilaWon, $won, $this->keila);
        $this->message($keilaWon, 'user', 'outbound', '2026-11-10 10:00:00', $this->keila);
        $keilaNone = $this->makeConversation($this->keila);
        $this->message($keilaNone, 'user', 'outbound', '2026-11-10 10:00:00', $this->keila);

        $data = $this->sellers();
        $juan = $this->row($data, $this->juan);
        $keila = $this->row($data, $this->keila);

        $this->assertSame(4, $juan['attended']);
        $this->assertSame(1, $juan['won']);
        $this->assertSame(1, $juan['lost']);
        $this->assertSame(0, $juan['without_stage']);
        $this->assertEquals(25.0, $juan['effectiveness']);
        $funnel = array_column($juan['funnel'], null, 'stage_id');
        $this->assertSame(1, $funnel[$interested->id]['count']);
        $this->assertEquals(25.0, $funnel[$interested->id]['percent']);
        $this->assertSame(1, $funnel[$lead->id]['count']);

        $this->assertEquals(50.0, $keila['effectiveness']);
        $this->assertSame(1, $keila['without_stage']);
        $this->assertSame(1, $keila['rank']);
        $this->assertSame(2, $juan['rank']);
        $this->assertSame([$this->keila->id, $this->juan->id], array_column($data['sellers'], 'user_id'));
        $this->assertSame('Keila', $keila['name']);

        $this->assertSame(6, $data['totals']['attended']);
        $this->assertSame(2, $data['totals']['won']);
        $this->assertSame(1, $data['totals']['lost']);
        $this->assertEquals(33.3, $data['totals']['effectiveness']);
        $this->assertSame(array_column($data['stages'], 'id'), array_column($juan['funnel'], 'stage_id'));
    }

    public function test_tag_and_broadcast_filters(): void
    {
        $tagged = $this->makeConversation($this->juan);
        $plain = $this->makeConversation($this->juan);
        $broadcasted = $this->makeConversation($this->juan);

        $tag = Tag::create(['tenant_id' => $this->tenant->id, 'name' => 'VIP', 'slug' => 'vip']);
        $tagged->tags()->attach($tag->id, ['tenant_id' => $this->tenant->id]);

        $campaign = $this->makeCampaign();
        $broadcastMessage = $this->message($broadcasted, 'user', 'outbound', '2026-11-10 09:00:00', $this->owner);
        $campaign->recipients()->create(['conversation_id' => $broadcasted->id, 'contact_id' => $broadcasted->contact_id, 'message_id' => $broadcastMessage]);

        foreach ([$tagged, $plain, $broadcasted] as $conversation) {
            $this->message($conversation, 'user', 'outbound', '2026-11-10 10:00:00', $this->juan);
        }

        $this->assertSame(3, $this->row($this->sellers(), $this->juan)['attended']);
        $this->assertSame(1, $this->row($this->sellers(['etiqueta' => $tag->id]), $this->juan)['attended']);
        $this->assertSame(1, $this->row($this->sellers(['difusion' => $campaign->id]), $this->juan)['attended']);
        // El envío de la difusión no es una respuesta del dueño.
        $this->assertSame([$this->juan->id], array_column($this->sellers(['difusion' => $campaign->id])['sellers'], 'user_id'));

        $this->assertSame(3, $this->kpis()['total_conversations']);
        $this->assertSame(1, $this->kpis(['etiqueta' => $tag->id])['total_conversations']);
        $this->assertSame(1, $this->kpis(['difusion' => $campaign->id])['total_conversations']);

        $other = $this->createTenantWithRoles('Otro');
        $foreignTag = Tag::create(['tenant_id' => $other->id, 'name' => 'Ajena', 'slug' => 'ajena']);
        Sanctum::actingAs($this->owner);
        $this->getJson('/api/dashboard/sellers?etiqueta='.$foreignTag->id)->assertStatus(422);
    }

    public function test_broadcast_filter_options_list_every_started_campaign(): void
    {
        $unstarted = $this->makeCampaign();
        $other = $this->createTenantWithRoles('Otro');
        $row = fn (int $tenantId, string $name, ?string $startedAt) => [
            'tenant_id' => $tenantId,
            'channel_id' => $unstarted->channel_id,
            'whatsapp_template_id' => $unstarted->whatsapp_template_id,
            'name' => $name,
            'scheduled_at' => $startedAt ?? now(),
            'started_at' => $startedAt,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        // Más que una página del listado de difusiones (100), con las programadas más nuevas.
        DB::table('broadcast_campaigns')->insert(array_map(
            fn (int $i) => $row($this->tenant->id, "Enviada {$i}", now()->subDays(200 - $i)->toDateTimeString()),
            range(1, 105),
        ));
        DB::table('broadcast_campaigns')->insert(array_map(fn (int $i) => $row($this->tenant->id, "Programada {$i}", null), range(1, 110)));
        DB::table('broadcast_campaigns')->insert($row($other->id, 'Ajena', now()->toDateTimeString()));

        Sanctum::actingAs($this->owner);
        $data = $this->getJson('/api/dashboard/broadcasts')->assertOk()->json('data');

        $this->assertCount(105, $data);
        $this->assertSame('Enviada 105', $data[0]['name']);
        $this->assertSame('Enviada 1', $data[104]['name']);
        $this->assertSame(['id', 'name'], array_keys($data[0]));
        $this->assertNotContains($unstarted->id, array_column($data, 'id'));

        Sanctum::actingAs(User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::EMPLOYEE]));
        $this->getJson('/api/dashboard/broadcasts')->assertForbidden();
    }

    public function test_non_team_user_sees_only_own_row(): void
    {
        $a = $this->makeConversation($this->juan);
        $b = $this->makeConversation($this->keila);
        $this->message($a, 'user', 'outbound', '2026-11-10 10:00:00', $this->juan);
        $this->message($b, 'user', 'outbound', '2026-11-10 10:00:00', $this->keila);

        $this->assertTrue($this->juan->can('analytics.view'));
        $this->assertFalse($this->juan->can('analytics.view_team'));

        $data = $this->sellers(['owner' => $this->keila->id], $this->juan);

        $this->assertSame([$this->juan->id], array_column($data['sellers'], 'user_id'));
        $this->assertSame(1, $data['totals']['attended']);
    }

    public function test_custom_range_validation(): void
    {
        Sanctum::actingAs($this->owner);

        $this->getJson('/api/dashboard/sellers?periodo=personalizado')->assertStatus(422)->assertJsonValidationErrors(['desde', 'hasta']);
        $this->getJson('/api/dashboard/sellers?periodo=personalizado&desde=2026-11-10&hasta=2026-11-01')->assertStatus(422)->assertJsonValidationErrors('hasta');
        $this->getJson('/api/dashboard/sellers?periodo=personalizado&desde=2025-10-01&hasta=2026-11-05')->assertStatus(422)->assertJsonValidationErrors('hasta');
        $this->getJson('/api/dashboard/sellers?agrupar=anio')->assertStatus(422)->assertJsonValidationErrors('agrupar');
        $this->getJson('/api/dashboard/metrics?periodo=personalizado&desde=2026-11-10')->assertStatus(422);

        $fortnight = $this->sellers(['periodo' => 'esta-quincena']);
        $this->assertStringStartsWith('2026-11-16T00:00:00', $fortnight['range']['start']);
        $this->assertStringStartsWith('2026-11-30T23:59:59', $fortnight['range']['end']);
        $this->assertSame('esta-quincena', $fortnight['range']['periodo']);

        $custom = $this->sellers(['periodo' => 'personalizado', 'desde' => '2026-11-02', 'hasta' => '2026-11-05']);
        $this->assertStringStartsWith('2026-11-02T00:00:00', $custom['range']['start']);
        $this->assertStringStartsWith('2026-11-05T23:59:59', $custom['range']['end']);
        $this->assertSame(['2026-11-02', '2026-11-03', '2026-11-04', '2026-11-05'], array_column($custom['buckets'], 'key'));

        $this->getJson('/api/dashboard/metrics?periodo=esta-quincena')->assertOk()->assertJsonPath('revenue.goal', null);
    }

    /** @return array<string, mixed> */
    private function sellers(array $query = [], ?User $as = null): array
    {
        Sanctum::actingAs($as ?? $this->owner);

        return $this->getJson('/api/dashboard/sellers?'.http_build_query(['periodo' => 'este-mes', ...$query]))
            ->assertOk()
            ->json();
    }

    /** @return array<string, mixed> */
    private function kpis(array $query = []): array
    {
        Sanctum::actingAs($this->owner);

        return $this->getJson('/api/dashboard/metrics?'.http_build_query(['periodo' => 'este-mes', ...$query]))
            ->assertOk()
            ->json('kpis');
    }

    /** @return array<string, mixed> */
    private function row(array $data, User $user): array
    {
        foreach ($data['sellers'] as $row) {
            if ($row['user_id'] === $user->id) {
                return $row;
            }
        }

        $this->fail("No hay fila para el usuario {$user->id}.");
    }

    private function makeUser(string $role, string $name): User
    {
        $user = User::factory()->create([
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'role' => $role === 'Owner' ? UserRole::ADMIN : UserRole::EMPLOYEE,
        ]);
        $user->assignRole($role);

        return $user;
    }

    private function makeConversation(User $assignee, ?PipelineStage $stage = null): Conversation
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Contacto '.uniqid(),
            'source' => 'whatsapp',
        ]);

        return Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $contact->id,
            'assigned_to' => $assignee->id,
            'pipeline_stage_id' => $stage?->id,
            'status' => 'open',
        ]);
    }

    private function makeOpportunity(Conversation $conversation, PipelineStage $stage, User $assignee): Opportunity
    {
        return Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'pipeline_stage_id' => $stage->id,
            'assigned_to' => $assignee->id,
            'title' => 'Venta',
            'status' => 'open',
            'value' => 100,
        ]);
    }

    private function stage(string $name): PipelineStage
    {
        return PipelineStage::where('tenant_id', $this->tenant->id)->where('name', $name)->firstOrFail();
    }

    private function message(Conversation $conversation, string $senderType, string $direction, string $at, ?User $sender = null, bool $native = false): int
    {
        return DB::table('messages')->insertGetId([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => $senderType,
            'sender_id' => $sender?->id ?? $conversation->contact_id,
            'direction' => $direction,
            'content' => 'hola',
            'sent_from_native_app' => $native,
            'created_at' => $at,
            'updated_at' => $at,
        ]);
    }

    private function makeCampaign(): BroadcastCampaign
    {
        $config = WhatsAppConfig::create([
            'phone_number_id' => 'phone-'.uniqid(),
            'display_phone_number' => '+54 9 223 555-0101',
            'waba_id' => 'waba-'.uniqid(),
            'bussines_token' => Crypt::encryptString('token'),
        ]);
        $template = WhatsAppTemplate::create([
            'tenant_id' => $this->tenant->id,
            'whatsapp_config_id' => $config->id,
            'external_id' => 'template-'.uniqid(),
            'name' => 'promo_noviembre',
            'language' => 'es_AR',
            'category' => TemplateCategory::Marketing,
            'status' => TemplateStatus::Approved,
            'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}']],
            'synced_at' => now(),
        ]);

        return BroadcastCampaign::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'whatsapp_template_id' => $template->id,
            'created_by' => $this->owner->id,
            'name' => 'Promo',
            'audience_filters' => [],
            'components' => [],
            'audience_count' => 1,
            'estimated_cost_usd' => 0.07,
            'interval_seconds' => 0,
            'scheduled_at' => now(),
        ]);
    }
}

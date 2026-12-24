<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Models\BroadcastCampaign;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Support\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Métricas › Mensajes y costos: mensajes individuales por canal y agente,
 * difusiones por canal, costo con el `pricing` de Meta o estimado, permisos
 * y la tabla de tarifas de Ajustes.
 */
class MessageCostReportTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $seller;

    private Channel $whatsapp;

    private Channel $instagram;

    private int $templateId;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-20 12:00:00');

        $this->tenant = $this->createTenantWithRoles();
        $this->owner = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::ADMIN, 'name' => 'Luigi']);
        $this->owner->assignRole('Owner');
        $this->seller = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::EMPLOYEE, 'name' => 'Álvaro']);
        $this->seller->assignRole('Member');

        $config = WhatsAppConfig::create(['phone_number_id' => 'phone-1', 'waba_id' => 'WABA', 'bussines_token' => 't']);
        $this->whatsapp = Channel::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id, 'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp 1', 'status' => 'active', 'whatsapp_config_id' => $config->id,
        ]);
        $this->instagram = Channel::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id, 'type' => ChannelType::INSTAGRAM,
            'name' => 'Instagram', 'status' => 'active',
        ]);
        $this->seller->channels()->attach([$this->whatsapp->id, $this->instagram->id]);

        $this->templateId = DB::table('whatsapp_templates')->insertGetId([
            'tenant_id' => $this->tenant->id, 'whatsapp_config_id' => $config->id, 'external_id' => 'tpl-1',
            'name' => 'promo', 'language' => 'es_AR', 'category' => 'MARKETING', 'status' => 'APPROVED',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_groups_individual_by_channel_and_agent_and_broadcasts_by_channel(): void
    {
        $chat = $this->conversation($this->whatsapp, '5491122223333');
        // Álvaro: 2 textos dentro de la ventana (gratis) + 1 fallido que no cuenta.
        $this->message($chat, $this->seller, '2026-12-10 10:00');
        $this->message($chat, $this->seller, '2026-12-10 10:05');
        $this->message($chat, $this->seller, '2026-12-10 10:06', ['failed_at' => now()]);
        // Luigi: 1 por Instagram (no se cobra) y 1 entrante que no cuenta.
        $ig = $this->conversation($this->instagram, null);
        $this->message($ig, $this->owner, '2026-12-11 09:00');
        $this->message($ig, null, '2026-12-11 08:59', ['direction' => MessageDirection::INBOUND, 'sender_type' => SenderType::CONTACT]);
        // Difusión: 3 mensajes por WhatsApp 1.
        $this->broadcast(3, '2026-12-12 15:00');
        // Del mes pasado: sólo aparece navegando a noviembre.
        $this->message($chat, $this->seller, '2026-11-20 10:00');

        $data = $this->report(['periodo' => 'mes', 'mes' => '2026-12'])->json();

        $alvaro = $this->row($data, 'individual', $this->whatsapp->id, $this->seller->id);
        $this->assertSame(2, $alvaro['messages']);
        $this->assertSame('Álvaro', $alvaro['agent']['name']);
        $this->assertSame(1, $this->row($data, 'individual', $this->instagram->id, $this->owner->id)['messages']);
        $this->assertFalse($this->row($data, 'individual', $this->instagram->id, $this->owner->id)['channel']['billed']);
        $broadcast = $this->row($data, 'broadcast', $this->whatsapp->id);
        $this->assertSame(3, $broadcast['messages']);
        $this->assertNull($broadcast['agent']);
        $this->assertSame(6, $data['totals']['messages']);
        $this->assertSame(3, $data['totals']['broadcast_messages']);

        $november = $this->report(['mes' => '2026-11'])->json();
        $this->assertSame(1, $november['totals']['messages']);
        $this->assertSame(7, $this->report(['periodo' => 'historico'])->json('totals.messages'));
    }

    public function test_cost_uses_meta_pricing_and_estimates_the_rest(): void
    {
        $chat = $this->conversation($this->whatsapp, '5491122223333'); // Argentina
        // Meta dice: cobrable, utility → tarifa AR utility (0,024).
        $this->message($chat, $this->seller, '2026-12-05 10:00', ['pricing_billable' => true, 'pricing_category' => 'utility']);
        // Meta dice: gratis (dentro de la ventana).
        $this->message($chat, $this->seller, '2026-12-05 10:01', ['pricing_billable' => false, 'pricing_category' => 'service']);
        // Sin dato: plantilla de marketing → estimada a 0,065.
        $this->message($chat, $this->seller, '2026-12-06 10:00', ['template_category' => 'marketing']);
        // Sin dato, con el contacto escribiendo hace 1 h (dentro de la ventana):
        // utility → gratis; marketing → se cobra igual (0,065).
        $this->message($chat, null, '2026-12-07 09:00', ['direction' => MessageDirection::INBOUND, 'sender_type' => SenderType::CONTACT]);
        $this->message($chat, $this->seller, '2026-12-07 10:00', ['template_category' => 'utility']);
        $this->message($chat, $this->seller, '2026-12-07 10:05', ['template_category' => 'marketing']);
        // Difusión sin dato: marketing de la campaña → 2 × 0,065 estimados.
        $this->broadcast(2, '2026-12-08 15:00');

        $data = $this->report(['mes' => '2026-12'])->json();

        $alvaro = $this->row($data, 'individual', $this->whatsapp->id, $this->seller->id);
        $this->assertSame(5, $alvaro['messages']);
        $this->assertSame(3, $alvaro['billable_messages']);
        $this->assertEqualsWithDelta(0.024 + 2 * 0.065, $alvaro['cost_usd'], 0.00001);
        $this->assertEqualsWithDelta(2 * 0.065, $alvaro['estimated_cost_usd'], 0.00001);

        $broadcast = $this->row($data, 'broadcast', $this->whatsapp->id);
        $this->assertEqualsWithDelta(2 * 0.065, $broadcast['cost_usd'], 0.00001);
        $this->assertEqualsWithDelta(2 * 0.065, $broadcast['estimated_cost_usd'], 0.00001);
        $this->assertEqualsWithDelta(0.024 + 4 * 0.065, $data['totals']['cost_usd'], 0.00001);
    }

    public function test_broadcast_investment_matches_the_report(): void
    {
        // Difusión de 4: dos sin dato (marketing estimado), uno que Meta marcó gratis
        // (entrada gratuita) y uno a Uruguay que Meta cobró como marketing.
        $campaignId = $this->broadcast(2, '2026-12-08 15:00');
        $free = $this->message($this->conversation($this->whatsapp, '5491155556666'), $this->owner, '2026-12-08 15:00', ['pricing_billable' => false, 'pricing_category' => 'marketing']);
        $uruguay = $this->message($this->conversation($this->whatsapp, '59899123456'), $this->owner, '2026-12-08 15:00', ['pricing_billable' => true, 'pricing_category' => 'marketing']);
        foreach ([$free, $uruguay] as $message) {
            DB::table('broadcast_recipients')->insert([
                'broadcast_campaign_id' => $campaignId, 'conversation_id' => $message->conversation_id, 'contact_id' => $message->conversation->contact_id,
                'message_id' => $message->id, 'status' => 'sent', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // Uno se borró del chat después: Meta ya lo cobró, sigue contando.
        DB::table('messages')->where('id', DB::table('broadcast_recipients')->where('broadcast_campaign_id', $campaignId)->value('message_id'))->update(['deleted_at' => now()]);
        $expected = 2 * 0.065 + 0.074;

        Sanctum::actingAs($this->owner);
        $listed = collect($this->getJson('/api/broadcasts?per_page=100')->assertOk()->json('data'))->firstWhere('id', $campaignId);
        $this->assertEqualsWithDelta($expected, $listed['actual_cost_usd'], 0.00001);
        $this->assertEqualsWithDelta($expected, $this->row($this->report(['periodo' => 'historico'])->json(), 'broadcast', $this->whatsapp->id)['cost_usd'], 0.00001);

        // Al cerrar la difusión se guarda el mismo valor (redondeado a centavos).
        BroadcastCampaign::withoutGlobalScopes()->findOrFail($campaignId)->refreshDeliveryStatus();
        $this->assertSame(number_format(round($expected, 2), 2, '.', ''), BroadcastCampaign::withoutGlobalScopes()->findOrFail($campaignId)->actual_cost_usd);
    }

    public function test_seller_sees_only_own_messages_and_broadcasts(): void
    {
        $chat = $this->conversation($this->whatsapp, '5491122223333');
        $this->message($chat, $this->seller, '2026-12-10 10:00');
        $this->message($chat, $this->owner, '2026-12-10 10:01');
        $this->broadcast(2, '2026-12-12 15:00', $this->owner);
        $this->broadcast(1, '2026-12-13 15:00', $this->seller);

        Sanctum::actingAs($this->seller);
        $data = $this->report(['mes' => '2026-12'])->json();

        $this->assertSame('own', $data['scope']);
        $this->assertSame(2, $data['totals']['messages']);
        $this->assertSame(1, $data['totals']['broadcast_messages']);
        $this->assertCount(1, array_filter($data['rows'], fn ($row) => $row['kind'] === 'individual'));

        Sanctum::actingAs($this->owner);
        $this->assertSame(5, $this->report(['mes' => '2026-12'])->json('totals.messages'));
    }

    public function test_rates_are_editable_by_owner_and_used_for_costs(): void
    {
        $chat = $this->conversation($this->whatsapp, '5491122223333');
        $this->message($chat, $this->seller, '2026-12-05 10:00', ['pricing_billable' => true, 'pricing_category' => 'marketing']);
        $uruguay = $this->conversation($this->whatsapp, '59899123456');
        $this->message($uruguay, $this->seller, '2026-12-05 10:00', ['pricing_billable' => true, 'pricing_category' => 'marketing']);

        Sanctum::actingAs($this->seller);
        $this->putJson('/api/message-rates', ['rates' => [['country' => '*', 'marketing' => 1, 'utility' => 1, 'authentication' => 1]]])->assertForbidden();

        Sanctum::actingAs($this->owner);
        $this->putJson('/api/message-rates', ['rates' => [['country' => 'AR', 'marketing' => 0.1, 'utility' => 0.02, 'authentication' => 0.02]]])
            ->assertUnprocessable();
        $this->putJson('/api/message-rates', ['rates' => [
            ['country' => 'AR', 'marketing' => 0.1, 'utility' => 0.02, 'authentication' => 0.02],
            ['country' => '*', 'marketing' => 0.5, 'utility' => 0.03, 'authentication' => 0.03],
        ]])->assertOk()->assertJsonPath('data.customized', true);

        $this->assertSame(['AR', '*'], array_column($this->getJson('/api/message-rates')->json('data.rates'), 'country'));
        // AR a 0,10 y Uruguay cae en «resto» a 0,50.
        $this->assertEqualsWithDelta(0.6, $this->report(['mes' => '2026-12'])->json('totals.cost_usd'), 0.00001);
    }

    public function test_report_period_ranges(): void
    {
        $now = CarbonImmutable::parse('2026-12-22 10:00:00');

        $this->assertSame('2026-12-21', ReportPeriod::range('ayer', now: $now)[0]->toDateString());
        $this->assertSame('2026-12-14', ReportPeriod::range('semana-pasada', now: $now)[0]->toDateString());
        $this->assertSame('2026-12-16', ReportPeriod::range('quincena', now: $now)[0]->toDateString());
        $this->assertSame('2026-11-30', ReportPeriod::range('mes-pasado', now: $now)[1]->toDateString());
        $this->assertSame('2025-01-01', ReportPeriod::range('ano-pasado', now: $now)[0]->toDateString());
        $this->assertNull(ReportPeriod::range('historico', now: $now)[0]);
        $this->assertSame('2026-02-28', ReportPeriod::range('mes', '2026-02', now: $now)[1]->toDateString());
    }

    /** @param  array<string, mixed>  $query */
    private function report(array $query = []): TestResponse
    {
        if (! auth()->check()) {
            Sanctum::actingAs($this->owner);
        }

        return $this->getJson('/api/dashboard/message-costs?'.http_build_query($query))->assertOk();
    }

    /** @param  array<string, mixed>  $data */
    private function row(array $data, string $kind, int $channelId, ?int $agentId = null): array
    {
        $row = collect($data['rows'])->first(fn ($row) => $row['kind'] === $kind
            && $row['channel']['id'] === $channelId
            && ($row['agent']['id'] ?? null) === $agentId);
        $this->assertNotNull($row, "Falta la fila {$kind} {$channelId} {$agentId}");

        return $row;
    }

    private function conversation(Channel $channel, ?string $phone): Conversation
    {
        $contact = Contact::create(['tenant_id' => $this->tenant->id, 'name' => 'Contacto '.uniqid(), 'source' => 'manual', 'phone' => $phone]);

        return Conversation::create(['tenant_id' => $this->tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id]);
    }

    /** @param  array<string, mixed>  $extra */
    private function message(Conversation $conversation, ?User $sender, string $at, array $extra = []): Message
    {
        $message = new Message([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => $sender ? SenderType::USER : SenderType::SYSTEM,
            'sender_id' => $sender?->id,
            'content' => 'Hola',
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => 'wamid.'.uniqid('', true),
        ]);
        $message->forceFill([...$extra, 'created_at' => $at, 'updated_at' => $at])->save();

        return $message;
    }

    private function broadcast(int $recipients, string $at, ?User $creator = null): int
    {
        $campaignId = DB::table('broadcast_campaigns')->insertGetId([
            'tenant_id' => $this->tenant->id, 'channel_id' => $this->whatsapp->id, 'whatsapp_template_id' => $this->templateId,
            'created_by' => ($creator ?? $this->owner)->id, 'name' => 'Promo', 'status' => 'completed',
            'scheduled_at' => $at, 'started_at' => $at, 'created_at' => $at, 'updated_at' => $at,
        ]);

        for ($i = 0; $i < $recipients; $i++) {
            $chat = $this->conversation($this->whatsapp, '54911'.random_int(10000000, 99999999));
            $message = $this->message($chat, $creator ?? $this->owner, $at);
            DB::table('broadcast_recipients')->insert([
                'broadcast_campaign_id' => $campaignId, 'conversation_id' => $chat->id, 'contact_id' => $chat->contact_id,
                'message_id' => $message->id, 'status' => 'sent', 'created_at' => $at, 'updated_at' => $at,
            ]);
        }

        return $campaignId;
    }
}

<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PermissionCatalog;
use App\Support\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Filtros del embudo: canales sueltos, moneda + rango de valor y períodos de fecha. */
class OpportunityBoardFiltersTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        foreach (PermissionCatalog::all() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $registrar->forgetCachedPermissions();

        $this->tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        app(RoleProvisioner::class)->provisionDefaultRoles($this->tenant);
        $registrar->setPermissionsTeamId($this->tenant->id);

        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
    }

    public function test_opportunity_keeps_its_currency_and_defaults_to_pesos(): void
    {
        $contact = $this->contact();

        $created = $this->postJson('/api/opportunities', ['contact_id' => $contact->id, 'value' => 1500])
            ->assertCreated()
            ->json('data');
        $this->assertSame('ARS', $created['currency']);

        $this->putJson("/api/opportunities/{$created['id']}", ['value' => 900, 'currency' => 'USD'])
            ->assertOk()
            ->assertJsonPath('data.currency', 'USD');

        $this->putJson("/api/opportunities/{$created['id']}", ['currency' => 'EUR'])->assertUnprocessable();
    }

    public function test_board_filters_by_individual_channels(): void
    {
        $stage = $this->stage();
        $ventas = $this->channel('Ventas', ChannelType::WHATSAPP);
        $soporte = $this->channel('Soporte', ChannelType::WHATSAPP);
        $instagram = $this->channel('IG', ChannelType::INSTAGRAM);
        $this->opportunity($stage, conversationChannel: $ventas);
        $this->opportunity($stage, conversationChannel: $soporte);
        $this->opportunity($stage, conversationChannel: $instagram);
        $this->opportunity($stage);

        $this->assertSame(4, $this->total($stage));
        $this->assertSame(1, $this->total($stage, "channel_ids={$ventas->id}"));
        $this->assertSame(2, $this->total($stage, "channel_ids={$ventas->id},{$instagram->id}"));
        $this->getJson("/api/opportunities/board?pipeline_id={$this->pipeline()->id}&channel_ids=abc")->assertUnprocessable();
    }

    public function test_board_filters_by_currency_and_free_range_and_reports_real_bounds(): void
    {
        $stage = $this->stage();
        $this->opportunity($stage, value: 1_000, currency: 'ARS');
        $this->opportunity($stage, value: 250_000, currency: 'ARS');
        $this->opportunity($stage, value: 300, currency: 'USD');
        $this->opportunity($stage, value: 9_000, currency: 'USD');

        $board = $this->board();
        $this->assertEquals(['min' => 1_000, 'max' => 250_000, 'count' => 2, 'avg' => 125_500, 'quantiles' => [63_250, 125_500, 187_750]], $board['value_bounds']['ARS']);
        $this->assertEquals(['min' => 300, 'max' => 9_000, 'count' => 2, 'avg' => 4_650, 'quantiles' => [2_475, 4_650, 6_825]], $board['value_bounds']['USD']);
        $this->assertEquals(125_500, $board['summary']['value_avg_by_currency']['ARS']);
        $this->assertEquals(4_650, $board['summary']['value_avg_by_currency']['USD']);
        $this->assertEquals(251_000, $board['summary']['value_by_currency']['ARS']);
        $this->assertEquals(9_300, $board['summary']['value_by_currency']['USD']);
        $this->assertEquals(9_300, $this->column($board, $stage->id)['value_by_currency']['USD']);

        $this->assertSame(2, $this->total($stage, 'currency=USD'));
        $this->assertSame(1, $this->total($stage, 'currency=USD&value_min=1000'));
        $this->assertSame(1, $this->total($stage, 'currency=ARS&value_min=500&value_max=2000'));

        // Los límites salen del embudo entero: un filtro no los achica.
        $this->assertEquals(250_000, $this->board('currency=ARS&value_max=2000')['value_bounds']['ARS']['max']);

        // "Ambas": cada moneda con su rango; el de AR$ no toca a las de US$ y viceversa.
        $this->assertSame(3, $this->total($stage, 'currency=all&value_max_ars=2000'));
        $this->assertSame(2, $this->total($stage, 'currency=all&value_max_ars=2000&value_min_usd=1000'));
        $this->assertSame(4, $this->total($stage, 'currency=all&value_min_ars=&value_max_usd='));
    }

    public function test_amount_dialog_saves_currency_and_what_is_bought(): void
    {
        $stage = $this->stage();
        $won = $this->pipeline()->stages()->where('outcome', 'won')->firstOrFail();
        $opportunity = $this->opportunity($stage);

        $this->patchJson("/api/opportunities/{$opportunity->id}/stage", [
            'pipeline_stage_id' => $won->id,
            'value' => 6_000,
            'currency' => 'USD',
            'title' => '  Depto 2 amb. Güemes ',
        ])->assertOk()
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.title', 'Depto 2 amb. Güemes');

        // Sin título, queda el que tenía.
        $this->patchJson("/api/opportunities/{$opportunity->id}/stage", ['pipeline_stage_id' => $stage->id, 'title' => ' '])
            ->assertOk()
            ->assertJsonPath('data.title', 'Depto 2 amb. Güemes');

        // Desde el chat sin oportunidad: la que se crea lleva monto, moneda y título.
        $channel = $this->channel('Ventas', ChannelType::WHATSAPP);
        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $this->contact()->id,
            'status' => 'open',
        ]);
        $this->patchJson("/api/conversations/{$conversation->id}/stage", [
            'pipeline_stage_id' => $won->id,
            'value' => 50_000,
            'currency' => 'ARS',
            'title' => 'Heladera No Frost',
        ])->assertOk();
        $created = Opportunity::where('conversation_id', $conversation->id)->firstOrFail();
        $this->assertSame('Heladera No Frost', $created->title);
        $this->assertSame('ARS', $created->currency);
        $this->assertEquals(50_000, $created->value);
    }

    public function test_board_filters_by_the_new_periods(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-22 10:00:00'));
        $stage = $this->stage();
        $this->opportunity($stage, lastActivity: '2026-12-21 09:00:00'); // esta semana (lunes 21)
        $this->opportunity($stage, lastActivity: '2026-12-16 09:00:00'); // semana pasada
        $this->opportunity($stage, lastActivity: '2026-11-10 09:00:00'); // mes pasado
        $this->opportunity($stage, lastActivity: '2026-08-01 09:00:00'); // hace 4-5 meses
        $this->opportunity($stage, lastActivity: '2025-05-01 09:00:00'); // año pasado

        $this->assertSame(1, $this->total($stage, 'period=week'));
        $this->assertSame(1, $this->total($stage, 'period=last_week'));
        $this->assertSame(1, $this->total($stage, 'period=last_month'));
        $this->assertSame(3, $this->total($stage, 'period=last_3_months'));
        $this->assertSame(4, $this->total($stage, 'period=last_6_months'));
        $this->assertSame(4, $this->total($stage, 'period=year'));
        $this->assertSame(1, $this->total($stage, 'period=last_year'));
        $this->assertSame(2, $this->total($stage, 'period=custom&date_from=2026-11-01&date_to=2026-12-16'));
        $this->getJson("/api/opportunities/board?pipeline_id={$this->pipeline()->id}&period=custom&date_from=22/12/2026")->assertUnprocessable();

        Carbon::setTestNow();
    }

    private function pipeline(): Pipeline
    {
        return Pipeline::defaultFor($this->tenant->id);
    }

    private function stage(): PipelineStage
    {
        return $this->pipeline()->stages()->whereNull('outcome')->orderBy('sort_order')->firstOrFail();
    }

    private function board(string $query = ''): array
    {
        return $this->getJson("/api/opportunities/board?pipeline_id={$this->pipeline()->id}&{$query}")->assertOk()->json('data');
    }

    private function column(array $board, int $stageId): array
    {
        return collect($board['columns'])->firstWhere('stage_id', $stageId);
    }

    private function total(PipelineStage $stage, string $query = ''): int
    {
        return $this->column($this->board($query), $stage->id)['total'];
    }

    private function channel(string $name, ChannelType $type): Channel
    {
        return Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'type' => $type,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    private function contact(): Contact
    {
        return Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Juan',
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'whatsapp',
        ]);
    }

    private function opportunity(
        PipelineStage $stage,
        float $value = 0,
        string $currency = 'ARS',
        ?Channel $conversationChannel = null,
        ?string $lastActivity = null,
    ): Opportunity {
        $contact = $this->contact();
        $conversation = $conversationChannel ? Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $conversationChannel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]) : null;

        return Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'conversation_id' => $conversation?->id,
            'pipeline_stage_id' => $stage->id,
            'title' => 'Venta',
            'value' => $value,
            'currency' => $currency,
            'last_activity_at' => $lastActivity ?? now(),
        ]);
    }
}

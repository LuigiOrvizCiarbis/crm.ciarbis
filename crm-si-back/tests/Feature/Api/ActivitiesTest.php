<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Activity;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Note;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Llamadas, reuniones y videollamadas separadas de las notas, y todo atado a la oportunidad. */
class ActivitiesTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private Contact $contact;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenantWithRoles();
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Marcos']);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);

        $this->contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Susana Fernández',
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'whatsapp',
        ]);
    }

    public function test_a_call_is_an_activity_with_outcome_duration_and_comment_tied_to_the_only_open_opportunity(): void
    {
        $opportunity = $this->opportunity();
        $this->opportunity(status: 'lost');

        $response = $this->postJson('/api/activities', [
            'contact_id' => $this->contact->id,
            'type' => 'call',
            'outcome' => 'no_answer',
            'duration_minutes' => 3,
            'comment' => '  Le dejé mensaje ',
            // Así lo manda el front (toISOString, en UTC).
            'occurred_at' => '2026-12-22T18:30:00.000Z',
        ])->assertCreated();

        // Se guarda en la hora de la app, no corrida por la zona.
        $this->assertSame(
            \Carbon\CarbonImmutable::parse('2026-12-22T18:30:00Z')->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
            (string) \Illuminate\Support\Facades\DB::table('activities')->value('occurred_at'),
        );

        $this->assertSame('call', $response->json('data.type'));
        $this->assertSame('no_answer', $response->json('data.outcome'));
        $this->assertSame(3, $response->json('data.duration_minutes'));
        $this->assertSame('Le dejé mensaje', $response->json('data.comment'));
        $this->assertSame($opportunity->id, $response->json('data.opportunity_id'));
        $this->assertSame($this->user->id, $response->json('data.created_by'));
        $this->assertSame(0, Note::count());
    }

    public function test_from_a_chat_it_ties_to_the_only_open_opportunity_and_with_two_open_it_stays_on_the_contact(): void
    {
        $opportunity = $this->opportunity();
        $conversation = $this->conversation();

        $fromChat = $this->postJson('/api/notes', ['conversation_id' => $conversation->id, 'body' => 'Pidió fotos'])->assertCreated();
        $this->assertSame($opportunity->id, $fromChat->json('data.opportunity_id'));

        $this->opportunity();
        $ambiguous = $this->postJson('/api/activities', ['contact_id' => $this->contact->id, 'type' => 'meeting', 'outcome' => 'held'])->assertCreated();
        $this->assertNull($ambiguous->json('data.opportunity_id'));
    }

    public function test_from_the_pipeline_panel_it_ties_to_that_opportunity_and_fills_the_contact(): void
    {
        $this->opportunity();
        $chosen = $this->opportunity();

        $activity = $this->postJson('/api/activities', ['opportunity_id' => $chosen->id, 'type' => 'videocall', 'outcome' => 'technical_issue'])->assertCreated();
        $this->assertSame($chosen->id, $activity->json('data.opportunity_id'));
        $this->assertSame($this->contact->id, $activity->json('data.contact_id'));

        $note = $this->postJson('/api/notes', ['contact_id' => $this->contact->id, 'opportunity_id' => $chosen->id, 'body' => 'Quiere 2 ambientes'])->assertCreated();
        $this->assertSame($chosen->id, $note->json('data.opportunity_id'));
    }

    public function test_outcome_must_belong_to_the_activity_type(): void
    {
        $this->postJson('/api/activities', ['contact_id' => $this->contact->id, 'type' => 'meeting', 'outcome' => 'busy'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('outcome');

        $this->postJson('/api/activities', ['contact_id' => $this->contact->id, 'type' => 'fax'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('type');
    }

    public function test_timeline_shows_the_whole_contact_or_only_one_opportunity(): void
    {
        $first = $this->opportunity();
        $second = $this->opportunity();
        $this->postJson('/api/notes', ['contact_id' => $this->contact->id, 'opportunity_id' => $first->id, 'body' => 'De la primera'])->assertCreated();
        $this->postJson('/api/activities', ['opportunity_id' => $second->id, 'type' => 'call', 'outcome' => 'answered'])->assertCreated();

        $all = collect($this->getJson("/api/contacts/{$this->contact->id}/timeline?types=note,activity")->assertOk()->json('data'));
        $this->assertCount(2, $all);

        $only = collect($this->getJson("/api/contacts/{$this->contact->id}/timeline?types=note,activity,stage&opportunity_id={$second->id}")->assertOk()->json('data'));
        $this->assertSame(['activity'], $only->where('type', '!=', 'stage')->pluck('type')->values()->all());
        $this->assertSame('answered', $only->firstWhere('type', 'activity')['outcome']);

        $other = Contact::create(['tenant_id' => $this->tenant->id, 'name' => 'Otro', 'source' => 'manual']);
        $this->getJson("/api/contacts/{$other->id}/timeline?opportunity_id={$second->id}")->assertStatus(422);
    }

    public function test_summary_counts_by_seller_type_and_outcome(): void
    {
        $seller = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $seller->assignRole('Owner');

        foreach (['answered', 'answered', 'no_answer'] as $outcome) {
            $this->postJson('/api/activities', ['contact_id' => $this->contact->id, 'type' => 'call', 'outcome' => $outcome, 'duration_minutes' => 5])->assertCreated();
        }
        Sanctum::actingAs($seller);
        $this->postJson('/api/activities', ['contact_id' => $this->contact->id, 'type' => 'meeting', 'outcome' => 'held', 'duration_minutes' => 60])->assertCreated();
        // Fuera del período: no cuenta.
        $this->postJson('/api/activities', ['contact_id' => $this->contact->id, 'type' => 'call', 'outcome' => 'busy', 'occurred_at' => now()->subDays(90)->toIso8601String()])->assertCreated();

        $rows = collect($this->getJson('/api/activities/summary')->assertOk()->json('data'));

        $this->assertSame(2, $rows->first(fn ($row) => $row['user_id'] === $this->user->id && $row['outcome'] === 'answered')['total']);
        $this->assertSame(10, $rows->first(fn ($row) => $row['user_id'] === $this->user->id && $row['outcome'] === 'answered')['minutes']);
        $this->assertSame(1, $rows->first(fn ($row) => $row['user_id'] === $this->user->id && $row['outcome'] === 'no_answer')['total']);
        $this->assertSame(60, $rows->first(fn ($row) => $row['user_id'] === $seller->id && $row['type'] === 'meeting')['minutes']);
        $this->assertNull($rows->first(fn ($row) => $row['outcome'] === 'busy'));
        $this->assertSame(1, $this->getJson('/api/activities/summary?type=meeting')->assertOk()->json('data.0.total'));
    }

    public function test_migration_moves_call_notes_to_activities_and_back(): void
    {
        $migration = require database_path('migrations/2026_12_23_000000_create_activities_and_link_notes_to_opportunities.php');
        $migration->down();

        $base = ['tenant_id' => $this->tenant->id, 'contact_id' => $this->contact->id, 'created_by' => $this->user->id, 'created_at' => '2026-12-20 10:00:00', 'updated_at' => '2026-12-20 10:00:00'];
        DB::table('notes')->insert([
            [...$base, 'kind' => 'call', 'body' => 'No atendió — Le dejé mensaje'],
            [...$base, 'kind' => 'call', 'body' => 'Volver a llamar'],
            [...$base, 'kind' => 'call', 'body' => 'Habló la hija, que vuelva el lunes'],
            [...$base, 'kind' => 'note', 'body' => 'Nota común'],
        ]);

        $migration->up();

        $this->assertSame(['Nota común'], DB::table('notes')->pluck('body')->all());
        $calls = DB::table('activities')->orderBy('id')->get();
        $this->assertSame(['no_answer', 'call_back', null], $calls->pluck('outcome')->all());
        $this->assertSame(['Le dejé mensaje', null, 'Habló la hija, que vuelva el lunes'], $calls->pluck('comment')->all());
        $this->assertSame(['call'], $calls->pluck('type')->unique()->values()->all());
        $this->assertSame($this->user->id, (int) $calls->first()->created_by);
        $this->assertStringStartsWith('2026-12-20 10:00:00', (string) $calls->first()->occurred_at);
    }

    private function opportunity(string $status = 'open'): Opportunity
    {
        return Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'pipeline_stage_id' => PipelineStage::where('tenant_id', $this->tenant->id)->orderBy('id')->value('id'),
            'title' => 'Venta',
            'status' => $status,
            'source_type' => 'manual',
        ]);
    }

    private function conversation(): Conversation
    {
        $channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Main channel',
            'status' => 'active',
        ]);

        return Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $this->contact->id,
            'status' => 'open',
        ]);
    }
}

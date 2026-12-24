<?php

namespace Tests\Feature\Api;

use App\Models\Activity;
use App\Models\Contact;
use App\Models\Note;
use App\Models\Opportunity;
use App\Models\OpportunityStageChange;
use App\Models\PipelineStage;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Historial del perfil del contacto: cada entrada con autor y hora, sin pisar las anteriores. */
class ContactHistoryTraceabilityTest extends TestCase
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

    public function test_stage_change_is_recorded_with_from_to_and_author(): void
    {
        $opportunity = Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $this->contact->id,
            'pipeline_stage_id' => $this->stage('Lead/Prospecto')->id,
            'title' => 'Ventas',
            'source_type' => 'manual',
        ]);

        $this->patchJson("/api/opportunities/{$opportunity->id}/stage", [
            'pipeline_stage_id' => $this->stage('Interesado')->id,
        ])->assertOk();

        $this->assertSame(2, OpportunityStageChange::where('opportunity_id', $opportunity->id)->count());

        $events = collect($this->getJson("/api/contacts/{$this->contact->id}/timeline?types=stage")->assertOk()->json('data'));
        $changed = $events->firstWhere('action', 'changed');
        $this->assertSame('Lead/Prospecto', $changed['from_stage']);
        $this->assertSame('Interesado', $changed['to_stage']);
        $this->assertSame('Marcos', $changed['author']);
        $this->assertSame('user', $changed['source']);

        $created = $events->firstWhere('action', 'created');
        $this->assertSame('Lead/Prospecto', $created['to_stage']);
        $this->assertNull($created['from_stage']);
    }

    public function test_a_call_is_a_new_history_entry_with_author_and_never_edits_a_previous_note(): void
    {
        $first = $this->postJson('/api/notes', ['contact_id' => $this->contact->id, 'body' => 'Primera nota'])->assertCreated();
        // Un cliente viejo que manda la llamada como nota: queda como actividad, no como nota.
        $this->postJson('/api/notes', ['contact_id' => $this->contact->id, 'body' => 'Atendió, pide cuotas', 'kind' => 'call'])->assertCreated();

        $this->assertSame('Primera nota', Note::find($first->json('data.id'))->body);
        $this->assertSame(1, Note::where('contact_id', $this->contact->id)->count());
        $this->assertSame(1, Activity::where('contact_id', $this->contact->id)->where('type', 'call')->count());

        $events = collect($this->getJson("/api/contacts/{$this->contact->id}/timeline?types=note,activity")->assertOk()->json('data'));
        $call = $events->firstWhere('type', 'activity');
        $this->assertSame('call', $call['activity_type']);
        $this->assertSame('Atendió, pide cuotas', $call['comment']);
        $this->assertSame('Marcos', $call['author']);
        $this->assertNotNull($call['occurred_at']);
        $this->assertSame('note', $events->firstWhere('body', 'Primera nota')['kind']);
    }

    public function test_unknown_note_kind_is_rejected(): void
    {
        $this->postJson('/api/notes', ['contact_id' => $this->contact->id, 'body' => 'x', 'kind' => 'fax'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('kind');
    }

    public function test_task_records_who_created_it(): void
    {
        $response = $this->postJson('/api/tasks', [
            'name' => 'Llamar por la cotización',
            'type' => 'llamado',
            'contact_id' => $this->contact->id,
            'assigned_to' => $this->user->id,
        ])->assertCreated();

        $this->assertSame($this->user->id, Task::find($response->json('data.id'))->created_by);

        $task = collect($this->getJson("/api/contacts/{$this->contact->id}/timeline?types=task")->json('data'))->first();
        $this->assertSame('Marcos', $task['author']);
    }

    private function stage(string $name): PipelineStage
    {
        return PipelineStage::where('tenant_id', $this->tenant->id)->where('name', $name)->sole();
    }
}

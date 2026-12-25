<?php

namespace Tests\Feature\LeadQualification;

use App\Jobs\SendLeadQualificationScoreJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Services\Ai\LeadQualification\LeadQualificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLeadQualifierScenario;
use Tests\TestCase;

class LeadQualificationSuggestionTest extends TestCase
{
    use BuildsLeadQualifierScenario;
    use RefreshDatabase;

    private Contact $contact;

    private Conversation $conversation;

    private Opportunity $opportunity;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQualifierScenario(Pipeline::QUALIFIER_SUGGEST);
        [$this->contact, $this->conversation] = $this->makeLead();
        $this->opportunity = $this->openOpportunity($this->contact, $this->conversation, $this->stage('Lead/Prospecto'));
        $this->say($this->conversation, 'contact', 'Quiero saber el precio del plan anual');
    }

    public function test_accepting_moves_the_lead_records_who_and_scores_it(): void
    {
        $suggestion = $this->suggest('Interesado');
        Queue::fake();
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/lead-qualifications/{$suggestion->id}/accept")
            ->assertOk()
            ->assertJsonPath('data.pipeline_stage_id', $this->stage('Interesado')->id)
            ->assertJsonPath('data.status', 'open');

        $this->assertSame(Opportunity::STAGE_SET_BY_AI_ACCEPTED, $this->opportunity->fresh()->stage_set_by);
        $suggestion->refresh();
        $this->assertSame(LeadQualification::SUGGESTION_ACCEPTED, $suggestion->suggestion_status);
        $this->assertSame($this->owner->id, $suggestion->reviewed_by);
        Queue::assertPushed(SendLeadQualificationScoreJob::class, fn ($job) => $job->qualification->is($suggestion));

        $this->getJson("/api/contacts/{$this->contact->id}/timeline?types=ai_qualification")
            ->assertOk()
            ->assertJsonPath('data.0.action', 'accepted')
            ->assertJsonPath('data.0.to_stage', 'Interesado')
            ->assertJsonPath('data.0.evidence', 'quiero saber el precio del plan anual');

        // Sin pedirlo no viene: el front que no conoce el tipo lo dibujaría como un cambio de etapa vacío.
        $defaultTypes = collect($this->getJson("/api/contacts/{$this->contact->id}/timeline")->assertOk()->json('data'))->pluck('type');
        $this->assertNotContains('ai_qualification', $defaultTypes);
    }

    public function test_rejecting_keeps_the_stage_and_a_resolved_suggestion_cannot_be_reused(): void
    {
        $suggestion = $this->suggest('Interesado');
        Sanctum::actingAs($this->owner);

        $this->postJson("/api/lead-qualifications/{$suggestion->id}/reject")->assertOk();
        $this->postJson("/api/lead-qualifications/{$suggestion->id}/accept")
            ->assertStatus(409)
            ->assertJsonPath('code', 'suggestion_not_pending');

        $this->assertSame($this->stage('Lead/Prospecto')->id, $this->opportunity->fresh()->pipeline_stage_id);
        $this->assertSame(LeadQualification::SUGGESTION_REJECTED, $suggestion->fresh()->suggestion_status);
    }

    public function test_accepting_into_a_won_stage_saves_the_sale_value_like_a_manual_move(): void
    {
        $suggestion = $this->suggest('Cliente Convertido');
        Sanctum::actingAs($this->owner);

        // El front lo lee para pedir el monto antes de aceptar.
        $this->getJson('/api/lead-qualifications')->assertJsonPath('data.0.to_stage.outcome', 'won');

        $this->postJson("/api/lead-qualifications/{$suggestion->id}/accept", ['sale_value' => 45000])
            ->assertOk()
            ->assertJsonPath('data.status', 'won')
            ->assertJsonPath('data.value', fn ($value) => (float) $value === 45000.0);

        $this->assertSame(45000.0, (float) $this->opportunity->fresh()->value);
    }

    public function test_board_shows_the_pending_suggestion_on_the_card(): void
    {
        $this->suggest('Interesado');
        Sanctum::actingAs($this->owner);

        $this->getJson("/api/opportunities/{$this->opportunity->id}")
            ->assertOk()
            ->assertJsonPath('data.pending_ai_suggestion.to_stage.name', 'Interesado')
            ->assertJsonPath('data.pending_ai_suggestion.reason', 'El cliente avanzó en la conversación.');
    }

    public function test_review_queue_lists_pending_suggestions_of_the_pipeline_with_the_lead(): void
    {
        $suggestion = $this->suggest('Interesado');
        Sanctum::actingAs($this->owner);

        $this->getJson("/api/lead-qualifications?pipeline_id={$this->pipeline->id}")
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $suggestion->id)
            ->assertJsonPath('data.0.to_stage.name', 'Interesado')
            ->assertJsonPath('data.0.opportunity.contact.name', 'Juana Pérez')
            ->assertJsonPath('data.0.opportunity.pipeline_stage.name', 'Lead/Prospecto');

        $this->getJson('/api/lead-qualifications?pipeline_id='.($this->pipeline->id + 1))->assertJsonPath('meta.total', 0);

        $this->postJson("/api/lead-qualifications/{$suggestion->id}/reject")->assertOk();
        $this->getJson('/api/lead-qualifications')->assertJsonPath('meta.total', 0);
    }

    public function test_review_queue_skips_archived_leads(): void
    {
        $this->suggest('Interesado');
        $this->opportunity->forceFill(['status' => 'archived'])->saveQuietly();
        Sanctum::actingAs($this->owner);

        $this->getJson('/api/lead-qualifications')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_review_queue_hides_other_workspaces(): void
    {
        $this->suggest('Interesado');
        Sanctum::actingAs($this->addMember($this->createWorkspace()));

        $this->getJson('/api/lead-qualifications')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_another_workspace_cannot_touch_the_suggestion(): void
    {
        $suggestion = $this->suggest('Interesado');
        $other = $this->addMember($this->createWorkspace());
        Sanctum::actingAs($other);

        $this->postJson("/api/lead-qualifications/{$suggestion->id}/accept")->assertNotFound();
        $this->assertTrue($suggestion->fresh()->isPending());
    }

    public function test_moving_the_lead_by_hand_expires_the_suggestion(): void
    {
        $suggestion = $this->suggest('Interesado');
        $this->actingAs($this->owner);

        $this->opportunity->moveToStage($this->stage('Negociación'));

        $this->assertSame(LeadQualification::SUGGESTION_EXPIRED, $suggestion->fresh()->suggestion_status);
    }

    public function test_correcting_an_automatic_move_within_48_hours_counts_as_an_error(): void
    {
        $this->pipeline->update(['ai_qualifier_mode' => Pipeline::QUALIFIER_AUTO]);
        $this->provider->willReturn($this->decision($this->stage('Interesado'), 'quiero saber el precio del plan anual', 'contact'));
        app(LeadQualificationService::class)->run($this->contact);
        $moved = LeadQualification::withoutGlobalScopes()->sole();
        $this->assertSame(LeadQualification::OUTCOME_MOVED, $moved->outcome);
        Queue::fake();

        $this->travel(3)->hours();
        $this->actingAs($this->owner);
        $this->opportunity->fresh()->moveToStage($this->stage('Lead/Prospecto'));

        $this->assertNotNull($moved->fresh()->corrected_at);
        Queue::assertPushed(SendLeadQualificationScoreJob::class);
    }

    public function test_stale_suggestions_and_deleted_target_stages_expire(): void
    {
        $stale = $this->suggest('Interesado');
        $this->travel(8)->days();
        $this->artisan('lead-qualifier:expire-suggestions')->assertSuccessful();
        $this->assertSame(LeadQualification::SUGGESTION_EXPIRED, $stale->fresh()->suggestion_status);

        $fresh = $this->suggest('Partner/Colega/Proveedor');
        Sanctum::actingAs($this->owner);
        $this->deleteJson('/api/pipeline-stages/'.$this->stage('Partner/Colega/Proveedor')->id)->assertNoContent();
        $this->assertSame(LeadQualification::SUGGESTION_EXPIRED, $fresh->fresh()->suggestion_status);
    }

    private function suggest(string $stageName): LeadQualification
    {
        $this->provider->willReturn($this->decision($this->stage($stageName), 'quiero saber el precio del plan anual', 'contact'));
        app(LeadQualificationService::class)->run($this->contact);

        return LeadQualification::withoutGlobalScopes()->pending()->sole();
    }
}

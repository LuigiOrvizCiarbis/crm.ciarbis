<?php

namespace Tests\Feature\LeadQualification;

use App\Jobs\QualifyLeadJob;
use App\Models\AiConfig;
use App\Models\LeadQualification;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsLeadQualifierScenario;
use Tests\TestCase;

class PipelineAiQualifierSettingsTest extends TestCase
{
    use BuildsLeadQualifierScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQualifierScenario();
        $this->pipeline->update(['ai_qualifier_mode' => null]);
        Sanctum::actingAs($this->owner);
    }

    public function test_cannot_be_turned_on_outside_the_pilot(): void
    {
        config(['services.ai.qualifier.pilot_tenant_ids' => '']);

        $this->putJson("/api/pipelines/{$this->pipeline->id}", ['ai_qualifier_mode' => 'suggest'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'qualifier_unavailable');
    }

    public function test_turns_on_in_suggest_mode_with_business_context_and_stage_criteria(): void
    {
        $this->putJson("/api/pipelines/{$this->pipeline->id}", [
            'ai_qualifier_mode' => 'suggest',
            'ai_qualifier_context' => 'Vendemos botines y camisetas por WhatsApp.',
        ])->assertOk()->assertJsonPath('ai_qualifier_mode', 'suggest');

        $stage = $this->stage('Interesado');
        $this->putJson("/api/pipeline-stages/{$stage->id}", ['ai_criteria' => 'Pidió talle o precio.', 'ai_locked' => true])
            ->assertOk()
            ->assertJsonPath('ai_criteria', 'Pidió talle o precio.')
            ->assertJsonPath('ai_locked', true);
    }

    public function test_won_stages_are_locked_for_the_ai_unless_explicitly_unlocked(): void
    {
        $created = $this->postJson('/api/pipeline-stages', ['name' => 'Vendido', 'pipeline_id' => $this->pipeline->id, 'outcome' => 'won'])
            ->assertCreated()->json('id');
        $unlocked = $this->postJson('/api/pipeline-stages', ['name' => 'Vendido sin candado', 'pipeline_id' => $this->pipeline->id, 'outcome' => 'won', 'ai_locked' => false])
            ->assertCreated()->json('id');
        $switched = $this->postJson('/api/pipeline-stages', ['name' => 'Cobrado', 'pipeline_id' => $this->pipeline->id])->assertCreated()->json('id');
        $switchedUnlocked = $this->postJson('/api/pipeline-stages', ['name' => 'Cobrado sin candado', 'pipeline_id' => $this->pipeline->id])->assertCreated()->json('id');

        $this->putJson("/api/pipeline-stages/{$switched}", ['outcome' => 'won'])->assertOk();
        $this->putJson("/api/pipeline-stages/{$switchedUnlocked}", ['outcome' => 'won', 'ai_locked' => false])->assertOk();

        $locked = PipelineStage::withoutGlobalScopes()->whereIn('id', [$created, $unlocked, $switched, $switchedUnlocked])->pluck('ai_locked', 'id');
        $this->assertSame(
            [$created => true, $unlocked => false, $switched => true, $switchedUnlocked => false],
            [$created => $locked[$created], $unlocked => $locked[$unlocked], $switched => $locked[$switched], $switchedUnlocked => $locked[$switchedUnlocked]],
        );
    }

    public function test_auto_mode_without_meeting_the_goal_requires_an_explicit_acknowledgement(): void
    {
        $this->putJson("/api/pipelines/{$this->pipeline->id}", ['ai_qualifier_mode' => 'auto'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'qualifier_not_validated');

        $this->putJson("/api/pipelines/{$this->pipeline->id}", ['ai_qualifier_mode' => 'auto', 'acknowledge_unvalidated' => true])
            ->assertOk();

        $pipeline = $this->pipeline->fresh();
        $this->assertSame(Pipeline::QUALIFIER_AUTO, $pipeline->ai_qualifier_mode);
        $this->assertSame($this->owner->id, $pipeline->ai_qualifier_auto_enabled_by);
        $this->assertFalse($pipeline->ai_qualifier_auto_validated);
    }

    public function test_auto_mode_is_validated_once_the_pipeline_meets_the_goal(): void
    {
        $this->pipeline->update(['ai_qualifier_mode' => 'suggest']);
        $this->seedReviews(accepted: 37, rejected: 3);

        $this->getJson("/api/pipelines/{$this->pipeline->id}/ai-qualifier/stats")
            ->assertOk()
            ->assertJsonPath('data.reviewed', 40)
            ->assertJsonPath('data.accepted', 37)
            ->assertJsonPath('data.ready_for_auto', true)
            ->assertJsonPath('data.available', true);

        $this->putJson("/api/pipelines/{$this->pipeline->id}", ['ai_qualifier_mode' => 'auto'])->assertOk();
        $this->assertTrue($this->pipeline->fresh()->ai_qualifier_auto_validated);
    }

    public function test_turning_it_off_expires_pending_suggestions(): void
    {
        $this->pipeline->update(['ai_qualifier_mode' => 'suggest']);
        $this->seedReviews(accepted: 0, rejected: 0, pending: 1);

        $this->putJson("/api/pipelines/{$this->pipeline->id}", ['ai_qualifier_mode' => null])->assertOk();

        $this->assertSame(0, LeadQualification::withoutGlobalScopes()->pending()->count());
    }

    public function test_drafts_the_business_context_from_what_the_workspace_already_loaded_without_saving_it(): void
    {
        AiConfig::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->update(['system_prompt' => 'Sos el asistente de una tienda de camisetas de fútbol.']);
        Product::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'name' => 'Camiseta Boca 2026', 'price' => 30000, 'is_active' => true]);
        $this->provider->summary = '"Tienda online de camisetas de fútbol; atiende primero un bot."';

        $this->postJson("/api/pipelines/{$this->pipeline->id}/ai-qualifier/context-draft")
            ->assertOk()
            ->assertJsonPath('data.context', 'Tienda online de camisetas de fútbol; atiende primero un bot.');

        $sent = $this->provider->summarized[0]['content'];
        $this->assertStringContainsString('Sos el asistente de una tienda de camisetas', $sent);
        $this->assertStringContainsString('Camiseta Boca 2026', $sent);
        // El contexto es del embudo: Ventas y Postventa no pueden salir iguales.
        $this->assertStringContainsString("EMBUDO: {$this->pipeline->name}", $sent);
        $this->assertStringContainsString($this->stage('Interesado')->name, $sent);
        $this->assertNull($this->pipeline->fresh()->ai_qualifier_context);
    }

    public function test_context_draft_without_anything_to_start_from_does_not_call_the_ai(): void
    {
        $this->postJson("/api/pipelines/{$this->pipeline->id}/ai-qualifier/context-draft")
            ->assertStatus(422)
            ->assertJsonPath('code', 'no_sources');

        $this->assertSame([], $this->provider->summarized);
    }

    public function test_criteria_draft_describes_the_stage_against_the_rest_of_the_pipeline(): void
    {
        $stage = $this->stage('Interesado');
        $this->provider->summary = 'Pidió talle, precio o forma de pago de un producto concreto.';

        $this->postJson("/api/pipeline-stages/{$stage->id}/ai-criteria-draft")
            ->assertOk()
            ->assertJsonPath('data.criteria', 'Pidió talle, precio o forma de pago de un producto concreto.');

        $sent = $this->provider->summarized[0]['content'];
        $this->assertStringContainsString("ETAPA A DESCRIBIR: {$stage->name} (en curso)", $sent);
        $this->assertStringContainsString('(venta ganada)', $sent);

        $this->provider->summary = null;
        $this->postJson("/api/pipeline-stages/{$stage->id}/ai-criteria-draft")
            ->assertStatus(502)
            ->assertJsonPath('code', 'draft_failed');
    }

    public function test_initial_analysis_estimates_and_queues_only_in_suggest_mode(): void
    {
        $this->pipeline->update(['ai_qualifier_mode' => 'auto']);
        [$contact, $conversation] = $this->makeLead();
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'), ['last_activity_at' => now()->subDays(3)]);
        [$stale, $staleConversation] = $this->makeLead('Viejo');
        $this->openOpportunity($stale, $staleConversation, $this->stage('Lead/Prospecto'), ['last_activity_at' => now()->subDays(60)]);

        $this->getJson("/api/pipelines/{$this->pipeline->id}/ai-qualifier/backfill")
            ->assertOk()
            ->assertJsonPath('data.opportunities', 1)
            ->assertJsonPath('data.contacts', 1);

        Queue::fake();
        $this->postJson("/api/pipelines/{$this->pipeline->id}/ai-qualifier/backfill")
            ->assertStatus(202)
            ->assertJsonPath('data.queued_contacts', 1);

        Queue::assertPushed(QualifyLeadJob::class, fn (QualifyLeadJob $job) => $job->contactId === $contact->id && $job->forceSuggest);
    }

    public function test_backfill_is_locked_per_pipeline_and_throttled_per_workspace(): void
    {
        $this->pipeline->update(['ai_qualifier_mode' => 'suggest']);
        [$contact, $conversation] = $this->makeLead();
        $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'), ['last_activity_at' => now()->subDay()]);
        Queue::fake();
        $url = "/api/pipelines/{$this->pipeline->id}/ai-qualifier/backfill";

        $this->postJson($url)->assertStatus(202);
        $this->postJson($url)->assertStatus(409)->assertJsonPath('code', 'backfill_running');
        $this->getJson($url)->assertOk()->assertJsonPath('data.running_until', fn ($value) => $value !== null);
        Queue::assertPushed(QualifyLeadJob::class, 1);

        // Cuando el anterior terminó, el límite por hora sigue valiendo para todo el workspace.
        foreach (range(1, 2) as $_) {
            Cache::forget('lead-qualifier:backfill:'.$this->pipeline->id);
            $this->postJson($url)->assertStatus(202);
        }
        Cache::forget('lead-qualifier:backfill:'.$this->pipeline->id);
        $this->postJson($url)->assertStatus(429)->assertJsonPath('code', 'backfill_throttled');
        Queue::assertPushed(QualifyLeadJob::class, 3);
    }

    private function seedReviews(int $accepted, int $rejected, int $pending = 0): void
    {
        [$contact, $conversation] = $this->makeLead();
        $statuses = [
            ...array_fill(0, $accepted, LeadQualification::SUGGESTION_ACCEPTED),
            ...array_fill(0, $rejected, LeadQualification::SUGGESTION_REJECTED),
            ...array_fill(0, $pending, LeadQualification::SUGGESTION_PENDING),
        ];

        foreach ($statuses as $status) {
            // Una oportunidad por fila: el índice admite una sola pendiente por oportunidad.
            $opportunity = $this->openOpportunity($contact, $conversation, $this->stage('Lead/Prospecto'));
            LeadQualification::create([
                'tenant_id' => $this->tenant->id,
                'opportunity_id' => $opportunity->id,
                'pipeline_id' => $this->pipeline->id,
                'from_stage_id' => $this->stage('Lead/Prospecto')->id,
                'to_stage_id' => $this->stage('Interesado')->id,
                'outcome' => LeadQualification::OUTCOME_SUGGESTED,
                'suggestion_status' => $status,
            ]);
        }
    }
}

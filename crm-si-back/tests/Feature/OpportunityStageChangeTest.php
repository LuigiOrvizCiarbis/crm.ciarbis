<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Contact;
use App\Models\Opportunity;
use App\Models\OpportunityStageChange;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OpportunityStageChangeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenantWithRoles();
    }

    public function test_stage_changes_are_recorded_on_create_and_stage_update_only(): void
    {
        $user = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::ADMIN]);
        $user->assignRole('Owner');
        $seller = User::factory()->create(['tenant_id' => $this->tenant->id, 'role' => UserRole::EMPLOYEE]);
        $lead = $this->stage('Lead/Prospecto');
        $interested = $this->stage('Interesado');
        $contact = Contact::create(['tenant_id' => $this->tenant->id, 'name' => 'Ana', 'source' => 'whatsapp']);

        $opportunity = Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'pipeline_stage_id' => $lead->id,
            'assigned_to' => $seller->id,
            'title' => 'Venta',
            'status' => 'open',
            'value' => 100,
        ]);

        $created = OpportunityStageChange::withoutGlobalScopes()->sole();
        $this->assertSame($opportunity->id, $created->opportunity_id);
        $this->assertSame($this->tenant->id, $created->tenant_id);
        $this->assertSame($lead->pipeline_id, $created->pipeline_id);
        $this->assertNull($created->from_stage_id);
        $this->assertSame($lead->id, $created->to_stage_id);
        $this->assertNull($created->set_by);
        $this->assertNull($created->changed_by);

        Sanctum::actingAs($user);
        $opportunity->update(['pipeline_stage_id' => $interested->id]);

        $moved = OpportunityStageChange::withoutGlobalScopes()->latest('id')->first();
        $this->assertSame(2, OpportunityStageChange::withoutGlobalScopes()->count());
        $this->assertSame($lead->id, $moved->from_stage_id);
        $this->assertSame($interested->id, $moved->to_stage_id);
        $this->assertSame($user->id, $moved->changed_by);
        $this->assertSame(Opportunity::STAGE_SET_BY_USER, $moved->set_by);
        $this->assertSame($seller->id, $moved->assigned_to);

        // Misma instancia, otro save: no se registra nada sin cambio de etapa.
        $opportunity->update(['title' => 'Venta grande']);
        $this->assertSame(2, OpportunityStageChange::withoutGlobalScopes()->count());
    }

    private function stage(string $name): PipelineStage
    {
        return PipelineStage::where('tenant_id', $this->tenant->id)->where('name', $name)->firstOrFail();
    }
}

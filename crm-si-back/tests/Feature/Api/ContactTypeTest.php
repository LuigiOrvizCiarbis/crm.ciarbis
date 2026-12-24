<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PermissionCatalog;
use App\Support\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ContactTypeTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private PipelineStage $open;

    private PipelineStage $won;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->owner, $this->tenant] = $this->createOwner();
        Sanctum::actingAs($this->owner);

        $pipeline = Pipeline::defaultFor($this->tenant->id);
        $this->open = $this->makeStage($pipeline, 'Nuevo');
        $this->won = $this->makeStage($pipeline, 'Vendido', PipelineStage::OUTCOME_WON);
    }

    public function test_winning_in_the_default_pipeline_makes_the_contact_a_customer(): void
    {
        $contact = $this->makeContact();
        $opportunity = $this->makeOpportunity($contact, $this->open);

        $opportunity->moveToStage($this->won);

        $contact->refresh();
        $this->assertSame('customer', $contact->contact_type->value);
        $this->assertSame(Contact::TYPE_SET_BY_SYSTEM, $contact->contact_type_set_by);
        $this->assertSame(now()->toDateString(), $contact->customer_since->toDateString());
    }

    public function test_winning_in_a_pipeline_that_does_not_convert_keeps_the_lead(): void
    {
        $claims = Pipeline::create(['tenant_id' => $this->tenant->id, 'name' => 'Reclamos', 'is_default' => false]);
        $solved = $this->makeStage($claims, 'Resuelto', PipelineStage::OUTCOME_WON);
        $contact = $this->makeContact();

        $this->makeOpportunity($contact, $solved);

        $this->assertSame('lead', $contact->fresh()->contact_type->value);
    }

    public function test_turning_the_option_off_does_not_undo_past_wins(): void
    {
        $sales = Pipeline::defaultFor($this->tenant->id);
        $claims = Pipeline::create(['tenant_id' => $this->tenant->id, 'name' => 'Reclamos', 'is_default' => false]);
        $solved = $this->makeStage($claims, 'Resuelto', PipelineStage::OUTCOME_WON);
        $contact = $this->makeContact();
        $this->makeOpportunity($contact, $this->won);

        $this->putJson("/api/pipelines/{$sales->id}", ['converts_to_customer' => false])->assertOk();
        $claim = $this->makeOpportunity($contact, $solved);
        $claim->moveToStage($this->makeStage($claims, 'Abierto'));

        $this->assertSame('customer', $contact->fresh()->contact_type->value);
    }

    public function test_a_win_promotes_a_contact_marked_lead_by_hand(): void
    {
        $contact = $this->makeContact();
        $this->makeOpportunity($contact, $this->won);
        $this->putJson("/api/contacts/{$contact->id}", ['contact_type' => 'other'])->assertOk();
        $this->putJson("/api/contacts/{$contact->id}", ['contact_type' => 'lead'])->assertOk();
        $this->assertSame(Contact::TYPE_SET_BY_MANUAL, $contact->fresh()->contact_type_set_by);

        $this->makeOpportunity($contact, $this->won);

        $this->assertSame('customer', $contact->fresh()->contact_type->value);
    }

    public function test_reopening_the_only_win_returns_a_system_customer_to_lead(): void
    {
        $contact = $this->makeContact();
        $opportunity = $this->makeOpportunity($contact, $this->won);
        $this->assertSame('customer', $contact->fresh()->contact_type->value);

        $opportunity->moveToStage($this->open);

        $contact->refresh();
        $this->assertSame('lead', $contact->contact_type->value);
        $this->assertNull($contact->customer_since);
    }

    public function test_reopening_one_win_keeps_the_customer_while_another_win_remains(): void
    {
        $contact = $this->makeContact();
        $first = $this->makeOpportunity($contact, $this->won);
        $this->makeOpportunity($contact, $this->won);

        $first->moveToStage($this->open);

        $this->assertSame('customer', $contact->fresh()->contact_type->value);
    }

    public function test_undoing_a_win_restores_a_manual_other(): void
    {
        $contact = $this->makeContact();
        $this->postJson('/api/contacts/bulk-type', ['ids' => [$contact->id], 'contact_type' => 'other'])->assertOk();
        $opportunity = $this->makeOpportunity($contact, $this->won);
        // Un segundo hecho mientras ya es cliente no debe perder el tipo a restaurar.
        $this->makeOpportunity($contact, $this->won)->delete();
        $this->assertSame('customer', $contact->fresh()->contact_type->value);

        $opportunity->moveToStage($this->open);

        $contact->refresh();
        $this->assertSame('other', $contact->contact_type->value);
        $this->assertSame(Contact::TYPE_SET_BY_MANUAL, $contact->contact_type_set_by);
        $this->assertNull($contact->customer_since);
        $this->assertSame(0, $this->getJson('/api/contacts?contact_types=lead')->json('meta.total'));
    }

    public function test_deleting_the_only_win_returns_a_system_customer_to_lead(): void
    {
        $contact = $this->makeContact();
        $opportunity = $this->makeOpportunity($contact, $this->won);

        $opportunity->delete();

        $this->assertSame('lead', $contact->fresh()->contact_type->value);
    }

    public function test_a_customer_set_by_hand_survives_losing_the_win(): void
    {
        $contact = $this->makeContact();
        $opportunity = $this->makeOpportunity($contact, $this->won);
        $this->postJson('/api/contacts/bulk-type', [
            'ids' => [$contact->id],
            'contact_type' => 'customer',
            'customer_since' => '2025-03-01',
        ])->assertOk();

        $opportunity->moveToStage($this->open);

        $contact->refresh();
        $this->assertSame('customer', $contact->contact_type->value);
        $this->assertSame('2025-03-01', $contact->customer_since->toDateString());
    }

    public function test_bulk_customer_on_a_system_customer_becomes_manual_and_keeps_its_date(): void
    {
        $contact = $this->makeContact();
        $opportunity = $this->makeOpportunity($contact, $this->won);

        $this->postJson('/api/contacts/bulk-type', ['ids' => [$contact->id], 'contact_type' => 'customer'])
            ->assertOk()
            ->assertJsonPath('updated', 1);
        $opportunity->moveToStage($this->open);

        $contact->refresh();
        $this->assertSame('customer', $contact->contact_type->value);
        $this->assertSame(Contact::TYPE_SET_BY_MANUAL, $contact->contact_type_set_by);
        $this->assertSame(now()->toDateString(), $contact->customer_since->toDateString());
    }

    public function test_moving_a_won_opportunity_to_another_contact_moves_the_customer_status(): void
    {
        $from = $this->makeContact();
        $to = $this->makeContact();
        $opportunity = $this->makeOpportunity($from, $this->won);

        $opportunity->update(['contact_id' => $to->id]);

        $this->assertSame('lead', $from->fresh()->contact_type->value);
        $this->assertSame('customer', $to->fresh()->contact_type->value);
    }

    public function test_bulk_type_marks_manual_and_reports_contacts_it_cannot_update(): void
    {
        $customer = $this->makeContact();
        $other = $this->makeContact();
        [, $foreignTenant] = $this->createOwner();
        $foreign = Contact::withoutGlobalScopes()->create(['tenant_id' => $foreignTenant->id, 'name' => 'Ajeno', 'source' => 'manual']);
        Sanctum::actingAs($this->owner);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);

        $this->postJson('/api/contacts/bulk-type', ['ids' => [$customer->id, $foreign->id], 'contact_type' => 'customer'])
            ->assertOk()
            ->assertJsonPath('updated', 1)
            ->assertJsonPath('failed', 1)
            ->assertJsonPath('failures.0.id', $foreign->id);
        $this->postJson('/api/contacts/bulk-type', ['ids' => [$other->id], 'contact_type' => 'other'])->assertOk();

        $customer->refresh();
        $this->assertSame('customer', $customer->contact_type->value);
        $this->assertSame(Contact::TYPE_SET_BY_MANUAL, $customer->contact_type_set_by);
        $this->assertNull($customer->customer_since);
        $this->assertSame('other', $other->fresh()->contact_type->value);
        $this->assertSame('lead', $foreign->fresh()->contact_type->value);
    }

    public function test_resending_the_same_type_from_the_editor_is_not_a_manual_decision(): void
    {
        $contact = $this->makeContact();
        $opportunity = $this->makeOpportunity($contact, $this->won);

        $this->putJson("/api/contacts/{$contact->id}", ['name' => 'Otro nombre', 'contact_type' => 'customer'])->assertOk();
        $opportunity->moveToStage($this->open);

        $this->assertSame('lead', $contact->fresh()->contact_type->value);
    }

    public function test_list_filters_by_contact_type(): void
    {
        $lead = $this->makeContact();
        $customer = $this->makeContact();
        $other = $this->makeContact();
        $this->makeOpportunity($customer, $this->won);
        $this->postJson('/api/contacts/bulk-type', ['ids' => [$other->id], 'contact_type' => 'other'])->assertOk();

        $ids = collect($this->getJson('/api/contacts?contact_types=customer,other,bogus')->assertOk()->json('data'))->pluck('id')->all();

        $this->assertEqualsCanonicalizing([$customer->id, $other->id], $ids);
        $this->assertNotContains($lead->id, $ids);
    }

    public function test_summary_counts_customers_and_excludes_other_from_conversion(): void
    {
        $this->makeContact();
        $this->makeOpportunity($this->makeContact(), $this->won);
        $historic = $this->makeContact();
        $this->postJson('/api/contacts/bulk-type', ['ids' => [$historic->id], 'contact_type' => 'customer'])->assertOk();
        $supplier = $this->makeContact();
        $this->postJson('/api/contacts/bulk-type', ['ids' => [$supplier->id], 'contact_type' => 'other'])->assertOk();

        $this->getJson('/api/contacts/summary')
            ->assertOk()
            ->assertJsonPath('customers', 2)
            ->assertJsonPath('new_customers_this_month', 1)
            ->assertJsonPath('conversion_rate', 66.7)
            ->assertJsonMissingPath('won');
    }

    public function test_new_pipelines_do_not_convert_unless_requested(): void
    {
        $this->postJson('/api/pipelines', ['name' => 'Postventa'])->assertCreated()->assertJsonPath('converts_to_customer', false);
        $this->postJson('/api/pipelines', ['name' => 'Mayorista', 'converts_to_customer' => true])->assertCreated()->assertJsonPath('converts_to_customer', true);
        $this->assertTrue(Pipeline::defaultFor($this->tenant->id)->converts_to_customer);
    }

    public function test_promoting_a_pipeline_to_default_turns_conversion_on_unless_told_otherwise(): void
    {
        $previous = Pipeline::defaultFor($this->tenant->id);
        $create = fn (string $name): int => $this->postJson('/api/pipelines', ['name' => $name, 'stages' => [['name' => 'Entrada']]])
            ->assertCreated()->assertJsonPath('converts_to_customer', false)->json('id');
        $wholesale = $create('Mayorista');
        $support = $create('Postventa');

        $this->putJson("/api/pipelines/{$wholesale}", ['is_default' => true])->assertOk()->assertJsonPath('converts_to_customer', true);
        $this->assertTrue($previous->fresh()->converts_to_customer);

        // Reenviar is_default en el que ya lo es no pisa lo que eligió el negocio.
        $this->putJson("/api/pipelines/{$wholesale}", ['converts_to_customer' => false])->assertOk();
        $this->putJson("/api/pipelines/{$wholesale}", ['is_default' => true])->assertOk()->assertJsonPath('converts_to_customer', false);

        $this->putJson("/api/pipelines/{$support}", ['is_default' => true, 'converts_to_customer' => false])
            ->assertOk()->assertJsonPath('converts_to_customer', false);
    }

    public function test_copied_stages_keep_their_outcome_and_pipelines_report_missing_won_stage(): void
    {
        $this->postJson('/api/pipelines', [
            'name' => 'Copia',
            'stages' => [
                ['name' => 'Nuevo', 'color' => '#3B82F6'],
                ['name' => 'Vendido', 'color' => '#22C55E', 'outcome' => 'won'],
                ['name' => 'Perdido', 'color' => '#EF4444', 'outcome' => 'lost'],
            ],
        ])->assertCreated()->assertJsonPath('won_stages_count', 1);
        $this->postJson('/api/pipelines', ['name' => 'Sin cierre', 'stages' => [['name' => 'Nuevo']]])->assertCreated();

        $copy = Pipeline::where('name', 'Copia')->sole();
        $this->assertSame(['won', 'lost'], $copy->stages()->whereNotNull('outcome')->orderBy('sort_order')->pluck('outcome')->all());
        $this->assertTrue((bool) $copy->stages()->where('outcome', 'won')->value('ai_locked'));

        $counts = collect($this->getJson('/api/pipelines')->assertOk()->json())->pluck('won_stages_count', 'name');
        $this->assertSame(1, $counts['Copia']);
        $this->assertSame(0, $counts['Sin cierre']);
    }

    private function createOwner(): array
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        foreach (PermissionCatalog::all() as $name) {
            Permission::findOrCreate($name, 'web');
        }
        $registrar->forgetCachedPermissions();

        $tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        app(RoleProvisioner::class)->provisionDefaultRoles($tenant);
        $registrar->setPermissionsTeamId($tenant->id);

        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole('Owner');

        return [$user, $tenant];
    }

    private function makeStage(Pipeline $pipeline, string $name, ?string $outcome = null): PipelineStage
    {
        return PipelineStage::create([
            'tenant_id' => $this->tenant->id,
            'pipeline_id' => $pipeline->id,
            'name' => $name,
            'color' => '#64748b',
            'sort_order' => 99,
            'outcome' => $outcome,
        ]);
    }

    private function makeContact(): Contact
    {
        return Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => fake()->name(),
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'manual',
        ]);
    }

    private function makeOpportunity(Contact $contact, PipelineStage $stage): Opportunity
    {
        return Opportunity::create([
            'tenant_id' => $contact->tenant_id,
            'contact_id' => $contact->id,
            'pipeline_stage_id' => $stage->id,
            'title' => 'Oportunidad',
            'status' => 'open',
        ]);
    }
}

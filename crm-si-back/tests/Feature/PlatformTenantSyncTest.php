<?php

namespace Tests\Feature;

use App\Jobs\EvaluateAutomationEventJob;
use App\Jobs\SyncPlatformTenantJob;
use App\Models\AutomationRule;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PlatformTenantSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class PlatformTenantSyncTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $platform;

    protected function setUp(): void
    {
        parent::setUp();

        $this->platform = $this->createTenantWithRoles('BIMS');
        config(['platform.tenant_id' => $this->platform->id, 'platform.excluded_tenant_ids' => []]);
        app(PlatformTenantSyncService::class)->ensureFields();
    }

    public function test_registering_a_workspace_adds_its_owner_as_a_lead(): void
    {
        $contact = $this->contactFor($this->registerWorkspace('Taquito', 'juan@example.com'));

        $this->assertSame('Juan', $contact->name);
        $this->assertSame('juan@example.com', $contact->email);
        $this->assertSame('lead', $contact->contact_type->value);
        $this->assertEquals([
            'workspace' => 'Taquito',
            'plan' => 'Free',
            'fin_de_trial' => now()->addDays(14)->setTimezone($this->platform->fresh()->timezone)->toDateString(),
            'situacion_de_la_cuenta' => 'Vigente',
        ], $contact->custom_data);
    }

    public function test_paying_makes_it_a_customer_and_going_back_to_free_keeps_it(): void
    {
        $tenant = $this->registerWorkspace();

        $this->artisan('tenant:set-plan', ['tenant' => $tenant->id, 'plan' => 'pro'])->assertSuccessful();

        $contact = $this->contactFor($tenant);
        $this->assertSame('customer', $contact->contact_type->value);
        $this->assertSame(now()->toDateString(), $contact->customer_since->toDateString());
        $this->assertSame('Pro', $contact->custom_data['plan']);

        $this->artisan('tenant:set-plan', ['tenant' => $tenant->id, 'plan' => 'free', '--trial-days' => 5])->assertSuccessful();

        $contact->refresh();
        $this->assertSame('customer', $contact->contact_type->value);
        $this->assertSame('Free', $contact->custom_data['plan']);
        $this->assertSame(
            $tenant->fresh()->trial_ends_at->setTimezone($this->platform->fresh()->timezone)->toDateString(),
            $contact->custom_data['fin_de_trial'],
        );
    }

    public function test_an_earlier_job_that_sees_the_paid_plan_does_not_lose_the_date(): void
    {
        $tenant = $this->registerWorkspace();
        $this->travelTo('2026-12-30 23:50:00');
        Queue::fake();
        $tenant->update(['name' => 'Renombrado']);
        $tenant->update(['plan_id' => Plan::where('key', 'pro')->value('id')]);
        $jobs = Queue::pushed(SyncPlatformTenantJob::class);
        $this->assertCount(2, $jobs);

        // Corren pasada la medianoche: vale el día del cambio, no el de la ejecución.
        $this->travelTo('2026-12-31 00:10:00');
        $service = app(PlatformTenantSyncService::class);
        $jobs[0]->handle($service);
        $this->assertSame('customer', $this->contactFor($tenant)->contact_type->value);
        $this->assertNull($this->contactFor($tenant)->customer_since);

        $jobs[1]->handle($service);
        $this->assertSame('2026-12-30', $this->contactFor($tenant)->customer_since->toDateString());

        $jobs[0]->handle($service);
        $this->assertSame('2026-12-30', $this->contactFor($tenant)->customer_since->toDateString());
    }

    public function test_the_date_survives_going_back_to_free_before_the_job_runs(): void
    {
        $tenant = $this->registerWorkspace();
        Queue::fake();
        $tenant->update(['plan_id' => Plan::where('key', 'pro')->value('id')]);
        $tenant->update(['plan_id' => Plan::where('key', 'free')->value('id')]);

        Queue::pushed(SyncPlatformTenantJob::class)->each->handle(app(PlatformTenantSyncService::class));

        $contact = $this->contactFor($tenant);
        $this->assertSame('customer', $contact->contact_type->value);
        $this->assertSame(now()->toDateString(), $contact->customer_since->toDateString());
        $this->assertSame('Free', $contact->custom_data['plan']);
    }

    public function test_moving_between_paid_plans_is_not_a_new_customer(): void
    {
        $tenant = Tenant::withoutEvents(fn () => Tenant::create(['name' => 'Viejo', 'plan_id' => Plan::where('key', 'pro')->value('id')]));
        $this->artisan('platform:sync-tenants')->assertSuccessful();

        $tenant->load('plan')->update(['plan_id' => Plan::where('key', 'enterprise')->value('id')]);

        $contact = $this->contactFor($tenant);
        $this->assertSame('Enterprise', $contact->custom_data['plan']);
        $this->assertNull($contact->customer_since);
    }

    public function test_losing_a_sale_does_not_undo_a_paying_customer(): void
    {
        $tenant = $this->registerWorkspace();
        $tenant->update(['plan_id' => Plan::where('key', 'pro')->value('id')]);
        $contact = $this->contactFor($tenant);
        $this->actingAsPlatformOwner();
        $open = $this->platformStage('Abierta');
        $opportunity = $this->openOpportunity($contact, $open);

        $opportunity->moveToStage($this->platformStage('Vendida', PipelineStage::OUTCOME_WON));
        $this->assertSame(Contact::TYPE_SET_BY_PLAN, $contact->fresh()->contact_type_set_by);

        $opportunity->moveToStage($open);
        $this->assertSame('customer', $contact->fresh()->contact_type->value);
    }

    public function test_the_trial_end_is_the_day_in_the_platform_timezone(): void
    {
        $this->platform->update(['timezone' => 'Asia/Tokyo']);
        $tenant = $this->registerWorkspace();

        $tenant->update(['trial_ends_at' => Carbon::parse('2027-01-10 22:00:00', 'America/Argentina/Buenos_Aires')]);

        $this->assertSame('2027-01-11', $this->contactFor($tenant)->custom_data['fin_de_trial']);
    }

    public function test_a_type_chosen_by_hand_is_respected(): void
    {
        $tenant = $this->registerWorkspace();
        $contact = $this->contactFor($tenant);
        $contact->forceFill(['contact_type' => 'other', 'contact_type_set_by' => Contact::TYPE_SET_BY_MANUAL])->saveQuietly();

        $tenant->update(['plan_id' => Plan::where('key', 'pro')->value('id')]);

        $this->assertSame('other', $contact->fresh()->contact_type->value);
    }

    public function test_undoing_a_sale_restores_the_type_chosen_by_hand_even_on_a_paid_plan(): void
    {
        $tenant = $this->registerWorkspace();
        $contact = $this->contactFor($tenant);
        $contact->forceFill(['contact_type' => 'other', 'contact_type_set_by' => Contact::TYPE_SET_BY_MANUAL])->saveQuietly();
        $this->actingAsPlatformOwner();
        $open = $this->platformStage('Abierta');
        $opportunity = $this->openOpportunity($contact, $open);
        $opportunity->moveToStage($this->platformStage('Vendida', PipelineStage::OUTCOME_WON));
        $this->assertSame('customer', $contact->fresh()->contact_type->value);

        $tenant->update(['plan_id' => Plan::where('key', 'pro')->value('id')]);
        $tenant->update(['name' => 'Otro nombre']);
        $this->assertSame('customer', $contact->fresh()->contact_type->value);

        $opportunity->moveToStage($open);

        $contact->refresh();
        $this->assertSame('other', $contact->contact_type->value);
        $this->assertSame(Contact::TYPE_SET_BY_MANUAL, $contact->contact_type_set_by);
    }

    public function test_editing_the_workspace_keeps_what_the_team_wrote(): void
    {
        $tenant = $this->registerWorkspace();
        $contact = $this->contactFor($tenant);
        $contact->update([
            'name' => 'Juancito',
            'phone' => '+5491100000000',
            'custom_data' => [...$contact->custom_data, 'estado_del_cliente' => 'Activo', 'plan' => 'Enterprise'],
        ]);
        $version = $contact->fresh()->lock_version;

        $tenant->update(['name' => 'Nombre nuevo']);

        $contact->refresh();
        $this->assertSame('Juancito', $contact->name);
        $this->assertSame('+5491100000000', $contact->phone);
        $this->assertSame('Activo', $contact->custom_data['estado_del_cliente']);
        $this->assertSame('Nombre nuevo', $contact->custom_data['workspace']);
        $this->assertSame('Free', $contact->custom_data['plan']);
        $this->assertSame($version + 1, $contact->lock_version);
    }

    public function test_deleting_restoring_and_purging_update_the_account_status(): void
    {
        $tenant = $this->registerWorkspace();
        $contact = $this->contactFor($tenant);
        $status = fn (): string => $contact->fresh()->custom_data['situacion_de_la_cuenta'];

        $tenant->update(['status' => 'pending_deletion', 'deletion_scheduled_at' => now()->subMinute()]);
        $this->assertSame('Eliminación programada', $status());

        $tenant->update(['status' => 'active']);
        $this->assertSame('Vigente', $status());

        $tenant->update(['status' => 'pending_deletion']);
        $this->artisan('workspaces:purge')->assertSuccessful();
        $this->assertModelMissing($tenant);
        $this->assertSame('Eliminada', $status());
    }

    public function test_it_reuses_the_only_contact_with_the_owner_email(): void
    {
        $lead = $this->platformContact(['name' => 'Lead de WhatsApp', 'email' => 'JUAN@example.com']);

        $contact = $this->contactFor($this->registerWorkspace('Taquito', 'juan@example.com'));

        $this->assertSame($lead->id, $contact->id);
        $this->assertSame('Lead de WhatsApp', $contact->name);
    }

    public function test_it_creates_a_contact_when_the_email_is_ambiguous(): void
    {
        $this->platformContact(['name' => 'Uno', 'email' => 'juan@example.com']);
        $this->platformContact(['name' => 'Dos', 'email' => 'juan@example.com']);

        $this->assertSame('Juan', $this->contactFor($this->registerWorkspace('Taquito', 'juan@example.com'))->name);
    }

    public function test_an_owner_with_two_workspaces_gets_two_contacts(): void
    {
        $first = $this->registerWorkspace('Primero', 'juan@example.com');
        $owner = User::withoutGlobalScopes()->where('email', 'juan@example.com')->firstOrFail();
        $owner->forceFill(['email_verified_at' => now(), 'phone' => '+5491122334455'])->save();
        Sanctum::actingAs($owner);
        $id = $this->postJson('/api/workspaces', ['name' => 'Segundo'])->assertCreated()->json('data.id');

        $contact = $this->contactFor(Tenant::findOrFail($id));
        $this->assertNotSame($this->contactFor($first)->id, $contact->id);
        $this->assertSame('juan@example.com', $contact->email);
        $this->assertSame('+5491122334455', $contact->phone);
    }

    public function test_it_does_not_trigger_contact_automations(): void
    {
        foreach (['contact.created', 'contact.field_changed'] as $trigger) {
            AutomationRule::withoutGlobalScopes()->forceCreate([
                'tenant_id' => $this->platform->id,
                'name' => $trigger,
                'status' => 'active',
                'trigger_type' => $trigger,
                'trigger_config' => [],
                'timezone' => 'America/Argentina/Buenos_Aires',
            ]);
        }
        $tenant = Tenant::withoutEvents(fn () => Tenant::create(['name' => 'Acme', 'plan_id' => Plan::where('key', 'free')->value('id')]));
        Queue::fake();
        $service = app(PlatformTenantSyncService::class);

        $this->assertSame(PlatformTenantSyncService::CREATED, $service->sync($tenant->id));
        Tenant::withoutEvents(fn () => $tenant->update(['name' => 'Otro']));
        $this->assertSame(PlatformTenantSyncService::UPDATED, $service->sync($tenant->id));

        Queue::assertNotPushed(EvaluateAutomationEventJob::class);
    }

    public function test_the_platform_and_excluded_workspaces_are_left_out(): void
    {
        $this->platform->update(['name' => 'BIMS 2']);
        $demo = Tenant::withoutEvents(fn () => Tenant::create(['name' => 'Demo']));
        config(['platform.excluded_tenant_ids' => [$demo->id]]);
        $demo->update(['name' => 'Demo 2']);

        $this->artisan('platform:sync-tenants')->assertSuccessful();

        $this->assertSame(0, Contact::withoutGlobalScopes()->count());
    }

    public function test_nothing_happens_without_a_platform_workspace(): void
    {
        config(['platform.tenant_id' => null]);

        $this->registerWorkspace();

        $this->assertSame(0, Contact::withoutGlobalScopes()->count());
        $this->artisan('platform:sync-tenants')->assertFailed();
    }

    public function test_the_command_loads_existing_workspaces_once_and_the_dry_run_saves_nothing(): void
    {
        ContactField::withoutGlobalScopes()->where('tenant_id', $this->platform->id)->where('key', 'plan')->forceDelete();
        $registeredAt = now()->subMonths(3)->startOfSecond();
        $tenant = Tenant::withoutEvents(fn () => Tenant::forceCreate([
            'name' => 'Viejo',
            'plan_id' => Plan::where('key', 'pro')->value('id'),
            'created_at' => $registeredAt,
        ]));

        $this->artisan('platform:sync-tenants', ['--dry-run' => true])->expectsOutputToContain('created: 1')->assertSuccessful();
        $this->assertSame(0, Contact::withoutGlobalScopes()->count());
        $this->assertFalse(ContactField::withoutGlobalScopes()->where('tenant_id', $this->platform->id)->where('key', 'plan')->exists());

        $this->artisan('platform:sync-tenants')->expectsOutputToContain('created: 1')->assertSuccessful();
        $contact = $this->contactFor($tenant);
        $this->assertSame('Viejo', $contact->name);
        $this->assertSame('customer', $contact->contact_type->value);
        $this->assertNull($contact->customer_since);
        $this->assertTrue($registeredAt->equalTo($contact->created_at));

        $this->artisan('platform:sync-tenants')->expectsOutputToContain('unchanged: 1')->assertSuccessful();
        $this->assertSame(1, Contact::withoutGlobalScopes()->count());
    }

    public function test_a_contact_deleted_by_the_team_comes_back(): void
    {
        $tenant = $this->registerWorkspace();
        $this->contactFor($tenant)->delete();

        $this->artisan('platform:sync-tenants')->assertSuccessful();

        $this->assertSame('Juan', $this->contactFor($tenant)->name);
    }

    public function test_the_card_stays_editable_when_the_field_lacks_the_choice(): void
    {
        $tenant = $this->registerWorkspace();
        $this->platformField('situacion_de_la_cuenta')->update(['options' => [
            'choices' => ['Al día', 'Eliminada'],
            'choice_colors' => ['Al día' => '#00FF00'],
        ]]);
        $plan = Plan::create(['key' => 'starter', 'name' => 'Starter', 'is_active' => true, 'sort_order' => 4]);

        $tenant->update(['plan_id' => $plan->id]);

        $status = $this->platformField('situacion_de_la_cuenta')->options;
        $this->assertSame(['Al día', 'Eliminada', 'Vigente'], $status['choices']);
        $this->assertSame(['Al día' => '#00FF00'], $status['choice_colors']);
        $this->assertContains('Starter', $this->platformField('plan')->options['choices']);

        $contact = $this->contactFor($tenant);
        $this->assertSame('Starter', $contact->custom_data['plan']);
        $this->actingAsPlatformOwner();
        $this->putJson("/api/contacts/{$contact->id}", ['name' => 'Juan P.', 'custom_data' => $contact->custom_data])
            ->assertOk()->assertJsonPath('data.name', 'Juan P.');
    }

    public function test_a_field_deleted_by_the_team_is_not_restored(): void
    {
        $tenant = $this->registerWorkspace();
        $this->platformField('plan')->delete();

        $tenant->update(['plan_id' => Plan::where('key', 'pro')->value('id')]);

        $this->assertNotNull($this->platformField('plan')->deleted_at);
        $this->assertSame('Free', $this->contactFor($tenant)->custom_data['plan']);
    }

    public function test_a_field_of_another_type_is_left_alone(): void
    {
        $this->platformField('plan')->forceDelete();
        ContactField::withoutGlobalScopes()->create(['tenant_id' => $this->platform->id, 'key' => 'plan', 'label' => 'Plan', 'type' => 'number']);

        $contact = $this->contactFor($this->registerWorkspace());

        $this->assertArrayNotHasKey('plan', $contact->custom_data);
        $this->assertSame('Vigente', $contact->custom_data['situacion_de_la_cuenta']);
    }

    public function test_only_the_platform_workspace_lists_them_and_the_card_can_be_edited(): void
    {
        $tenant = $this->registerWorkspace();
        $contact = $this->contactFor($tenant);

        Sanctum::actingAs(User::withoutGlobalScopes()->findOrFail($tenant->ownerUserId()));
        $this->getJson('/api/contacts')->assertOk()->assertJsonPath('meta.total', 0);

        $this->actingAsPlatformOwner();

        $this->getJson('/api/contacts')->assertOk()->assertJsonPath('data.0.id', $contact->id);
        $this->putJson("/api/contacts/{$contact->id}", [
            'custom_data' => [...$contact->custom_data, 'estado_del_cliente' => 'Inactivo'],
        ])->assertOk()->assertJsonPath('data.custom_data.estado_del_cliente', 'Inactivo');
    }

    /** Registro público real: el owner se asigna después de crear el workspace. */
    private function registerWorkspace(string $name = 'Taquito', string $email = 'juan@example.com'): Tenant
    {
        $id = $this->postJson('/api/register', [
            'name' => 'Juan',
            'email' => $email,
            'password' => 'secreto-123',
            'password_confirmation' => 'secreto-123',
        ])->assertCreated()->json('user.tenant.id');

        $tenant = Tenant::findOrFail($id);
        $tenant->update(['name' => $name]);

        return $tenant;
    }

    private function actingAsPlatformOwner(): void
    {
        $member = User::factory()->create(['tenant_id' => $this->platform->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->platform->id);
        $member->assignRole('Owner');
        Sanctum::actingAs($member);
        $this->withHeader('X-Workspace-Id', (string) $this->platform->id);
    }

    private function platformStage(string $name, ?string $outcome = null): PipelineStage
    {
        return PipelineStage::create([
            'tenant_id' => $this->platform->id,
            'pipeline_id' => Pipeline::defaultFor($this->platform->id)->id,
            'name' => $name,
            'color' => '#64748b',
            'sort_order' => 99,
            'outcome' => $outcome,
        ]);
    }

    private function openOpportunity(Contact $contact, PipelineStage $stage): Opportunity
    {
        return Opportunity::create([
            'tenant_id' => $contact->tenant_id,
            'contact_id' => $contact->id,
            'pipeline_stage_id' => $stage->id,
            'title' => 'Upgrade',
            'status' => 'open',
        ]);
    }

    private function platformField(string $key): ContactField
    {
        return ContactField::withoutGlobalScopes()->where('tenant_id', $this->platform->id)->where('key', $key)->sole();
    }

    /** @param  array<string, mixed>  $attributes */
    private function platformContact(array $attributes): Contact
    {
        return Contact::withoutGlobalScopes()->create(['tenant_id' => $this->platform->id, 'source' => 'manual', ...$attributes]);
    }

    private function contactFor(Tenant $tenant): Contact
    {
        return Contact::withoutGlobalScopes()
            ->where('tenant_id', $this->platform->id)
            ->where('linked_tenant_id', $tenant->id)
            ->sole();
    }
}

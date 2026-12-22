<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactOrigin;
use App\Models\Conversation;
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

/** Filtro de Origen en el Embudo: usa el origen del contacto de la oportunidad. */
class OpportunityBoardOriginFilterTest extends TestCase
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

    public function test_board_filters_by_contact_origin(): void
    {
        $stage = Pipeline::defaultFor($this->tenant->id)->stages()->whereNull('outcome')->orderBy('sort_order')->firstOrFail();
        $ventas = $this->channel('Ventas', ChannelType::WHATSAPP);
        $instagram = $this->channel('IG', ChannelType::INSTAGRAM);
        $referido = ContactOrigin::where('tenant_id', $this->tenant->id)->where('name', 'Referido')->firstOrFail();
        $manual = ContactOrigin::manualIdFor($this->tenant->id);

        $this->opportunity($stage, $this->contactFrom($ventas));
        $this->opportunity($stage, $this->contactFrom($instagram));
        $this->opportunity($stage, $this->contact(['contact_origin_id' => $referido->id, 'source' => 'manual']));
        $this->opportunity($stage, $this->contact(['contact_origin_id' => $manual, 'source' => 'manual']));

        $this->assertSame(4, $this->total($stage));
        $this->assertSame(1, $this->total($stage, 'origin_types=whatsapp'));
        $this->assertSame(1, $this->total($stage, "origin_channels={$instagram->id}"));
        $this->assertSame(1, $this->total($stage, "origins={$referido->id}"));
        // Las partes se suman: WhatsApp + Manual.
        $this->assertSame(2, $this->total($stage, "origin_types=whatsapp&origins={$manual}"));

        $this->getJson("/api/opportunities/board?pipeline_id={$stage->pipeline_id}&origins=abc")->assertUnprocessable();
    }

    private function total(PipelineStage $stage, string $query = ''): int
    {
        $board = $this->getJson("/api/opportunities/board?pipeline_id={$stage->pipeline_id}&{$query}")->assertOk()->json('data');

        return collect($board['columns'])->firstWhere('stage_id', $stage->id)['total'];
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

    private function contact(array $attributes = []): Contact
    {
        return Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Juan',
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'whatsapp',
            ...$attributes,
        ]);
    }

    /** El primer chat le fija el canal de origen al contacto. */
    private function contactFrom(Channel $channel): Contact
    {
        $contact = $this->contact();
        Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        return $contact;
    }

    private function opportunity(PipelineStage $stage, Contact $contact): Opportunity
    {
        return Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'pipeline_stage_id' => $stage->id,
            'title' => 'Venta',
            'value' => 0,
            'currency' => 'ARS',
            'last_activity_at' => now(),
        ]);
    }
}

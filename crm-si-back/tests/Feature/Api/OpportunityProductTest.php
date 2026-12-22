<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Producto y precio de la oportunidad, cargados desde el control compacto del chat. */
class OpportunityProductTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenantWithRoles();
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
    }

    public function test_free_text_product_and_price_are_saved_without_touching_the_stage(): void
    {
        $opportunity = $this->createOpportunity();
        $stageId = $opportunity->pipeline_stage_id;

        $this->putJson("/api/opportunities/{$opportunity->id}", [
            'product_id' => null,
            'product_name' => 'Smart TV 55"',
            'value' => 949000,
        ])->assertOk()
            ->assertJsonPath('data.product_name', 'Smart TV 55"')
            ->assertJsonPath('data.product_id', null);

        $fresh = $opportunity->fresh();
        $this->assertSame('Smart TV 55"', $fresh->product_name);
        $this->assertEquals(949000, (float) $fresh->value);
        $this->assertSame($stageId, $fresh->pipeline_stage_id);
    }

    public function test_catalog_product_copies_its_name_when_none_is_sent(): void
    {
        $opportunity = $this->createOpportunity();
        $product = Product::create(['tenant_id' => $this->tenant->id, 'name' => 'Heladera No Frost', 'price' => 1519000, 'is_active' => true]);

        $this->putJson("/api/opportunities/{$opportunity->id}", [
            'product_id' => $product->id,
            'product_name' => null,
            'value' => 1519000,
        ])->assertOk()
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.product_name', 'Heladera No Frost');
    }

    public function test_clearing_the_product_empties_both_fields(): void
    {
        $opportunity = $this->createOpportunity();
        $opportunity->update(['product_name' => 'Algo', 'value' => 1000]);

        $this->putJson("/api/opportunities/{$opportunity->id}", [
            'product_id' => null,
            'product_name' => '',
            'value' => null,
        ])->assertOk();

        $fresh = $opportunity->fresh();
        $this->assertNull($fresh->product_name);
        $this->assertNull($fresh->product_id);
        $this->assertNull($fresh->value);
    }

    public function test_a_product_from_another_tenant_is_rejected(): void
    {
        $opportunity = $this->createOpportunity();
        $other = Tenant::create(['name' => 'Otra '.uniqid()]);
        $foreign = Product::withoutGlobalScopes()->create(['tenant_id' => $other->id, 'name' => 'Ajeno', 'price' => 1, 'is_active' => true]);

        $this->putJson("/api/opportunities/{$opportunity->id}", ['product_id' => $foreign->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('product_id');
    }

    public function test_updating_only_the_title_keeps_the_product(): void
    {
        $opportunity = $this->createOpportunity();
        $opportunity->update(['product_name' => 'Lavarropas', 'value' => 989000]);

        $this->putJson("/api/opportunities/{$opportunity->id}", ['title' => 'Ventas'])->assertOk();

        $this->assertSame('Lavarropas', $opportunity->fresh()->product_name);
    }

    private function createOpportunity(): Opportunity
    {
        $channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Main channel',
            'status' => 'active',
        ]);
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Susana Fernández',
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'whatsapp',
        ]);
        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        return Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'conversation_id' => $conversation->id,
            'pipeline_stage_id' => PipelineStage::where('tenant_id', $this->tenant->id)->where('name', 'Interesado')->sole()->id,
            'title' => 'Ventas',
            'source_type' => 'conversation',
        ]);
    }
}

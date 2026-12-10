<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Jobs\SendMetaConversionEventJob;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MetaConversionEvent;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ConversationOpportunityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ConversationOpportunityTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Main channel',
            'status' => 'active',
        ]);
    }

    public function test_first_inbound_message_opens_opportunity_in_entry_stage(): void
    {
        $conversation = $this->createConversation();

        $this->receive($conversation);

        $opportunity = Opportunity::where('conversation_id', $conversation->id)->sole();
        $entryStage = $this->defaultPipeline()->entryStage();
        $this->assertSame('open', $opportunity->status);
        $this->assertSame($entryStage->id, $opportunity->pipeline_stage_id);
        $this->assertSame($entryStage->id, $conversation->fresh()->pipeline_stage_id);
    }

    public function test_later_messages_reuse_the_open_opportunity_and_record_activity(): void
    {
        $conversation = $this->createConversation();
        $this->receive($conversation);

        $this->travel(2)->hours();
        $this->receive($conversation);
        $this->assertSame(1, Opportunity::where('conversation_id', $conversation->id)->count());
        $this->assertTrue(Opportunity::where('conversation_id', $conversation->id)->sole()->last_activity_at->isSameMinute(now()));

        $this->travel(1)->hours();
        $this->receive($conversation, MessageDirection::OUTBOUND);
        $this->assertTrue(Opportunity::where('conversation_id', $conversation->id)->sole()->last_activity_at->isSameMinute(now()));
    }

    public function test_message_to_a_chat_with_an_open_opportunity_skips_the_opening_work(): void
    {
        $conversation = $this->createConversation();
        $this->receive($conversation);
        $this->travel(1)->minutes();
        // Mismo instante que la actividad ya registrada: el UPDATE no toca filas y decide la consulta de abiertas.
        $sameInstant = Opportunity::where('conversation_id', $conversation->id)->sole()->last_activity_at;

        foreach ([now(), $sameInstant] as $deliveredAt) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->receive($conversation, deliveredAt: $deliveredAt);
            $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
            DB::disableQueryLog();

            // Ni el pipeline predeterminado ni el bloqueo del chat: sólo se buscan al abrir una.
            $this->assertStringNotContainsString('"pipelines"', $queries);
        }
        $this->assertSame(1, Opportunity::where('conversation_id', $conversation->id)->count());
    }

    public function test_outbound_and_imported_messages_do_not_open_opportunity(): void
    {
        $conversation = $this->createConversation();

        $this->receive($conversation, MessageDirection::OUTBOUND);
        $this->receive($conversation, deliveredAt: now()->subDays(3));

        $this->assertDatabaseMissing('opportunities', ['conversation_id' => $conversation->id]);
    }

    public function test_group_messages_never_open_opportunity(): void
    {
        $group = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'kind' => 'group',
            'status' => 'open',
        ]);

        $this->receive($group);

        $this->assertDatabaseMissing('opportunities', ['conversation_id' => $group->id]);
        $this->assertNull($group->fresh()->pipeline_stage_id);
    }

    public function test_returning_contact_with_closed_opportunity_gets_a_new_one(): void
    {
        $conversation = $this->createConversation();
        $this->createOpportunity($conversation, $this->stageWithOutcome(PipelineStage::OUTCOME_LOST));

        $this->receive($conversation);

        $this->assertSame(2, Opportunity::where('conversation_id', $conversation->id)->count());
        $this->assertSame(1, Opportunity::where('conversation_id', $conversation->id)->where('status', 'open')->count());
    }

    public function test_a_recent_buyer_writing_within_the_post_sale_days_does_not_open_a_new_one(): void
    {
        $this->defaultPipeline()->update(['post_sale_days' => 30]);
        $conversation = $this->createConversation();
        $this->createOpportunity($conversation, $this->stageWithOutcome(PipelineStage::OUTCOME_WON));

        // "Gracias" o "¿cuándo llega?": es de la compra, no una venta nueva.
        $this->travel(10)->days();
        $this->receive($conversation);
        $this->assertSame(1, Opportunity::where('contact_id', $conversation->contact_id)->count());

        // Pasado el plazo vuelve a ser un negocio nuevo.
        $this->travel(21)->days();
        $this->receive($conversation);
        $this->assertSame(1, Opportunity::where('contact_id', $conversation->contact_id)->where('status', 'open')->count());
    }

    public function test_explicitly_opening_a_business_ignores_the_post_sale_days(): void
    {
        $this->defaultPipeline()->update(['post_sale_days' => 30]);
        $conversation = $this->createConversation();
        $this->createOpportunity($conversation, $this->stageWithOutcome(PipelineStage::OUTCOME_WON));

        // Como al aceptar un mail: una persona decidió que es un negocio.
        app(ConversationOpportunityService::class)->ensureOpen($conversation);

        $this->assertSame(1, Opportunity::where('conversation_id', $conversation->id)->where('status', 'open')->count());
    }

    public function test_chat_with_a_stage_and_no_opportunity_keeps_its_stage_when_the_contact_writes(): void
    {
        // Chat de antes del modelo de oportunidades, todavía sin migrar.
        $stage = $this->defaultPipeline()->stages()->whereNull('outcome')->orderBy('sort_order')->get()[2];
        $conversation = $this->createConversation($stage);

        $this->receive($conversation);

        $opportunity = Opportunity::where('conversation_id', $conversation->id)->sole();
        $this->assertSame($stage->id, $opportunity->pipeline_stage_id);
        $this->assertSame('open', $opportunity->status);
        $this->assertSame($stage->id, $conversation->fresh()->pipeline_stage_id);
    }

    public function test_chat_in_a_closing_stage_without_opportunity_opens_a_new_business(): void
    {
        config(['services.meta.conversions_api_platforms' => ['whatsapp']]);
        Queue::fake();
        $conversation = $this->createConversation($this->stageWithOutcome(PipelineStage::OUTCOME_WON));

        $this->receive($conversation);

        $opportunity = Opportunity::where('conversation_id', $conversation->id)->sole();
        $this->assertSame($this->defaultPipeline()->entryStage()->id, $opportunity->pipeline_stage_id);
        $this->assertSame('open', $opportunity->status);
        // No se inventa una venta: a Meta sólo va el lead nuevo.
        Queue::assertNotPushed(SendMetaConversionEventJob::class, fn ($job) => $job->eventName === MetaConversionEvent::PURCHASE);
    }

    public function test_moving_to_another_stage_records_activity(): void
    {
        $stages = $this->defaultPipeline()->stages()->orderBy('sort_order')->get();
        $opportunity = $this->createOpportunity($this->createConversation(), $stages[0]);
        $opportunity->forceFill(['last_activity_at' => now()->subMonth()])->save();

        $opportunity->moveToStage($stages[1]);

        $this->assertTrue($opportunity->fresh()->last_activity_at->isSameMinute(now()));
    }

    public function test_backfill_keeps_stage_of_active_chats_as_opportunities_and_clears_the_rest(): void
    {
        $stage = $this->defaultPipeline()->stages()->orderBy('sort_order')->get()[1];

        $active = $this->createConversation($stage, now()->subDays(5), ['assigned_to' => $this->user->id]);
        $stale = $this->createConversation($stage, now()->subDays(60));
        $group = Conversation::create([
            'tenant_id' => $this->tenant->id, 'channel_id' => $this->channel->id, 'kind' => 'group',
            'status' => 'open', 'pipeline_stage_id' => $stage->id, 'last_message_at' => now(),
        ]);
        $withOpportunity = $this->createConversation($stage, now()->subDays(60));
        $this->createOpportunity($withOpportunity, $stage);
        config(['services.meta.conversions_api_platforms' => ['whatsapp']]);
        Queue::fake();

        $this->artisan('opportunities:migrate-conversation-pipeline')->assertSuccessful();
        $this->artisan('opportunities:migrate-conversation-pipeline')->assertSuccessful();

        $created = Opportunity::where('conversation_id', $active->id)->sole();
        $this->assertSame($stage->id, $created->pipeline_stage_id);
        $this->assertSame($this->user->id, $created->assigned_to);
        $this->assertSame('open', $created->status);
        $this->assertSame($stage->id, $active->fresh()->pipeline_stage_id);
        $this->assertNull($stale->fresh()->pipeline_stage_id);
        $this->assertNull($group->fresh()->pipeline_stage_id);
        $this->assertSame($stage->id, $withOpportunity->fresh()->pipeline_stage_id);
        $this->assertSame(1, Opportunity::where('conversation_id', $withOpportunity->id)->count());
        $this->assertDatabaseMissing('opportunities', ['conversation_id' => $stale->id]);
        Queue::assertNotPushed(SendMetaConversionEventJob::class);
    }

    public function test_backfill_rollback_restores_previous_state(): void
    {
        $stage = $this->defaultPipeline()->entryStage();
        $active = $this->createConversation($stage, now()->subDays(5));
        $stale = $this->createConversation($stage, now()->subDays(60));
        $this->artisan('opportunities:migrate-conversation-pipeline')->assertSuccessful();

        $this->artisan('opportunities:migrate-conversation-pipeline', ['--rollback' => true])->assertSuccessful();

        $this->assertDatabaseMissing('opportunities', ['conversation_id' => $active->id]);
        $this->assertSame($stage->id, $active->fresh()->pipeline_stage_id);
        $this->assertSame($stage->id, $stale->fresh()->pipeline_stage_id);
        $this->assertDatabaseCount('opportunity_backfill_entries', 0);
    }

    public function test_backfill_dry_run_writes_nothing(): void
    {
        $stage = $this->defaultPipeline()->entryStage();
        $active = $this->createConversation($stage, now()->subDays(5));
        $stale = $this->createConversation($stage, now()->subDays(60));

        $this->artisan('opportunities:migrate-conversation-pipeline', ['--dry-run' => true])->assertSuccessful();

        $this->assertDatabaseMissing('opportunities', ['conversation_id' => $active->id]);
        $this->assertSame($stage->id, $stale->fresh()->pipeline_stage_id);
        $this->assertDatabaseCount('opportunity_backfill_entries', 0);
    }

    private function defaultPipeline(): Pipeline
    {
        return Pipeline::defaultFor($this->tenant->id);
    }

    private function stageWithOutcome(string $outcome): PipelineStage
    {
        return $this->defaultPipeline()->stages()->where('outcome', $outcome)->firstOrFail();
    }

    private function createConversation(?PipelineStage $stage = null, $lastMessageAt = null, array $attributes = []): Conversation
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Juan Pérez',
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'whatsapp',
        ]);

        return Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            'pipeline_stage_id' => $stage?->id,
            'last_message_at' => $lastMessageAt,
            ...$attributes,
        ]);
    }

    private function createOpportunity(Conversation $conversation, PipelineStage $stage): Opportunity
    {
        return Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'pipeline_stage_id' => $stage->id,
            'title' => 'Venta',
            'status' => 'open',
        ]);
    }

    private function receive(Conversation $conversation, MessageDirection $direction = MessageDirection::INBOUND, $deliveredAt = null): Message
    {
        $inbound = $direction === MessageDirection::INBOUND;

        return Message::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => $inbound ? SenderType::CONTACT : SenderType::USER,
            'sender_id' => $inbound ? $conversation->contact_id : $this->user->id,
            'content' => 'Hola',
            'message_type' => MessageType::Text,
            'direction' => $direction,
            'delivered_at' => $deliveredAt ?? now(),
        ]);
    }
}

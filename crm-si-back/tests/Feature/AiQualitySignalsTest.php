<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Enums\UserRole;
use App\Jobs\SendAiSignalScoreJob;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\HumanHandoff;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\Observability\Langfuse\LangfuseNames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiQualitySignalsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();

        config(['langfuse.enabled' => true, 'langfuse.environment' => 'production']);
        Queue::fake([SendAiSignalScoreJob::class]);

        $tenant = $this->createTenantWithRoles();
        $this->user = User::factory()->create(['tenant_id' => $tenant->id, 'role' => UserRole::ADMIN]);
        $this->user->assignRole('Owner');
        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $this->user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Main channel',
            'status' => 'active',
        ]);
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Jane Doe', 'phone' => '5492235112208', 'source' => 'whatsapp']);
        $this->conversation = Conversation::create([
            'tenant_id' => $tenant->id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            'ai_autoreply_enabled' => true,
        ]);
    }

    public function test_operator_writing_right_after_an_ai_reply_is_an_intervention(): void
    {
        $reply = $this->aiReply();

        $this->travel(5)->minutes();
        $this->operatorMessage();

        Queue::assertPushed(SendAiSignalScoreJob::class, fn (SendAiSignalScoreJob $job) => $job->name === LangfuseNames::OPERATOR_INTERVENED
            && $job->value === true
            && $job->scoreId() === "crm-production-ai-msg-{$reply->id}-operator_intervened"
            && $job->trace->traceId === $reply->ai_trace_id
            && $job->trace->observationId === $reply->ai_observation_id
            && $job->timestamp->equalTo($reply->created_at));
    }

    public function test_only_the_first_operator_message_after_the_reply_counts(): void
    {
        $this->aiReply();

        $this->travel(2)->minutes();
        $this->operatorMessage();
        $this->operatorMessage();

        Queue::assertPushedTimes(SendAiSignalScoreJob::class, 1);
    }

    public function test_operator_writing_after_the_window_is_a_follow_up_not_an_intervention(): void
    {
        $this->aiReply();

        $this->travel(31)->minutes();
        $this->operatorMessage();

        Queue::assertNotPushed(SendAiSignalScoreJob::class);
    }

    public function test_answering_a_handoff_is_not_an_intervention(): void
    {
        $this->aiReply();
        HumanHandoff::create([
            'tenant_id' => $this->conversation->tenant_id,
            'conversation_id' => $this->conversation->id,
            'channel_id' => $this->conversation->channel_id,
            'reason' => 'customer_requested_human',
            'status' => 'pending',
        ]);

        $this->travel(5)->minutes();
        $this->operatorMessage();

        Queue::assertNotPushed(SendAiSignalScoreJob::class);
        $this->assertSame('resolved', $this->conversation->humanHandoffs()->sole()->status);
    }

    public function test_turning_the_bot_off_right_after_an_ai_reply_is_recorded(): void
    {
        $reply = $this->aiReply();
        Sanctum::actingAs($this->user);

        $this->travel(5)->minutes();
        $this->patchJson("/api/conversations/{$this->conversation->id}/ai-autoreply", ['enabled' => false])->assertOk();
        // Ya estaba apagado: no es una decisión nueva sobre la respuesta.
        $this->patchJson("/api/conversations/{$this->conversation->id}/ai-autoreply", ['enabled' => false])->assertOk();

        Queue::assertPushedTimes(SendAiSignalScoreJob::class, 1);
        Queue::assertPushed(SendAiSignalScoreJob::class, fn (SendAiSignalScoreJob $job) => $job->name === LangfuseNames::BOT_DISABLED
            && $job->scoreId() === "crm-production-ai-msg-{$reply->id}-bot_disabled");
    }

    public function test_bulk_turning_the_bot_off_is_not_recorded(): void
    {
        $this->aiReply();
        Sanctum::actingAs($this->user);

        $this->postJson('/api/conversations/bulk-ai-autoreply', ['ids' => [$this->conversation->id], 'enabled' => false])->assertOk();

        $this->assertFalse($this->conversation->fresh()->ai_autoreply_enabled);
        Queue::assertNotPushed(SendAiSignalScoreJob::class);
    }

    public function test_winning_the_opportunity_of_an_ai_conversation_is_its_outcome(): void
    {
        $reply = $this->aiReply();
        $opportunity = Opportunity::create([
            'tenant_id' => $this->conversation->tenant_id,
            'contact_id' => $this->conversation->contact_id,
            'conversation_id' => $this->conversation->id,
            'title' => 'Venta',
            'status' => 'open',
            'source_type' => 'manual',
        ]);
        Queue::assertNotPushed(SendAiSignalScoreJob::class);

        // Días después: el resultado no tiene ventana de tiempo.
        $this->travel(3)->days();
        $won = PipelineStage::create(['tenant_id' => $this->conversation->tenant_id, 'name' => 'Ganado', 'outcome' => PipelineStage::OUTCOME_WON]);
        $opportunity->update(['pipeline_stage_id' => $won->id]);

        Queue::assertPushed(SendAiSignalScoreJob::class, fn (SendAiSignalScoreJob $job) => $job->name === LangfuseNames::CONVERSATION_OUTCOME
            && $job->value === 'won'
            && $job->scoreId() === "crm-production-ai-msg-{$reply->id}-opportunity-{$opportunity->id}-conversation_outcome"
            && $job->trace->traceId === $reply->ai_trace_id);
    }

    public function test_no_signals_when_langfuse_is_off(): void
    {
        config(['langfuse.enabled' => false]);
        $this->aiReply();

        $this->travel(5)->minutes();
        $this->operatorMessage();

        Queue::assertNotPushed(SendAiSignalScoreJob::class);
    }

    public function test_operator_explains_why_they_took_over(): void
    {
        $reply = $this->aiReply();
        Sanctum::actingAs($this->user);

        $this->putJson("/api/messages/{$reply->id}/ai-intervention-reason", ['reason' => 'other', 'comment' => 'Ofreció un envío que no hacemos.'])
            ->assertNoContent();

        Queue::assertPushed(SendAiSignalScoreJob::class, fn (SendAiSignalScoreJob $job) => $job->name === LangfuseNames::INTERVENTION_REASON
            && $job->value === 'other'
            && $job->comment === 'Ofreció un envío que no hacemos.'
            && $job->scoreId() === "crm-production-ai-msg-{$reply->id}-intervention_reason");
    }

    public function test_intervention_reason_must_be_a_known_one(): void
    {
        $reply = $this->aiReply();
        Sanctum::actingAs($this->user);

        $this->putJson("/api/messages/{$reply->id}/ai-intervention-reason", ['reason' => 'bored'])->assertUnprocessable();

        Queue::assertNotPushed(SendAiSignalScoreJob::class);
    }

    public function test_intervention_reason_only_applies_to_ai_replies(): void
    {
        $message = $this->operatorMessage();
        Sanctum::actingAs($this->user);

        $this->putJson("/api/messages/{$message->id}/ai-intervention-reason", ['reason' => 'wrong_answer'])->assertUnprocessable();
    }

    public function test_user_from_other_tenant_cannot_explain_an_intervention(): void
    {
        $reply = $this->aiReply();
        $outsider = User::factory()->create(['tenant_id' => $this->createTenantWithRoles('Otra')->id, 'role' => UserRole::ADMIN]);
        $outsider->assignRole('Owner');
        Sanctum::actingAs($outsider);

        $this->putJson("/api/messages/{$reply->id}/ai-intervention-reason", ['reason' => 'wrong_answer'])->assertForbidden();

        Queue::assertNotPushed(SendAiSignalScoreJob::class);
    }

    private function aiReply(): Message
    {
        return Message::create([
            'tenant_id' => $this->conversation->tenant_id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => SenderType::SYSTEM,
            'content' => 'Hola, sí tenemos stock.',
            'message_type' => MessageType::Text,
            'direction' => MessageDirection::OUTBOUND,
            'ai_trace_id' => str_repeat('a', 32),
            'ai_observation_id' => str_repeat('b', 16),
        ])->fresh();
    }

    private function operatorMessage(): Message
    {
        return Message::create([
            'tenant_id' => $this->conversation->tenant_id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $this->user->id,
            'content' => 'Te confirmo el precio.',
            'message_type' => MessageType::Text,
            'direction' => MessageDirection::OUTBOUND,
        ]);
    }
}

<?php

namespace Tests\Feature\LeadQualification;

use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Jobs\QualifyLeadJob;
use App\Models\Conversation;
use App\Models\LeadQualification;
use App\Models\Message;
use App\Services\Ai\LeadQualification\LeadQualificationService;
use App\Services\Ai\LeadQualification\LeadQualifierEligibility;
use App\Services\Ai\LeadQualification\LeadTranscriptBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\BuildsLeadQualifierScenario;
use Tests\TestCase;

class LeadQualifierTriggerTest extends TestCase
{
    use BuildsLeadQualifierScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpQualifierScenario();
    }

    public function test_a_burst_of_customer_and_seller_messages_queues_a_single_analysis(): void
    {
        [, $conversation] = $this->makeLead();
        Queue::fake();

        $this->createMessage($conversation, SenderType::CONTACT, MessageDirection::INBOUND);
        $this->createMessage($conversation, SenderType::USER, MessageDirection::OUTBOUND);
        $this->createMessage($conversation, SenderType::CONTACT, MessageDirection::INBOUND);

        Queue::assertPushed(QualifyLeadJob::class, 1);
    }

    public function test_bot_messages_and_tenants_outside_the_pilot_do_not_queue(): void
    {
        [, $conversation] = $this->makeLead();
        Queue::fake();

        $this->createMessage($conversation, SenderType::SYSTEM, MessageDirection::OUTBOUND);
        config(['services.ai.qualifier.pilot_tenant_ids' => '9999']);
        $this->createMessage($conversation, SenderType::CONTACT, MessageDirection::INBOUND);

        Queue::assertNotPushed(QualifyLeadJob::class);
    }

    public function test_imported_history_does_not_queue_and_keeps_its_original_dates(): void
    {
        [$contact, $conversation] = $this->makeLead();
        Queue::fake();

        // Coexistencia: el historial llega hoy (created_at) con la fecha real en delivered_at.
        $this->createMessage($conversation, SenderType::CONTACT, MessageDirection::INBOUND, deliveredAt: now()->subMonths(3), content: 'quiero el plan anual');
        $this->createMessage($conversation, SenderType::CONTACT, MessageDirection::INBOUND, deliveredAt: now()->subDays(5), content: 'sigo interesado');

        Queue::assertNotPushed(QualifyLeadJob::class);

        // Lo de hace tres meses queda fuera de la ventana; lo de hace cinco días lleva su fecha real.
        $lines = app(LeadTranscriptBuilder::class)->build($contact);
        $this->assertCount(1, $lines);
        $this->assertSame('sigo interesado', $lines[0]->text);
        $this->assertSame(now()->subDays(5)->toDateString(), $lines[0]->at->toDateString());
    }

    public function test_the_job_waits_for_the_conversation_to_go_quiet(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $this->say($conversation, 'contact', 'Hola, quiero el precio');

        $job = (new QualifyLeadJob($this->tenant->id, $contact->id))->withFakeQueueInteractions();
        $job->handle(app(LeadQualificationService::class), app(LeadQualifierEligibility::class));

        $job->assertReleased();
        $this->assertSame([], $this->provider->calls);
    }

    public function test_runs_after_the_quiet_period_up_to_the_daily_cap(): void
    {
        config(['services.ai.qualifier.daily_cap' => 1]);
        [$contact, $conversation] = $this->makeLead();
        $this->say($conversation, 'contact', 'Hola, quiero el precio', now()->subMinutes(20));

        QualifyLeadJob::dispatchSync($this->tenant->id, $contact->id);
        QualifyLeadJob::dispatchSync($this->tenant->id, $contact->id);

        $this->assertCount(1, $this->provider->calls);
        $this->assertSame(1, LeadQualification::withoutGlobalScopes()->count());
    }

    public function test_an_initial_analysis_job_does_not_release_the_live_dedupe_mark(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $this->say($conversation, 'contact', 'Hola, quiero el precio');
        Cache::put(QualifyLeadJob::pendingKey($contact->id), true, now()->addHour());

        QualifyLeadJob::dispatchSync($this->tenant->id, $contact->id, forceSuggest: true);

        // El job en vivo sigue esperando: un mensaje nuevo no debe encolar otro.
        $this->assertTrue(Cache::has(QualifyLeadJob::pendingKey($contact->id)));
        $this->assertCount(1, $this->provider->calls);
    }

    public function test_blocked_contacts_are_never_analyzed(): void
    {
        [$contact, $conversation] = $this->makeLead();
        $this->say($conversation, 'contact', 'Hola', now()->subHour());
        $contact->forceFill(['blocked_at' => now()])->saveQuietly();

        QualifyLeadJob::dispatchSync($this->tenant->id, $contact->id);

        $this->assertSame([], $this->provider->calls);
    }

    private function createMessage(Conversation $conversation, SenderType $sender, MessageDirection $direction, ?\DateTimeInterface $deliveredAt = null, string $content = 'hola'): void
    {
        Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => $sender,
            'content' => $content,
            'message_type' => MessageType::Text,
            'direction' => $direction,
            'delivered_at' => $deliveredAt,
        ]);
    }
}

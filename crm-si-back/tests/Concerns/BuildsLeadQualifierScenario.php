<?php

namespace Tests\Concerns;

use App\Enums\AiProvider as AiProviderEnum;
use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Ai\AiProvider;
use App\Services\Ai\TenantAiProviderFactory;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\LeadQualification\FakeQualifierProvider;

/**
 * Un workspace con el embudo de fábrica, la IA configurada, el calificador
 * disponible y un lead con su conversación. Los mensajes se crean sin correr
 * jobs para que cada test dispare el análisis cuando quiere.
 */
trait BuildsLeadQualifierScenario
{
    use BuildsNotificationWorkspace;

    protected Tenant $tenant;

    protected User $owner;

    protected Pipeline $pipeline;

    protected Channel $channel;

    protected FakeQualifierProvider $provider;

    protected function setUpQualifierScenario(string $mode = Pipeline::QUALIFIER_AUTO): void
    {
        config(['services.ai.qualifier.pilot_tenant_ids' => '*']);

        $this->tenant = $this->createWorkspace();
        $this->owner = $this->addMember($this->tenant);
        $this->pipeline = Pipeline::defaultFor($this->tenant->id);
        $this->pipeline->update(['ai_qualifier_mode' => $mode]);

        $config = AiConfig::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'provider' => AiProviderEnum::CLAUDE,
            'enabled' => true,
        ]);
        $config->setEncryptedApiKey('sk-test');

        $this->channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'WhatsApp',
            'status' => 'active',
        ]);

        $this->provider = new FakeQualifierProvider;
        $this->app->instance(TenantAiProviderFactory::class, new class($this->provider) extends TenantAiProviderFactory
        {
            public function __construct(private AiProvider $provider) {}

            public function make(AiConfig $config): ?AiProvider
            {
                return $this->provider;
            }
        });
    }

    protected function stage(string $name, ?Pipeline $pipeline = null): PipelineStage
    {
        return PipelineStage::withoutGlobalScopes()
            ->where('pipeline_id', ($pipeline ?? $this->pipeline)->id)
            ->where(fn ($query) => $query->where('name', $name)->orWhere('name', 'like', $name.'%'))
            ->firstOrFail();
    }

    /** @return array{0: Contact, 1: Conversation} */
    protected function makeLead(string $name = 'Juana Pérez'): array
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'whatsapp',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);

        return [$contact, $conversation];
    }

    /** Un mensaje del cliente ('contact'), de un vendedor ('seller') o del bot ('bot'), sin disparar jobs. */
    protected function say(Conversation $conversation, string $author, string $text, ?\DateTimeInterface $at = null): Message
    {
        $fake = Queue::getFacadeRoot();
        Queue::fake();

        try {
            $message = Message::create([
                'tenant_id' => $conversation->tenant_id,
                'conversation_id' => $conversation->id,
                'sender_type' => match ($author) {
                    'contact' => SenderType::CONTACT,
                    'seller' => SenderType::USER,
                    default => SenderType::SYSTEM,
                },
                'sender_id' => $author === 'seller' ? $this->owner->id : null,
                'content' => $text,
                'message_type' => MessageType::Text,
                'direction' => $author === 'contact' ? MessageDirection::INBOUND : MessageDirection::OUTBOUND,
            ]);
        } finally {
            Queue::swap($fake);
        }

        if ($at !== null) {
            $message->forceFill(['created_at' => $at])->saveQuietly();
        }

        return $message;
    }

    protected function openOpportunity(Contact $contact, Conversation $conversation, PipelineStage $stage, array $attributes = []): Opportunity
    {
        return Opportunity::withoutGlobalScopes()->create([
            'tenant_id' => $contact->tenant_id,
            'contact_id' => $contact->id,
            'conversation_id' => $conversation->id,
            'pipeline_stage_id' => $stage->id,
            'title' => 'Consulta '.$contact->name,
            'status' => 'open',
            ...$attributes,
        ]);
    }

    /** @return array<string, mixed> */
    protected function decision(PipelineStage $stage, string $evidence = '', string $source = 'none', string $confidence = 'high', string $decision = 'move', string $factId = ''): array
    {
        return [
            'decision' => $decision,
            'stage_id' => $stage->id,
            'reason' => 'El cliente avanzó en la conversación.',
            'evidence' => $evidence,
            'evidence_source' => $source,
            'fact_id' => $factId,
            'confidence' => $confidence,
        ];
    }
}

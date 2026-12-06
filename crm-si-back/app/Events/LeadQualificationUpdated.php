<?php

namespace App\Events;

use App\Models\LeadQualification;
use App\Models\Opportunity;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * La IA movió una oportunidad, dejó una sugerencia o una persona la resolvió:
 * el Kanban y el chat se actualizan sin recargar.
 */
class LeadQualificationUpdated implements ShouldBroadcastNow
{
    public function __construct(
        public Opportunity $opportunity,
        public ?LeadQualification $pendingSuggestion,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('tenant.'.$this->opportunity->tenant_id)];
    }

    public function broadcastAs(): string
    {
        return 'lead-qualification.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'opportunity_id' => $this->opportunity->id,
            'pipeline_id' => $this->opportunity->pipeline_id,
            'pipeline_stage_id' => $this->opportunity->pipeline_stage_id,
            'conversation_id' => $this->opportunity->conversation_id,
            'status' => $this->opportunity->status,
            'stage_set_by' => $this->opportunity->stage_set_by,
            'pending_ai_suggestion' => $this->pendingSuggestion?->suggestionPayload(),
        ];
    }
}

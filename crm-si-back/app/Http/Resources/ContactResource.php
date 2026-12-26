<?php

namespace App\Http\Resources;

use App\Models\Contact;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Contact
 */
class ContactResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $latestConversation = $this->relationLoaded('conversations') ? $this->conversations->first() : null;

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'source' => $this->source,
            'branch_id' => $this->branch_id,
            'avatar_url' => $this->avatar_url,
            'avatar_source' => $this->avatar_source,
            'custom_data' => $this->custom_data ?? [],
            'contact_type' => $this->contact_type?->value,
            'contact_type_set_by' => $this->contact_type_set_by,
            'customer_since' => $this->customer_since?->toDateString(),
            'blocked_at' => $this->blocked_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'tags' => $this->whenLoaded('tags'),
            'priority_id' => $this->priority_id,
            'priority' => $this->whenLoaded('priority'),
            // Puntaje del lead del chat más reciente (0-100); null sin chat o sin puntaje.
            'lead_score' => $latestConversation?->lead_score,
            'pipeline_stage' => $this->when(
                $latestConversation && $latestConversation->relationLoaded('pipelineStage') && $latestConversation->pipelineStage,
                fn () => [
                    'id' => $latestConversation->pipelineStage->id,
                    'name' => $latestConversation->pipelineStage->name,
                ]
            ),
            'assigned_user' => $this->when(
                $latestConversation && $latestConversation->relationLoaded('assignedUser') && $latestConversation->assignedUser,
                fn () => [
                    'id' => $latestConversation->assignedUser->id,
                    'name' => $latestConversation->assignedUser->name,
                    'email' => $latestConversation->assignedUser->email,
                ]
            ),
            'conversations' => $this->whenLoaded('conversations', fn () => $this->conversations->map(fn ($conversation) => [
                'id' => $conversation->id,
                'last_message_at' => $conversation->last_message_at?->toIso8601String(),
                'last_message_content' => $conversation->last_message_content,
                // Agente: responsable del chat más reciente (columna "Agente" de Contactos).
                'channel_id' => $conversation->channel_id,
                'assigned_to' => $conversation->assigned_to,
                'assigned_user_name' => $conversation->relationLoaded('assignedUser') ? $conversation->assignedUser?->name : null,
            ])),
            'origin_channel_id' => $this->origin_channel_id,
            'contact_origin_id' => $this->contact_origin_id,
            // Origen legible: el canal real (nombre y tipo) o el origen manual del tenant.
            'origin' => $this->originPayload(),
            // Otros canales en los que tiene chat además del de origen ("también en").
            'other_channels' => $this->whenLoaded('chatChannels', fn () => $this->chatChannels
                ->reject(fn (array $channel) => $channel['id'] === (int) $this->origin_channel_id)
                ->values()),
            'opportunities' => $this->whenLoaded('opportunities', fn () => $this->opportunities->map(fn ($opportunity) => [
                'id' => $opportunity->id,
                'title' => $opportunity->title,
                'pipeline_id' => $opportunity->pipeline_id,
                'pipeline_name' => $opportunity->pipeline?->name,
                'conversation_id' => $opportunity->conversation_id,
                'status' => $opportunity->status,
                'value' => $opportunity->value !== null ? (float) $opportunity->value : null,
                'product_id' => $opportunity->product_id,
                'product_name' => $opportunity->product_name,
                'stage_set_at' => $opportunity->stage_set_at?->toIso8601String(),
                'created_at' => $opportunity->created_at?->toIso8601String(),
                'updated_at' => $opportunity->updated_at?->toIso8601String(),
                'pipeline_stage' => $opportunity->pipelineStage ? [
                    'id' => $opportunity->pipelineStage->id,
                    'name' => $opportunity->pipelineStage->name,
                    'color' => $opportunity->pipelineStage->color,
                    'outcome' => $opportunity->pipelineStage->outcome,
                ] : null,
            ])->values()),
            'ad_referrals' => AdReferralResource::collection($this->whenLoaded('adReferrals')),
        ];
    }

    /** @return array<string, mixed>|null */
    private function originPayload(): ?array
    {
        if ($this->origin_channel_id !== null && $this->relationLoaded('originChannel') && $this->originChannel) {
            $type = $this->originChannel->type;

            return [
                'kind' => 'channel',
                'id' => $this->originChannel->id,
                'name' => $this->originChannel->name,
                'channel_type' => $type instanceof \BackedEnum ? $type->value : $type,
            ];
        }

        if ($this->contact_origin_id !== null && $this->relationLoaded('contactOrigin') && $this->contactOrigin) {
            return [
                'kind' => $this->contactOrigin->kind,
                'id' => $this->contactOrigin->id,
                'name' => $this->contactOrigin->name,
                'channel_type' => null,
            ];
        }

        return null;
    }
}

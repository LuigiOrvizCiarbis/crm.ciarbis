<?php

namespace App\Services\ConversationBulk\Actions;

use App\Models\Conversation;
use App\Models\ManualAiDraft;
use App\Models\User;
use App\Services\AiTypingIndicatorService;
use App\Services\HumanHandoffService;
use Illuminate\Support\Collection;

/** Activa o desactiva la auto-respuesta de IA; el apagado masivo no cuenta como señal de calidad. */
class AiAutoreplyAction extends BaseBulkAction
{
    public function __construct(
        private HumanHandoffService $handoffs,
        private AiTypingIndicatorService $typingIndicator,
    ) {}

    public function rules(User $user): array
    {
        return ['enabled' => ['required', 'boolean']];
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        $enabled = (bool) $params['enabled'];
        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('update', $conversation));

        foreach ($authorized as $conversation) {
            $conversation->update(['ai_autoreply_enabled' => $enabled]);
            if ($enabled) {
                ManualAiDraft::cancelActiveFor($conversation->id);
                $this->handoffs->cancelActive($conversation);
            } else {
                $this->typingIndicator->stop($conversation->id);
            }
        }

        return $authorized->count();
    }

    public function summarize(array $params, array $state): array
    {
        return ['enabled' => (bool) $params['enabled']];
    }
}

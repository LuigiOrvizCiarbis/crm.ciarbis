<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;

/**
 * Etapa del chat: la de su oportunidad en el pipeline predeterminado, que la
 * copia al chat (Opportunity::saved). Los grupos no tienen etapa.
 */
class ConversationStageService
{
    /** Ubica un chat sin oportunidad en el pipeline predeterminado abriéndole una. */
    public function assign(Conversation $conversation, PipelineStage $stage, ?float $value, ?string $currency = null, ?string $title = null): void
    {
        Opportunity::create([
            'conversation_id' => $conversation->id,
            'contact_id' => $conversation->contact_id,
            'pipeline_id' => $stage->pipeline_id,
            'pipeline_stage_id' => $stage->id,
            'title' => $title ?: 'Oportunidad - '.($conversation->contact?->name ?? 'Sin nombre'),
            'status' => 'open',
            'source_type' => 'conversation',
            'value' => $value,
            'currency' => $currency ?? Opportunity::DEFAULT_CURRENCY,
        ]);
    }

    /**
     * Cambio de etapa en lote desde /chats: cada chat mueve su oportunidad del
     * pipeline predeterminado o, si no tiene, toma la etapa con una nueva. Lo
     * permitido se aplica aunque otro chat falle.
     *
     * @param  list<int>  $conversationIds
     * @param  float|null  $value  Monto de la venta; sólo se carga donde la oportunidad no tiene uno.
     * @return array{updated: int, failed: int, failures: list<array{id: int, reason: string}>}
     */
    public function bulkApply(User $user, array $conversationIds, PipelineStage $stage, ?float $value): array
    {
        $conversations = Conversation::query()->whereIn('id', $conversationIds)->get()->keyBy('id');
        $updated = 0;
        $failures = [];

        foreach ($conversationIds as $id) {
            $conversation = $conversations->get($id);
            $reason = $conversation !== null && $user->can('changeStage', $conversation)
                ? $this->placeConversationSafely($user, $conversation, $stage, $value)
                : 'No tenés permiso para cambiar la etapa de este chat.';

            if ($reason === null) {
                $updated++;
            } else {
                $failures[] = ['id' => $id, 'reason' => $reason];
            }
        }

        return [
            'updated' => $updated,
            'failed' => count($failures),
            'failures' => $failures,
        ];
    }

    /** @return string|null Motivo del fallo, o null si el chat quedó en la etapa. */
    private function placeConversationSafely(User $user, Conversation $conversation, PipelineStage $stage, ?float $value): ?string
    {
        try {
            return $this->placeConversation($user, $conversation, $stage, $value);
        } catch (\Throwable $e) {
            report($e);

            return 'No se pudo cambiar la etapa de este chat.';
        }
    }

    private function placeConversation(User $user, Conversation $conversation, PipelineStage $stage, ?float $value): ?string
    {
        if ($conversation->isGroup()) {
            return 'Los grupos no tienen etapa.';
        }

        $opportunity = Opportunity::where('conversation_id', $conversation->id)
            ->inDefaultPipeline()
            ->primaryFirst()
            ->first();

        if ($opportunity === null) {
            $this->assign($conversation, $stage, $value);

            return null;
        }

        if (! $user->can('changeStage', $opportunity)) {
            return 'No tenés permiso para mover la oportunidad de este chat.';
        }

        // Opportunity::saved lleva la etapa al chat.
        $opportunity->moveToStage($stage, $value);

        return null;
    }
}

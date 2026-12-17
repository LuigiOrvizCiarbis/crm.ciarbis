<?php

namespace App\Services;

use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Todo chat individual tiene una oportunidad abierta desde que el contacto
 * escribe (como en Kommo). La etapa vive en la oportunidad y el chat la copia
 * (Opportunity::saved). Los grupos no son un negocio con un contacto: no tienen.
 */
class ConversationOpportunityService
{
    /**
     * Un mensaje con fecha real más vieja que esto no abre una oportunidad:
     * viene de una importación de historial o de un webhook muy demorado.
     */
    public const LIVE_WINDOW_MINUTES = 30;

    public function handleMessage(Message $message): void
    {
        // Los adjuntos de un mail ya cuentan con el mail que los trae.
        if ($message->mail_parent_message_id !== null || ! $message->conversation) {
            return;
        }

        $sentAt = $message->delivered_at ?? $message->created_at;
        // Si actualizó alguna, el chat ya tiene una abierta: el caso común sale con esta única consulta.
        $touched = $this->touchOpenOpportunities($message->conversation_id, $sentAt);

        // Dentro del plazo de postventa lo que escribe es por esa compra (envío, cambio, gracias): una recompra se crea a mano.
        // hasOpen antes: con una abierta no hace falta mirar el embudo.
        if ($touched === 0
            && $message->direction === MessageDirection::INBOUND
            && $message->sender_type === SenderType::CONTACT
            && $sentAt->gte(now()->subMinutes(self::LIVE_WINDOW_MINUTES))
            && ! $this->hasOpen($message->conversation)
            && ! $this->inPostSaleWindow($message->conversation)) {
            $this->ensureOpen($message->conversation);
        }
    }

    /**
     * Abre la oportunidad del chat en la etapa de entrada si no tiene una abierta.
     * Un chat con etapa propia en curso y sin ninguna oportunidad (de antes de
     * este modelo, si todavía no corrió opportunities:migrate-conversation-pipeline)
     * la conserva: la oportunidad nace en esa etapa en vez de pisarla con la de
     * entrada. Una etapa de Ganado/Perdido no se recrea: sería una venta o pérdida
     * nueva (y se informaría a Meta); el mensaje abre un negocio nuevo.
     */
    public function ensureOpen(Conversation $conversation): void
    {
        if ($conversation->isGroup() || ! $conversation->contact_id || $this->hasOpen($conversation)) {
            return;
        }

        $entryStage = Pipeline::defaultFor($conversation->tenant_id)->entryStage();
        if ($entryStage === null) {
            return;
        }

        DB::transaction(function () use ($conversation, $entryStage): void {
            // Bloquea el chat y vuelve a mirar: dos mensajes simultáneos no abren dos oportunidades.
            $chatStageId = Conversation::withoutGlobalScopes()->whereKey($conversation->id)->lockForUpdate()->value('pipeline_stage_id');
            if ($this->hasOpen($conversation)) {
                return;
            }

            $legacyStage = $chatStageId && ! Opportunity::withoutGlobalScopes()->where('conversation_id', $conversation->id)->exists()
                ? PipelineStage::withoutGlobalScopes()->whereKey($chatStageId)->whereNull('outcome')->first()
                : null;

            $this->open($conversation, $legacyStage ?? $entryStage);
        });
    }

    /** El estado lo deriva la etapa (Opportunity::saving), y Opportunity::saved lleva la etapa al chat. */
    private function open(Conversation $conversation, PipelineStage $stage): void
    {
        Opportunity::create([
            'tenant_id' => $conversation->tenant_id,
            'branch_id' => $conversation->branch_id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'pipeline_id' => $stage->pipeline_id,
            'pipeline_stage_id' => $stage->id,
            'assigned_to' => $conversation->assigned_to,
            'title' => 'Oportunidad - '.($conversation->contact?->name ?? 'Sin nombre'),
            'status' => 'open',
            'source_type' => 'conversation',
        ]);
    }

    private function hasOpen(Conversation $conversation): bool
    {
        return Opportunity::withoutGlobalScopes()
            ->where('conversation_id', $conversation->id)
            ->where('status', 'open')
            ->exists();
    }

    /**
     * Ganó en el embudo predeterminado hace menos de su plazo de postventa. Sólo
     * frena la apertura automática: aceptar un mail o crearla a mano sigue abriendo.
     */
    private function inPostSaleWindow(Conversation $conversation): bool
    {
        if (! $conversation->contact_id) {
            return false;
        }

        $pipeline = Pipeline::defaultFor($conversation->tenant_id);

        return $pipeline->post_sale_days > 0
            && Opportunity::withoutGlobalScopes()
                ->where('tenant_id', $conversation->tenant_id)
                ->where('contact_id', $conversation->contact_id)
                ->where('pipeline_id', $pipeline->id)
                ->where('status', PipelineStage::OUTCOME_WON)
                ->where('closed_at', '>=', now()->subDays($pipeline->post_sale_days))
                ->exists();
    }

    /**
     * Sin eventos ni updated_at: la actividad no es una edición de la oportunidad.
     *
     * @return int Cuántas actualizó: 0 si no tiene abiertas o ya tenían una actividad igual o posterior.
     */
    private function touchOpenOpportunities(int $conversationId, CarbonInterface $at): int
    {
        return Opportunity::withoutGlobalScopes()
            ->where('conversation_id', $conversationId)
            ->where('status', 'open')
            ->where(fn ($query) => $query->whereNull('last_activity_at')->orWhere('last_activity_at', '<', $at))
            ->toBase()
            ->update(['last_activity_at' => $at]);
    }
}

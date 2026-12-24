<?php

namespace App\Observers;

use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Events\ManualAiDraftUpdated;
use App\Jobs\FetchLinkPreviewJob;
use App\Jobs\NotifyInboundMessageJob;
use App\Models\ManualAiDraft;
use App\Models\Message;
use App\Services\Ai\LeadQualification\LeadQualifierTrigger;
use App\Services\ConversationOpportunityService;
use App\Services\HumanHandoffService;
use App\Services\LinkPreviewService;
use App\Services\OutsideWindowService;
use App\Services\StickerLibrary;
use App\Services\Observability\Langfuse\AiQualitySignals;

class MessageObserver
{
    public function created(Message $message): void
    {
        $message->conversation?->syncLastMessageSummary();
        app(ConversationOpportunityService::class)->handleMessage($message);
        $drafts = ManualAiDraft::withoutGlobalScopes()
            ->where('conversation_id', $message->conversation_id)
            ->whereIn('status', ['pending', 'ready'])
            ->get();

        foreach ($drafts as $draft) {
            $draft->update(['status' => 'cancelled']);
            broadcast(new ManualAiDraftUpdated($draft->fresh()));
        }

        if (app(LinkPreviewService::class)->extractFirstUrl($message->content) !== null) {
            FetchLinkPreviewJob::dispatch($message->id);
        }

        if ($message->direction === MessageDirection::INBOUND && $message->sender_type === SenderType::CONTACT) {
            NotifyInboundMessageJob::dispatch($message->id)->afterCommit();
            // Se abrió la ventana: salen los mensajes que esperaban la respuesta.
            app(OutsideWindowService::class)->onInbound($message);
        }

        // Cualquier mensaje humano saliente cierra la derivación: CRM,
        // templates, programados y también los que el negocio manda desde el
        // celular (echoes de coexistence), que no pasan por MessageController.
        if ($message->direction === MessageDirection::OUTBOUND && $message->sender_type === SenderType::USER && $message->conversation) {
            // Antes de cerrar la derivación: responder una derivación no cuenta como intervención.
            app(AiQualitySignals::class)->operatorIntervened($message);
            app(HumanHandoffService::class)->resolveForHumanMessage($message->conversation, $message->created_at);
        }

        // Biblioteca de stickers (V5.23): los que llegan y los que se mandan quedan guardados.
        if ($message->message_type === MessageType::Sticker) {
            app(StickerLibrary::class)->rememberFromMessage($message);
        }

        app(LeadQualifierTrigger::class)->messageCreated($message);
    }

    public function updated(Message $message): void
    {
        if (array_intersect(array_keys($message->getChanges()), ['content', 'message_type', 'created_at', 'conversation_id', 'direction', 'sender_type', 'failed_at', 'mail_parent_message_id']) !== []) {
            $message->conversation?->syncLastMessageSummary();
        }
    }

    public function deleted(Message $message): void
    {
        $message->conversation?->syncLastMessageSummary();
    }

    public function restored(Message $message): void
    {
        $message->conversation?->syncLastMessageSummary();
    }
}

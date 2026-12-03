<?php

namespace App\Services\Observability\Langfuse;

use App\Enums\AiInterventionReason;
use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Jobs\SendAiSignalScoreJob;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use Carbon\CarbonInterface;

/**
 * Señales automáticas sobre las respuestas de la IA, enviadas a Langfuse
 * como scores del trace que generó la respuesta. Salen de lo que el equipo
 * ya hace en el CRM (derivar, escribir a mano, apagar el bot, cerrar la
 * venta): califican todas las respuestas sin pedirle un clic a nadie.
 *
 * Las señales de un mensaje usan como timestamp el de la respuesta de la IA:
 * repetirlas sobrescribe el score en vez de duplicarlo.
 */
final class AiQualitySignals
{
    /**
     * Cuánto después de una respuesta de la IA un operador que escribe o
     * apaga el bot cuenta como reacción a esa respuesta y no como un
     * seguimiento posterior.
     */
    public const REACTION_WINDOW_MINUTES = 30;

    /**
     * Si la respuesta terminó en una derivación. Va en cada respuesta, con
     * true o false: el promedio es la tasa de derivación.
     */
    public function replyHandedOff(?TraceReference $trace, bool $handedOff): void
    {
        if ($trace === null) {
            return;
        }

        SendAiSignalScoreJob::dispatch('trace-'.$trace->traceId.'-'.LangfuseNames::HANDOFF, $trace, LangfuseNames::HANDOFF, $handedOff, now());
    }

    /**
     * Un operador escribió poco después de una respuesta de la IA. Responder
     * una derivación no cuenta: ahí intervenir es lo esperado.
     */
    public function operatorIntervened(Message $message): void
    {
        $conversation = $message->conversation;
        if (! $this->enabled() || ! $conversation || $conversation->activeHumanHandoff()->exists()) {
            return;
        }

        $reply = $this->latestAiReply($conversation, before: $message);
        if (! $reply || ! $this->isReactionTo($reply, $message->created_at) || $this->operatorWroteSince($reply, $message)) {
            return;
        }

        $this->dispatchForReply($reply, LangfuseNames::OPERATOR_INTERVENED, true);
    }

    /** Un operador apagó el bot de la conversación poco después de una respuesta de la IA. */
    public function botDisabled(Conversation $conversation): void
    {
        if (! $this->enabled()) {
            return;
        }

        $reply = $this->latestAiReply($conversation);
        if ($reply && $this->isReactionTo($reply, now())) {
            $this->dispatchForReply($reply, LangfuseNames::BOT_DISABLED, true);
        }
    }

    /**
     * La oportunidad de una conversación que atendió la IA se ganó o se
     * perdió. Va en la última respuesta de la IA, sin ventana de tiempo: el
     * resultado de la venta llega días después.
     */
    public function opportunityClosed(Opportunity $opportunity): void
    {
        if (! $this->enabled()
            || ! $opportunity->conversation_id
            || ! in_array($opportunity->status, [PipelineStage::OUTCOME_WON, PipelineStage::OUTCOME_LOST], true)) {
            return;
        }

        // Sin el scope de tenant: el cierre puede llegar desde un job, sin usuario autenticado.
        $conversation = Conversation::withoutGlobalScopes()->find($opportunity->conversation_id);
        $reply = $conversation ? $this->latestAiReply($conversation) : null;
        if ($reply) {
            $this->dispatchForReply($reply, LangfuseNames::CONVERSATION_OUTCOME, $opportunity->status, 'opportunity-'.$opportunity->id);
        }
    }

    /**
     * Por qué intervino el operador, según él mismo: lo elige en el chat al
     * tomar la conversación. Elegir de nuevo sobrescribe la respuesta anterior.
     */
    public function interventionReason(Message $reply, AiInterventionReason $reason, ?string $comment): void
    {
        if ($this->enabled()) {
            $this->dispatchForReply($reply, LangfuseNames::INTERVENTION_REASON, $reason->value, comment: $comment);
        }
    }

    /**
     * Qué salió mal en una respuesta que el operador calificó con 👎, según él
     * mismo. Mismas categorías que al intervenir, en un score aparte: un 👎
     * no implica que haya tomado la conversación.
     */
    public function feedbackReason(Message $reply, AiInterventionReason $reason, ?string $comment): void
    {
        if ($this->enabled()) {
            $this->dispatchForReply($reply, LangfuseNames::FEEDBACK_REASON, $reason->value, comment: $comment);
        }
    }

    private function enabled(): bool
    {
        return (bool) config('langfuse.enabled');
    }

    private function latestAiReply(Conversation $conversation, ?Message $before = null): ?Message
    {
        return $conversation->messages()
            ->whereNotNull('ai_trace_id')
            ->whereNotNull('ai_observation_id')
            ->when($before, fn ($query) => $query->where('id', '<', $before->id))
            ->latest('id')
            ->first(['id', 'ai_trace_id', 'ai_observation_id', 'created_at']);
    }

    private function isReactionTo(Message $reply, CarbonInterface $at): bool
    {
        return $at->greaterThanOrEqualTo($reply->created_at)
            && $reply->created_at->diffInMinutes($at) <= self::REACTION_WINDOW_MINUTES;
    }

    /** La señal ya salió con el primer mensaje del operador después de la respuesta. */
    private function operatorWroteSince(Message $reply, Message $message): bool
    {
        return $message->conversation->messages()
            ->where('id', '>', $reply->id)
            ->where('id', '<', $message->id)
            ->where('direction', MessageDirection::OUTBOUND)
            ->where('sender_type', SenderType::USER)
            ->exists();
    }

    private function dispatchForReply(Message $reply, string $name, bool|string $value, ?string $subject = null, ?string $comment = null): void
    {
        SendAiSignalScoreJob::dispatch(
            'ai-msg-'.$reply->id.'-'.($subject ? $subject.'-' : '').$name,
            new TraceReference($reply->ai_trace_id, $reply->ai_observation_id),
            $name,
            $value,
            $reply->created_at,
            $comment,
        );
    }
}

<?php

namespace App\Jobs;

use App\Enums\ChannelType;
use App\Models\AiConfig;
use App\Models\Conversation;
use App\Services\Ai\AiReplyDecision;
use App\Services\AiReplyService;
use App\Services\AiTypingIndicatorService;
use App\Services\HumanHandoffService;
use App\Services\InstagramMessageService;
use App\Services\MailMessageService;
use App\Services\MessagingWindowService;
use App\Services\MessengerMessageService;
use App\Services\Observability\Langfuse\AiQualitySignals;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfuseObservation;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\Observability\Langfuse\ObservationType;
use App\Services\Observability\Langfuse\TraceContext;
use App\Services\WhatsAppMessageService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Genera y envía la respuesta automática de IA para una conversación.
 *
 * - ShouldBeUnique por conversación + delay en el dispatch: una ráfaga de
 *   mensajes entrantes consecutivos produce UNA sola respuesta que considera
 *   todo el historial pendiente.
 * - tries=1: nunca reintentar automáticamente — un retry después de un envío
 *   parcial duplicaría mensajes al cliente de WhatsApp.
 */
class GenerateAiReplyJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /**
     * TTL del lock de unicidad. Sin esto, un worker muerto a mitad de job
     * dejaría el lock huérfano y la conversación no recibiría más respuestas.
     */
    public int $uniqueFor = 180;

    private ?int $typingMessageId = null;

    public function __construct(
        public int $conversationId,
    ) {}

    public function uniqueId(): string
    {
        return (string) $this->conversationId;
    }

    public function handle(
        AiReplyService $aiReplyService,
        WhatsAppMessageService $whatsAppMessageService,
        InstagramMessageService $instagramMessageService,
        MessengerMessageService $messengerMessageService,
        MailMessageService $mailMessageService,
        HumanHandoffService $humanHandoffService,
        AiTypingIndicatorService $aiTypingIndicatorService,
        MessagingWindowService $messagingWindow,
    ): void {
        try {
            $this->typingMessageId = null;
            $this->sendAiReply(
                $aiReplyService,
                $whatsAppMessageService,
                $instagramMessageService,
                $messengerMessageService,
                $mailMessageService,
                $humanHandoffService,
                $messagingWindow,
            );
        } finally {
            $aiTypingIndicatorService->stop($this->conversationId, $this->typingMessageId);
        }
    }

    private function sendAiReply(
        AiReplyService $aiReplyService,
        WhatsAppMessageService $whatsAppMessageService,
        InstagramMessageService $instagramMessageService,
        MessengerMessageService $messengerMessageService,
        MailMessageService $mailMessageService,
        HumanHandoffService $humanHandoffService,
        MessagingWindowService $messagingWindow,
    ): void {
        $conversation = Conversation::withoutGlobalScopes()->find($this->conversationId);

        if (! $conversation) {
            return;
        }

        $this->typingMessageId = $conversation->messages()
            ->where('direction', 'inbound')
            ->latest('id')
            ->value('id');

        // Re-chequear: un humano pudo intervenir (handoff), bloquear al contacto
        // o apagar la IA del canal durante el delay.
        if (! $conversation->aiAutoreplyActive() || $conversation->contact?->isBlocked()) {
            return;
        }

        // BYOK estricto: sin config de IA del tenant, deshabilitada, o sin API
        // key propia → no se responde. El job corre sin usuario autenticado,
        // por eso withoutGlobalScopes + filtro manual por tenant.
        $aiConfig = AiConfig::withoutGlobalScopes()
            ->where('tenant_id', $conversation->tenant_id)
            ->first();

        if (! $aiConfig || ! $aiConfig->enabled || ! $aiConfig->getDecryptedApiKey()) {
            Log::info('GenerateAiReplyJob: sin config de IA activa para el tenant', [
                'conversation_id' => $conversation->id,
                'tenant_id' => $conversation->tenant_id,
            ]);

            return;
        }

        // Fuera de la ventana de Meta la IA no puede escribir (y el tag
        // HUMAN_AGENT le está prohibido): se corta antes de pagar el LLM.
        if (! $messagingWindow->isOpen($conversation)) {
            $this->handOffClosedWindow($conversation, $humanHandoffService);

            return;
        }

        $tracer = app(LangfuseTracer::class);
        $root = $tracer->startTrace(LangfuseNames::AUTO_REPLY, ObservationType::Agent, $this->traceContext($conversation, $aiConfig));

        try {
            $this->replyWithinTrace(
                $tracer,
                $root,
                $conversation,
                $aiConfig,
                $aiReplyService,
                $whatsAppMessageService,
                $instagramMessageService,
                $messengerMessageService,
                $mailMessageService,
                $humanHandoffService,
            );
        } catch (\Throwable $e) {
            $root->fail($e);

            throw $e;
        } finally {
            $root->end();
        }
    }

    /**
     * Contexto del trace de Langfuse. El userId es el id del contacto, nunca
     * su teléfono.
     */
    private function traceContext(Conversation $conversation, AiConfig $aiConfig): TraceContext
    {
        // Nombre del canal ("whatsapp"), no el valor del enum: el entero no se entiende en los filtros de Langfuse.
        $channel = $conversation->channel?->type ? strtolower($conversation->channel->type->name) : null;

        return new TraceContext(
            sessionId: 'conversation-'.$conversation->id,
            userId: 'contact-'.$conversation->contact_id,
            metadata: [
                'conversation_id' => $conversation->id,
                'channel' => $channel,
                'provider' => $aiConfig->provider->value,
                'model' => $aiConfig->model ?: $aiConfig->provider->defaultModel(),
            ],
            tags: ['auto-reply', (string) $channel],
            tenantId: $conversation->tenant_id,
            tenantName: $conversation->tenant?->name,
        );
    }

    private function replyWithinTrace(
        LangfuseTracer $tracer,
        LangfuseObservation $root,
        Conversation $conversation,
        AiConfig $aiConfig,
        AiReplyService $aiReplyService,
        WhatsAppMessageService $whatsAppMessageService,
        InstagramMessageService $instagramMessageService,
        MessengerMessageService $messengerMessageService,
        MailMessageService $mailMessageService,
        HumanHandoffService $humanHandoffService,
    ): void {
        $decision = $tracer->within($root, fn () => $aiReplyService->decide($conversation, $aiConfig));

        if ($decision->requestsHandoff()) {
            $this->handleHandoff(
                $root,
                $conversation,
                $decision,
                $humanHandoffService,
                $whatsAppMessageService,
                $instagramMessageService,
                $messengerMessageService,
                $mailMessageService,
            );

            return;
        }

        // Las fichas o el catálogo ya salieron con este texto: el trace muestra
        // lo que recibió el cliente, igual que con una respuesta de texto.
        if ($decision->wasDelivered()) {
            $this->finishTrace($root, 'reply_sent_by_tool', $decision->deliveredReply);

            return;
        }

        $reply = $decision->reply;

        if ($reply === null) {
            Log::warning('GenerateAiReplyJob: sin respuesta de IA', [
                'conversation_id' => $conversation->id,
            ]);
            $this->finishTrace($root, 'no_reply');

            return;
        }

        // Última verificación antes de enviar, por si el operador respondió
        // o apagó la IA del canal mientras la IA generaba.
        if (! $conversation->refresh()->aiAutoreplyActive()) {
            $this->finishTrace($root, 'autoreply_disabled');

            return;
        }

        // El transporte depende del canal de la conversación: mismas firmas de
        // envío en los cuatro servicios.
        //
        // match exhaustivo con default que aborta, NO un else que asuma WhatsApp:
        // un canal sin transporte de IA (Telegram, Web, Manual) enviaría el
        // mensaje por el canal equivocado, o fallaría con un error opaco.
        $service = $this->systemMessageService(
            $conversation,
            $whatsAppMessageService,
            $instagramMessageService,
            $messengerMessageService,
            $mailMessageService,
        );

        if (! $service) {
            Log::warning('GenerateAiReplyJob: canal sin transporte de IA', [
                'conversation_id' => $conversation->id,
                'channel_type' => $conversation->channel?->type?->value,
            ]);
            $this->finishTrace($root, 'no_transport');

            return;
        }

        $service->sendSystemTextMessageFromCRM($conversation, $reply, $root->reference());
        $this->finishTrace($root, 'reply_sent', $reply);
    }

    /**
     * Output del trace = lo que le llegó al cliente (lo que muestran la tabla
     * de traces y leen los evaluadores). El resultado y el motivo de la
     * derivación van a metadata, para filtrar. Las respuestas que salieron
     * llevan además el score de derivación.
     *
     * @param  array<string, mixed>|null  $handoff
     */
    private function finishTrace(LangfuseObservation $root, string $outcome, ?string $sent = null, ?array $handoff = null): void
    {
        if ($sent !== null) {
            $root->output($sent);
        }
        $root->metadata([
            'outcome' => $outcome,
            'handoff_reason' => $handoff['reason'] ?? null,
            'handoff_summary' => $handoff['summary'] ?? null,
        ]);

        if (in_array($outcome, ['reply_sent', 'reply_sent_by_tool', 'handoff'], true)) {
            app(AiQualitySignals::class)->replyHandedOff($root->reference(), $outcome === 'handoff');
        }
    }

    private function handleHandoff(
        LangfuseObservation $root,
        Conversation $conversation,
        AiReplyDecision $decision,
        HumanHandoffService $humanHandoffService,
        WhatsAppMessageService $whatsAppMessageService,
        InstagramMessageService $instagramMessageService,
        MessengerMessageService $messengerMessageService,
        MailMessageService $mailMessageService,
    ): void {
        $lastInbound = $conversation->messages()->where('direction', 'inbound')->latest('id')->first();
        $handoff = $humanHandoffService->create(
            $conversation,
            $lastInbound,
            (string) ($decision->handoff['reason'] ?? 'customer_requested_human'),
            (string) ($decision->handoff['summary'] ?? 'El cliente pidió hablar con una persona.'),
            (string) ($decision->handoff['customer_locale'] ?? 'es'),
        );
        // Sin IA en el canal (apagada mientras generaba) la derivación queda,
        // pero el aviso redactado por la IA no sale.
        if (! $handoff || $conversation->refresh()->ai_autoreply_enabled !== false || ! $conversation->channelAiEnabled()) {
            $this->finishTrace($root, 'handoff', handoff: $decision->handoff);

            return;
        }

        $service = $this->systemMessageService(
            $conversation,
            $whatsAppMessageService,
            $instagramMessageService,
            $messengerMessageService,
            $mailMessageService,
        );
        // Preferimos el aviso que escribió el modelo: mantiene el tono del
        // asistente del tenant y explica el motivo. El fijo queda como
        // respaldo y no asume que el cliente pidió hablar con alguien.
        $ack = $decision->reply ?? (($decision->handoff['customer_locale'] ?? 'es') === 'en'
            ? 'I’m passing your message to a team member, who will reply here shortly.'
            : 'Le paso tu consulta a una persona del equipo. En breve te responden por acá.');
        $service?->sendSystemTextMessageFromCRM($conversation, $ack, $root->reference());
        $this->finishTrace($root, 'handoff', $service ? $ack : null, $decision->handoff);
    }

    /**
     * Deriva a una persona sin escribirle al contacto: con la ventana cerrada
     * cualquier envío del sistema sería rechazado por Meta.
     */
    private function handOffClosedWindow(Conversation $conversation, HumanHandoffService $humanHandoffService): void
    {
        $lastInbound = $conversation->messages()->where('direction', 'inbound')->latest('id')->first();
        $humanHandoffService->create(
            $conversation,
            $lastInbound,
            'messaging_window_closed',
            'Pasaron más de 24 h desde el último mensaje del contacto y la IA ya no puede responder. Respondé manualmente desde el CRM.',
            'es',
        );

        Log::info('GenerateAiReplyJob: ventana de mensajería cerrada, se deriva a humano', ['conversation_id' => $conversation->id]);
    }

    private function systemMessageService(
        Conversation $conversation,
        WhatsAppMessageService $whatsAppMessageService,
        InstagramMessageService $instagramMessageService,
        MessengerMessageService $messengerMessageService,
        MailMessageService $mailMessageService,
    ): WhatsAppMessageService|InstagramMessageService|MessengerMessageService|MailMessageService|null {
        return match ($conversation->channel?->type) {
            ChannelType::WHATSAPP => $whatsAppMessageService,
            ChannelType::INSTAGRAM => $instagramMessageService,
            ChannelType::FACEBOOK => $messengerMessageService,
            ChannelType::MAIL => $mailMessageService,
            default => null,
        };
    }
}

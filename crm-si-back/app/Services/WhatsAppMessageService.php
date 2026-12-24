<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\MarketingConsentStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Events\BroadcastResultsUpdated;
use App\Events\MessageDeleted;
use App\Events\MessageEdited;
use App\Events\MessageReactionUpdated;
use App\Events\MessageSent;
use App\Events\MessageStatusUpdated;
use App\Events\TenantMessageReceived;
use App\Exceptions\ContactBlockedException;
use App\Exceptions\MetaApiException;
use App\Jobs\GenerateAiReplyJob;
use App\Models\BroadcastRecipient;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\MessageInteraction;
use App\Models\MessageReaction;
use App\Models\Tag;
use App\Models\User;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupParticipant;
use App\Services\Commerce\WhatsAppCatalogOrderService;
use App\Services\Concerns\ResolvesWhatsAppChannel;
use App\Services\Concerns\ResolvesWhatsAppCredentials;
use App\Services\Flows\FlowResponseService;
use App\Services\Observability\Langfuse\TraceReference;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class WhatsAppMessageService
{
    use ResolvesWhatsAppChannel;
    use ResolvesWhatsAppCredentials;

    private function graphVersion(): string
    {
        return config('services.facebook.graph_version', 'v26.0');
    }

    public function processIncomingMessage(array $webhookData): ?Message
    {
        try {
            $value = $webhookData['value'] ?? null;
            if (! is_array($value)) {
                Log::warning('Payload sin value válido');

                return null;
            }

            $messages = $value['messages'] ?? [];
            if (empty($messages)) {
                Log::info('Webhook sin messages, nada que procesar');

                return null;
            }

            $channel = $this->resolveChannelFromWebhook($value, 'processIncomingMessage');
            if (! $channel) {
                return null;
            }

            $messageData = $messages[0];
            if ($this->isSiCrmAlertsPhone($messageData['from'] ?? null)) {
                Log::info('WhatsApp alert interno ignorado por el pipeline de clientes', ['phone' => $messageData['from']]);

                return null;
            }
            $contactData = $value['contacts'][0] ?? null;
            $tenantId = $channel->tenant_id;
            $messageType = $messageData['type'] ?? 'unknown';
            $messageId = $messageData['id'] ?? null;

            Log::info('WhatsApp incoming message', [
                'type' => $messageType,
                'id' => $messageId,
                'keys' => array_keys($messageData),
                'has_context' => isset($messageData['context']),
                'context' => $messageData['context'] ?? null,
                'has_errors' => isset($messageData['errors']),
                'errors' => $messageData['errors'] ?? null,
                'tenant_id' => $tenantId,
            ]);

            // Mensaje eliminado por el contacto desde su celular ("delete for everyone").
            // Meta envía type: "unsupported" con errors[].code = 131051. El id del
            // mensaje original viene en context.id (no en el id top-level, que es un id nuevo del evento).
            if ($this->isMessageDeletionEvent($messageData)) {
                $deletedId = $messageData['revoke']['original_message_id']
                    ?? $messageData['context']['id']
                    ?? $messageId;
                $this->handleIncomingMessageDeleted($deletedId, $tenantId);

                return null;
            }

            // Mensaje editado por el contacto desde su celular.
            // Meta puede enviarlo de varias formas: con context.edited: true, con un
            // top-level edit, o como un mensaje text cuyo context.id apunta a un
            // mensaje existente y además marca explícitamente la edición.
            $originalEditedId = $this->detectEditedMessageOriginalId($messageData);
            if ($originalEditedId) {
                return $this->handleIncomingMessageEdited($messageData, $originalEditedId, $tenantId);
            }

            if ($messageType === 'reaction') {
                $this->handleIncomingReaction($messageData, $contactData, $channel);

                return null;
            }

            // Respuesta de un formulario de WhatsApp (Flow): se guarda con su
            // resumen legible y los datos estructurados en `interactive`.
            $flowReply = ($messageType === 'interactive' && ($messageData['interactive']['type'] ?? null) === 'nfm_reply')
                ? app(FlowResponseService::class)->parse(
                    $messageData['interactive']['nfm_reply'] ?? [],
                    (int) $channel->whatsapp_config_id,
                    $messageData['context']['id'] ?? null,
                )
                : null;
            if ($flowReply !== null) {
                $messageType = 'flow_response';
            }

            // WhatsApp entrega respuestas rápidas como `button` o como
            // `interactive.button_reply`. Se guardan como texto entrante para
            // que sigan apareciendo en el chat, y además como interacción.
            $interaction = $this->extractReplyInteraction($messageData);
            if ($interaction !== null) {
                $messageType = 'text';
            }

            // Carrito enviado desde el catálogo de WhatsApp.
            $catalogOrder = $messageType === 'order' && is_array($messageData['order'] ?? null)
                ? $messageData['order']
                : null;

            if (! $this->isSupportedMessageType($messageType)) {
                Log::warning('WhatsApp message type no soportado, payload ignorado', [
                    'type' => $messageType,
                    'message_data' => $messageData,
                    'tenant_id' => $tenantId,
                ]);

                return null;
            }

            // Mensaje de grupo: el `from` sigue siendo el teléfono de quien
            // escribió (misma forma que un 1:1), pero la conversación es la
            // del grupo, no una nueva 1:1 por participante. Si el grupo no
            // existe localmente (creado fuera del CRM) se dropea: auto-crearlo
            // dejaría un grupo sin dueño ni permisos en la bandeja.
            $groupWaId = $messageData['group_id'] ?? $value['group_id'] ?? null;

            /** @var Contact $contact */
            $contact = $this->findOrCreateContact($contactData, $messageData['from'] ?? '', $channel);

            // Contacto bloqueado: su chat 1:1 se descarta. En grupos se guarda,
            // como en WhatsApp: el grupo es de todos sus participantes.
            if ($groupWaId === null && $contact->isBlocked()) {
                return null;
            }

            if ($groupWaId !== null) {
                $conversation = $this->resolveGroupConversation((string) $groupWaId, $channel);
                if (! $conversation) {
                    Log::warning('processIncomingMessage: grupo no encontrado localmente', [
                        'group_id' => $groupWaId,
                        'channel_id' => $channel->id,
                    ]);
                    $this->reportDroppedWebhook(
                        'processIncomingMessage: grupo no encontrado localmente',
                        ['group_id' => $groupWaId, 'channel_id' => $channel->id]
                    );

                    return null;
                }

                $this->touchGroupParticipantFromMessage($conversation, $contact, $messageData);
            } else {
                $conversation = $this->findOrCreateConversation($contact, $channel);
            }

            /** @var int $conversationId */
            $conversationId = $conversation->getKey();
            /** @var int $contactId */
            $contactId = $contact->getKey();

            $extracted = $this->extractMessageData($messageData);

            $mediaFields = [];
            if ($extracted['media_id'] && $extracted['type'] !== 'text') {
                $waConfig = $channel->WhatsAppConfig;
                if ($waConfig) {
                    $accessToken = Crypt::decryptString($waConfig->bussines_token);
                    $mediaFields = $this->downloadWhatsAppMedia(
                        $extracted['media_id'],
                        $accessToken,
                        $tenantId
                    );
                }
            }

            $messageAttributes = [
                'tenant_id' => $tenantId,
                'conversation_id' => $conversationId,
                'sender_type' => SenderType::CONTACT,
                'sender_id' => $contactId,
                'content' => $extracted['content'],
                'message_type' => $extracted['type'],
                'contacts' => $extracted['contacts'] ?? null,
                'media_url' => $mediaFields['url'] ?? null,
                'media_mime_type' => $mediaFields['mime_type'] ?? null,
                'media_filename' => $extracted['filename'] ?? $mediaFields['filename'] ?? null,
                'direction' => MessageDirection::INBOUND,
                'external_id' => $messageData['id'] ?? null,
                'delivered_at' => $this->parseWebhookTimestamp($messageData['timestamp'] ?? null),
                'reply_to_message_id' => Message::replyTargetIdByExternalId($conversationId, $messageData['context']['id'] ?? null),
            ];

            if ($flowReply !== null) {
                $messageAttributes = array_merge($messageAttributes, [
                    'content' => $flowReply->content,
                    'message_type' => MessageType::FlowResponse->value,
                    'interactive' => $flowReply->interactive,
                ]);
            }

            if ($catalogOrder !== null) {
                $messageAttributes = array_merge($messageAttributes, $this->catalogOrderAttributes($catalogOrder));
            }

            $message = $this->createMessage($messageAttributes);

            if ($groupWaId === null && is_array($messageData['referral'] ?? null)) {
                $this->recordAdReferral($messageData, $messageId, $contact, $conversation, $message);
            }

            if ($flowReply !== null) {
                app(FlowResponseService::class)->complete($flowReply, $message, $contact, $conversation);
            } elseif ($catalogOrder !== null) {
                app(WhatsAppCatalogOrderService::class)->handle($message, $conversation, $catalogOrder);
            } elseif ($interaction !== null) {
                $this->recordReplyInteraction($message, $interaction);
            } else {
                $this->recordGenericReplyInteraction($message, $messageData);
            }

            return $message;
        } catch (QueryException $e) {
            // Meta puede reenviar un mensaje cuyo wamid ya persistió (incluido
            // el caso de fallo entre el commit y la confirmación del receipt).
            if (! empty($messageId) && Message::where('external_id', $messageId)->exists()) {
                Log::info('WhatsApp duplicate message ignored', ['external_id' => $messageId]);

                return null;
            }

            Log::error('Error procesando mensaje de WhatsApp: '.$e->getMessage(), [
                'exception' => $e->getTraceAsString(),
            ]);
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Error procesando mensaje de WhatsApp: '.$e->getMessage(), [
                'exception' => $e->getTraceAsString(),
            ]);

            throw $e;
        }
    }

    private function findOrCreateContact(?array $contactData, string $phoneNumber, Channel $channel): Contact
    {
        $name = 'Sin nombre';
        if ($contactData && isset($contactData['profile']['name'])) {
            $name = $contactData['profile']['name'];
        }

        return Contact::firstOrCreate(
            [
                'tenant_id' => $channel->tenant_id,
                'phone' => $phoneNumber,
            ],
            [
                'name' => $name,
                'source' => 'whatsapp',
                'branch_id' => $channel->branch_id,
            ]
        );
    }

    /**
     * Delega en BroadcastConversationResolver, que centraliza cómo nace una
     * conversación (también lo usa el job de difusiones). El nombre se
     * mantiene para no tocar los call sites del webhook.
     */
    public function findOrCreateConversation(Contact $contact, Channel $channel): Conversation
    {
        return app(BroadcastConversationResolver::class)->findOrCreate($contact, $channel);
    }

    private function resolveGroupConversation(string $groupWaId, Channel $channel): ?Conversation
    {
        $group = WhatsAppGroup::query()
            ->where('group_id', $groupWaId)
            ->where('channel_id', $channel->id)
            ->first();

        return $group?->conversation;
    }

    /**
     * Mantiene fresco el panel de participantes aunque no llegue (o llegue
     * tarde) el webhook group_participants_update: defensa en profundidad,
     * no la única fuente de verdad de la membresía.
     */
    private function touchGroupParticipantFromMessage(Conversation $conversation, Contact $contact, array $messageData): void
    {
        $group = $conversation->whatsappGroup;
        if (! $group) {
            return;
        }

        WhatsAppGroupParticipant::updateOrCreate(
            [
                'whatsapp_group_id' => $group->id,
                'wa_id' => $messageData['from'] ?? '',
            ],
            [
                'contact_id' => $contact->id,
                'status' => 'active',
                'display_name' => $contact->name,
            ]
        );
    }

    private function recordAdReferral(array $messageData, ?string $messageId, Contact $contact, Conversation $conversation, Message $message): void
    {
        $recorder = app(AdReferralRecorder::class);
        $attributes = $recorder->fromWhatsApp($messageData['referral']);
        if ($attributes === null) {
            return;
        }

        $recorder->record(
            $attributes,
            'whatsapp',
            'whatsapp:'.($messageId ?? $message->id),
            $contact,
            $conversation,
            $message,
            $this->parseWebhookTimestamp($messageData['timestamp'] ?? null),
        );
    }

    private function parseWebhookTimestamp(?string $timestamp): Carbon
    {
        if ($timestamp) {
            return Carbon::createFromTimestamp((int) $timestamp)->setTimezone(config('app.timezone'));
        }

        return Carbon::now();
    }

    public function sendImageMessageFromCRM(
        Conversation $conversation,
        string $localMediaPath,
        string $mediaUrl,
        string $mimeType,
        ?string $caption,
        User $user,
        ?Message $replyTo = null,
    ): Message {
        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        $whatsappMediaId = $this->uploadMedia($businessPhoneId, $businessToken, $localMediaPath, $mimeType, 'imagen');

        $messagePayload = [
            'messaging_product' => 'whatsapp',
            'recipient_type' => $recipientType,
            'to' => $to,
            'type' => 'image',
            'image' => [
                'id' => $whatsappMediaId,
            ],
            ...$this->replyContext($replyTo),
        ];

        if ($caption) {
            $messagePayload['image']['caption'] = $caption;
        }

        $sendResponse = Http::withToken($businessToken)
            ->timeout(10)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", $messagePayload);

        if (! $sendResponse->successful()) {
            $this->throwIfWindowClosed($sendResponse);
            throw new \RuntimeException('Error enviando imagen por WhatsApp: '.$sendResponse->body());
        }

        $externalId = $sendResponse->json('messages.0.id');

        $userId = $user->getKey();

        $message = Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $userId,
            'content' => $caption ?? '',
            'message_type' => MessageType::Image,
            'media_url' => $mediaUrl,
            'media_mime_type' => $mimeType,
            'media_filename' => basename($localMediaPath),
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => $externalId,
            'reply_to_message_id' => $replyTo?->id,
        ]);

        $conversation->update([
            'last_message_at' => $message->created_at,
            'last_message_content' => '📷 '.($caption ?: 'Imagen'),
            // Handoff: si un humano responde, el bot se apaga en esta conversación.
            'ai_autoreply_enabled' => false,
        ]);
        app(AiTypingIndicatorService::class)->stop($conversation->id);

        try {
            $this->prepareForBroadcast($message);
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting outbound image message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Sticker de la biblioteca (V5.23): webp, sin pie. Se sube a /media como la
     * imagen y sale con type=sticker.
     */
    public function sendStickerMessageFromCRM(
        Conversation $conversation,
        string $localMediaPath,
        string $mediaUrl,
        User $user,
        ?Message $replyTo = null,
    ): Message {
        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        $whatsappMediaId = $this->uploadMedia($businessPhoneId, $businessToken, $localMediaPath, 'image/webp', 'sticker');

        $sendResponse = Http::withToken($businessToken)
            ->timeout(10)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => $recipientType,
                'to' => $to,
                'type' => 'sticker',
                'sticker' => ['id' => $whatsappMediaId],
                ...$this->replyContext($replyTo),
            ]);

        if (! $sendResponse->successful()) {
            $this->throwIfWindowClosed($sendResponse);
            $this->throwIfMediaRejected($sendResponse);
            throw new \RuntimeException('Error enviando sticker por WhatsApp: '.$sendResponse->body());
        }

        $message = Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $user->getKey(),
            'content' => '',
            'message_type' => MessageType::Sticker,
            'media_url' => $mediaUrl,
            'media_mime_type' => 'image/webp',
            'media_filename' => basename($localMediaPath),
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => $sendResponse->json('messages.0.id'),
            'reply_to_message_id' => $replyTo?->id,
        ]);

        $conversation->update([
            'last_message_at' => $message->created_at,
            'last_message_content' => '🏷️ Sticker',
            'ai_autoreply_enabled' => false,
        ]);
        app(AiTypingIndicatorService::class)->stop($conversation->id);

        try {
            $this->prepareForBroadcast($message);
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting outbound sticker message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Video (MP4/3GP hasta 16 MB; OutboundVideo lo valida antes). Se sube a /media
     * igual que la imagen y sale con su pie de foto si tiene.
     */
    public function sendVideoMessageFromCRM(
        Conversation $conversation,
        string $localMediaPath,
        string $mediaUrl,
        string $mimeType,
        ?string $caption,
        User $user,
        ?Message $replyTo = null,
    ): Message {
        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        $whatsappMediaId = $this->uploadMedia($businessPhoneId, $businessToken, $localMediaPath, $mimeType, 'video');

        $video = ['id' => $whatsappMediaId];
        if ($caption) {
            $video['caption'] = $caption;
        }

        $sendResponse = Http::withToken($businessToken)
            ->timeout(15)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => $recipientType,
                'to' => $to,
                'type' => 'video',
                'video' => $video,
                ...$this->replyContext($replyTo),
            ]);

        if (! $sendResponse->successful()) {
            $this->throwIfWindowClosed($sendResponse);
            $this->throwIfMediaRejected($sendResponse);
            throw new \RuntimeException('Error enviando video por WhatsApp: '.$sendResponse->body());
        }

        $message = Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $user->getKey(),
            'content' => $caption ?? '',
            'message_type' => MessageType::Video,
            'media_url' => $mediaUrl,
            'media_mime_type' => $mimeType,
            'media_filename' => basename($localMediaPath),
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => $sendResponse->json('messages.0.id'),
            'reply_to_message_id' => $replyTo?->id,
        ]);

        $conversation->update([
            'last_message_at' => $message->created_at,
            'last_message_content' => '🎥 '.($caption ?: 'Video'),
            // Handoff: si un humano responde, el bot se apaga en esta conversación.
            'ai_autoreply_enabled' => false,
        ]);
        app(AiTypingIndicatorService::class)->stop($conversation->id);

        try {
            $this->prepareForBroadcast($message);
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting outbound video message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Documento (PDF, Excel, PowerPoint, CSV). El cliente lo recibe con el
     * nombre del archivo: OutboundDocument lo guarda con su nombre original,
     * así que basename() del path es ese nombre.
     */
    public function sendDocumentMessageFromCRM(
        Conversation $conversation,
        string $localMediaPath,
        string $mediaUrl,
        string $mimeType,
        ?string $caption,
        User $user,
        ?Message $replyTo = null,
    ): Message {
        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        $filename = basename($localMediaPath);
        // Cloud API no lista text/csv entre los documentos admitidos: un CSV es
        // texto plano, y el cliente lo ve igual como .csv por el filename.
        $uploadMime = $mimeType === 'text/csv' ? 'text/plain' : $mimeType;
        $whatsappMediaId = $this->uploadMedia($businessPhoneId, $businessToken, $localMediaPath, $uploadMime, 'documento');

        $document = ['id' => $whatsappMediaId, 'filename' => $filename];
        if ($caption) {
            $document['caption'] = $caption;
        }

        $sendResponse = Http::withToken($businessToken)
            ->timeout(10)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => $recipientType,
                'to' => $to,
                'type' => 'document',
                'document' => $document,
                ...$this->replyContext($replyTo),
            ]);

        if (! $sendResponse->successful()) {
            $this->throwIfWindowClosed($sendResponse);
            $this->throwIfMediaRejected($sendResponse);
            throw new \RuntimeException('Error enviando documento por WhatsApp: '.$sendResponse->body());
        }

        $message = Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $user->getKey(),
            'content' => $caption ?? '',
            'message_type' => MessageType::Document,
            'media_url' => $mediaUrl,
            'media_mime_type' => $mimeType,
            'media_filename' => $filename,
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => $sendResponse->json('messages.0.id'),
            'reply_to_message_id' => $replyTo?->id,
        ]);

        $conversation->update([
            'last_message_at' => $message->created_at,
            'last_message_content' => '📄 '.($caption ?: $filename),
            // Handoff: si un humano responde, el bot se apaga en esta conversación.
            'ai_autoreply_enabled' => false,
        ]);
        app(AiTypingIndicatorService::class)->stop($conversation->id);

        try {
            $this->prepareForBroadcast($message);
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting outbound document message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Sube un archivo del disco `public` a /media y devuelve el media id.
     * $label sólo nombra el tipo en el error ("imagen", "documento").
     */
    private function uploadMedia(string $businessPhoneId, string $businessToken, string $localMediaPath, string $mimeType, string $label): string
    {
        $uploadResponse = Http::withToken($businessToken)
            ->timeout(30)
            ->attach('file', Storage::disk('public')->get($localMediaPath), basename($localMediaPath), ['Content-Type' => $mimeType])
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/media", [
                'messaging_product' => 'whatsapp',
                'type' => $mimeType,
            ]);

        if (! $uploadResponse->successful()) {
            $this->throwIfMediaRejected($uploadResponse);
            throw new \RuntimeException("Error subiendo {$label} a WhatsApp: ".$uploadResponse->body());
        }

        return (string) $uploadResponse->json('id');
    }

    /**
     * Meta rechazó el archivo (formato o mime): se tipa para que el usuario lea
     * que el problema es el adjunto y no la configuración del canal.
     */
    private function throwIfMediaRejected(Response $response): void
    {
        $error = MetaApiException::fromGraphResponse(ChannelType::WHATSAPP, $response->json());
        if ($error->reason === MetaApiException::REASON_UNSUPPORTED_MEDIA) {
            throw $error;
        }
    }

    /**
     * WhatsApp Cloud API sólo acepta audio/aac, audio/mp4, audio/mpeg, audio/amr
     * y audio/ogg (opus). webm y wav pasan la validación general del CRM (son
     * lo que graba el navegador en mobile) pero Meta los rechaza en el upload
     * a /media. Los convertimos acá a ogg/opus, el formato nativo de las notas
     * de voz de WhatsApp, antes de subir.
     *
     * Devuelve [path local (posiblemente convertido), mime, nombre de archivo].
     * Si el mime ya es compatible con Meta, no toca nada.
     */
    private function ensureWhatsAppCompatibleAudio(string $localMediaPath, string $mimeType): array
    {
        // PHP/fileinfo suele detectar los .m4a como audio/x-m4a, pero Meta sólo
        // acepta ese contenedor con el MIME estándar audio/mp4.
        if ($mimeType === 'audio/x-m4a') {
            return [$localMediaPath, 'audio/mp4', basename($localMediaPath)];
        }

        $metaCompatible = ['audio/aac', 'audio/mp4', 'audio/mpeg', 'audio/mp3', 'audio/amr', 'audio/3gpp', 'audio/ogg'];
        $needsTranscode = ! in_array($mimeType, $metaCompatible, true);

        if (! $needsTranscode) {
            return [$localMediaPath, $mimeType, basename($localMediaPath)];
        }

        if (! $this->ffmpegAvailable()) {
            throw new \InvalidArgumentException(
                'Este formato de audio no es compatible con WhatsApp y el servidor no puede convertirlo. Probá grabar de nuevo o adjuntar un MP3, OGG o M4A.'
            );
        }

        $sourceAbsolutePath = Storage::disk('public')->path($localMediaPath);
        // Guardamos el convertido junto al original (mismo directorio "messages/{tenant}")
        // con nombre nuevo; si el path viniera plano, dirname() devuelve "." y el
        // resultado queda igual de válido para Storage::disk('public').
        $convertedRelativePath = ($dir = dirname($localMediaPath)) !== '.'
            ? $dir.'/'.Str::uuid().'.ogg'
            : Str::uuid().'.ogg';
        $convertedAbsolutePath = Storage::disk('public')->path($convertedRelativePath);

        // Mismos flags que VoiceTranscoder: timestamps continuos, mono y sin metadata
        // del contenedor original; si no, Meta rechaza el OGG con 131053.
        $result = Process::timeout(30)->run([
            'ffmpeg', '-y',
            '-i', $sourceAbsolutePath,
            '-vn',
            '-map_metadata', '-1',
            '-af', 'asetpts=N/SR/TB',
            '-ac', '1',
            '-ar', '48000',
            '-c:a', 'libopus',
            '-b:a', '64k',
            '-avoid_negative_ts', 'make_zero',
            '-f', 'ogg',
            $convertedAbsolutePath,
        ]);

        if ($result->failed() || ! is_file($convertedAbsolutePath)) {
            Log::error('Error transcodificando audio a ogg/opus para WhatsApp', [
                'source' => $localMediaPath,
                'mime' => $mimeType,
                'exit_code' => $result->exitCode(),
                'stderr' => $result->errorOutput(),
            ]);

            throw new \InvalidArgumentException(
                'No se pudo convertir el audio a un formato compatible con WhatsApp. Probá grabar de nuevo.'
            );
        }

        return [$convertedRelativePath, 'audio/ogg', basename($convertedRelativePath)];
    }

    private function ffmpegAvailable(): bool
    {
        return Process::run(['which', 'ffmpeg'])->successful();
    }

    public function sendAudioMessageFromCRM(
        Conversation $conversation,
        string $localMediaPath,
        string $mediaUrl,
        string $mimeType,
        User $user,
        bool $voice = false,
        ?Message $replyTo = null,
    ): Message {
        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        [$uploadMediaPath, $uploadMimeType, $uploadFilename] =
            $this->ensureWhatsAppCompatibleAudio($localMediaPath, $mimeType);
        $wasTranscoded = $uploadMediaPath !== $localMediaPath;

        $uploadResponse = Http::withToken($businessToken)
            ->timeout(30)
            ->attach('file', Storage::disk('public')->get($uploadMediaPath), $uploadFilename, ['Content-Type' => $uploadMimeType])
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/media", [
                'messaging_product' => 'whatsapp',
                'type' => $uploadMimeType,
            ]);

        // El .ogg convertido es sólo para el upload a Meta; el CRM conserva y
        // reproduce el archivo original. Lo borramos apenas termina el upload.
        if ($wasTranscoded) {
            Storage::disk('public')->delete($uploadMediaPath);
        }

        if (! $uploadResponse->successful()) {
            throw new \RuntimeException('Error subiendo audio a WhatsApp: '.$uploadResponse->body());
        }

        $whatsappMediaId = $uploadResponse->json('id');

        $sendResponse = Http::withToken($businessToken)
            ->timeout(10)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => $recipientType,
                'to' => $to,
                'type' => 'audio',
                'audio' => [
                    'id' => $whatsappMediaId,
                    ...($voice ? ['voice' => true] : []),
                ],
                ...$this->replyContext($replyTo),
            ]);

        if (! $sendResponse->successful()) {
            $this->throwIfWindowClosed($sendResponse);
            throw new \RuntimeException('Error enviando audio por WhatsApp: '.$sendResponse->body());
        }

        $externalId = $sendResponse->json('messages.0.id');

        $message = Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $user->id,
            'content' => '',
            'message_type' => MessageType::Audio,
            'media_url' => $mediaUrl,
            'media_mime_type' => $mimeType,
            'media_filename' => basename($localMediaPath),
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => $externalId,
            'reply_to_message_id' => $replyTo?->id,
        ]);

        $conversation->update([
            'last_message_at' => $message->created_at,
            'last_message_content' => '🎵 Audio',
            // Handoff: si un humano responde, el bot se apaga en esta conversación.
            'ai_autoreply_enabled' => false,
        ]);
        app(AiTypingIndicatorService::class)->stop($conversation->id);

        try {
            $this->prepareForBroadcast($message);
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting outbound audio message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Lista de tipos de mensajes soportados por el CRM. Cualquier otro tipo
     * (reaction, unsupported, system, etc.) debe ser manejado explícitamente
     * o ignorado; no fabricar un "Mensaje multimedia" falso.
     */
    private function isSupportedMessageType(string $type): bool
    {
        return in_array($type, [
            'text',
            'image',
            'sticker',
            'document',
            'audio',
            'video',
            'location',
            'contacts',
            'flow_response',
            'order',
        ], true);
    }

    /**
     * Mensaje `order` (carrito del catálogo de WhatsApp): resumen legible y
     * los productos en `interactive`.
     *
     * @param  array<string, mixed>  $order
     * @return array{content: string, message_type: string, interactive: array<string, mixed>}
     */
    private function catalogOrderAttributes(array $order): array
    {
        $items = array_values(array_filter((array) ($order['product_items'] ?? []), 'is_array'));
        $text = trim((string) ($order['text'] ?? ''));

        return [
            'content' => '🛒 Carrito: '.count($items).' productos'.($text !== '' ? "\n{$text}" : ''),
            'message_type' => MessageType::Order->value,
            'interactive' => [
                'kind' => 'order',
                'catalog_id' => $order['catalog_id'] ?? null,
                'product_items' => $items,
            ],
        ];
    }

    /** @return array{type: string, value: ?string, content: string, target_external_id: ?string}|null */
    private function extractReplyInteraction(array $messageData): ?array
    {
        $type = $messageData['type'] ?? null;
        if ($type === 'button') {
            return [
                'type' => 'quick_reply',
                'value' => $messageData['button']['payload'] ?? $messageData['button']['text'] ?? null,
                'content' => (string) ($messageData['button']['text'] ?? ''),
                'target_external_id' => $messageData['context']['id'] ?? null,
            ];
        }
        if ($type === 'interactive' && isset($messageData['interactive']['button_reply'])) {
            $reply = $messageData['interactive']['button_reply'];

            return [
                'type' => 'quick_reply',
                'value' => $reply['id'] ?? $reply['title'] ?? null,
                'content' => (string) ($reply['title'] ?? ''),
                'target_external_id' => $messageData['context']['id'] ?? null,
            ];
        }

        return null;
    }

    private function recordReplyInteraction(Message $source, array $interaction): void
    {
        $target = $interaction['target_external_id']
            ? Message::query()->where('external_id', $interaction['target_external_id'])->first()
            : null;
        $recipient = $target?->broadcastRecipient;
        if (! $recipient || ! $recipient->campaign->resultsEnabled()) {
            return;
        }
        $recorded = MessageInteraction::firstOrCreate(
            ['deduplication_key' => 'reply:'.$source->external_id],
            [
                'broadcast_recipient_id' => $recipient->id,
                'target_message_id' => $target->id,
                'source_message_id' => $source->id,
                'contact_id' => $source->sender_id,
                'type' => $interaction['type'],
                'value' => $interaction['value'],
                'content' => $interaction['content'],
                'payload' => $interaction,
                'occurred_at' => $source->created_at ?? now(),
            ],
        );
        // Meta reintenta webhooks: solo la primera entrega etiqueta.
        if ($recorded->wasRecentlyCreated) {
            $this->tagContactFromReply($recipient, $interaction['value']);
        }
        broadcast(new BroadcastResultsUpdated($recipient->campaign->id, $recipient->id));
    }

    /**
     * Aplica la etiqueta que la difusión asoció al botón tocado. Corre en el
     * webhook sin usuario autenticado, por eso el tenant se filtra a mano.
     */
    private function tagContactFromReply(BroadcastRecipient $recipient, ?string $payload): void
    {
        $campaign = $recipient->campaign;
        $tagId = $campaign->replyTagIdFor($payload);
        if ($tagId === null) {
            return;
        }

        $tag = Tag::withoutGlobalScopes()->where('tenant_id', $campaign->tenant_id)->find($tagId);
        $contact = Contact::withoutGlobalScopes()->where('tenant_id', $campaign->tenant_id)->find($recipient->contact_id);
        if (! $tag || ! $contact) {
            return;
        }

        $contact->tags()->syncWithoutDetaching([
            $tag->id => ['tenant_id' => $campaign->tenant_id, 'assigned_by' => null],
        ]);
    }

    private function recordGenericReplyInteraction(Message $source, array $messageData): void
    {
        $contextId = $messageData['context']['id'] ?? null;
        $target = $contextId ? Message::query()->where('external_id', $contextId)->first() : null;
        $recipient = $target?->broadcastRecipient;
        if (! $recipient) {
            // broadcast_recipients.sent_at es timestamptz, mientras messages.created_at
            // es timestamp local. Usar el timestamp UTC de Meta evita comparar una
            // hora local contra UTC y descartar respuestas válidas como si la
            // difusión se hubiera enviado tres horas en el futuro.
            $receivedAt = $this->parseWebhookTimestamp($messageData['timestamp'] ?? null)->utc();
            $recipient = BroadcastRecipient::query()
                ->where('contact_id', $source->sender_id)
                ->whereHas('campaign', fn ($q) => $q->where('results_tracking_version', 1))
                ->whereNotNull('sent_at')
                ->whereBetween('sent_at', [$receivedAt->copy()->subDay(), $receivedAt])
                ->whereDoesntHave('interactions', fn ($q) => $q->where('type', 'reply'))
                ->latest('sent_at')->first();
            $target = $recipient?->message;
        }
        if (! $recipient || ! $recipient->campaign->resultsEnabled()) {
            return;
        }
        MessageInteraction::firstOrCreate(
            ['deduplication_key' => 'generic-reply:'.$source->external_id],
            [
                'broadcast_recipient_id' => $recipient->id,
                'target_message_id' => $target?->id,
                'source_message_id' => $source->id,
                'contact_id' => $source->sender_id,
                'type' => 'reply',
                'content' => $source->content,
                'payload' => ['inferred' => ! $contextId],
                'occurred_at' => $source->created_at ?? now(),
            ],
        );
        broadcast(new BroadcastResultsUpdated($recipient->campaign->id, $recipient->id));
    }

    /**
     * Reacción entrante del contacto. A diferencia del handler viejo
     * (recordReactionInteraction, más abajo), esto se guarda SIEMPRE en
     * message_reactions — no sólo si el target es de una campaña de difusión
     * con resultados habilitados. La escritura en message_interactions se
     * mantiene al final, sin tocarla, para no romper los reportes de difusión.
     */
    private function handleIncomingReaction(array $messageData, ?array $contactData, Channel $channel): void
    {
        $targetExternalId = $messageData['reaction']['message_id'] ?? null;
        if (! $targetExternalId) {
            Log::warning('WhatsApp reacción sin message_id, payload ignorado', [
                'reaction' => $messageData['reaction'] ?? null,
                'channel_id' => $channel->id,
            ]);

            return;
        }

        // withTrashed() es deliberado: si el mensaje fue borrado en el CRM
        // pero el contacto igual reaccionó en su teléfono, se registra sin
        // explotar. La burbuja no se ve (tombstone), pero el dato queda.
        $target = Message::withTrashed()->where('external_id', $targetExternalId)->first();
        if (! $target) {
            Log::info('WhatsApp reacción a mensaje desconocido en el CRM', [
                'external_id' => $targetExternalId,
                'channel_id' => $channel->id,
            ]);

            return;
        }

        // external_id es unique GLOBAL y el webhook es público sin validación
        // de firma: sin este guard, un wamid ajeno podría resolver a un
        // mensaje de otro tenant y filtrar quién reaccionó a qué.
        if ($target->tenant_id !== $channel->tenant_id) {
            Log::warning('WhatsApp reacción: mensaje resuelto pertenece a otro tenant, ignorada', [
                'external_id' => $targetExternalId,
                'target_tenant_id' => $target->tenant_id,
                'channel_tenant_id' => $channel->tenant_id,
            ]);

            return;
        }

        $contact = $this->findOrCreateContact($contactData, $messageData['from'] ?? '', $channel);

        if ($contact->isBlocked() && Conversation::withoutGlobalScopes()->whereKey($target->conversation_id)->value('kind') !== 'group') {
            return;
        }

        // La forma exacta del "remove" no está documentada por Meta; se trata
        // emoji ausente, null o vacío como remoción, de forma defensiva.
        $emoji = trim((string) ($messageData['reaction']['emoji'] ?? ''));

        Log::info('WhatsApp reaction payload', ['reaction' => $messageData['reaction'] ?? null]);

        $reactorKey = [
            'message_id' => $target->id,
            'reactor_type' => SenderType::CONTACT,
            'reactor_id' => $contact->id,
        ];

        $eventReactedAt = $this->parseWebhookTimestamp($messageData['timestamp'] ?? null)->utc();

        // Meta entrega con garantía at-least-once: un webhook reentregado o
        // fuera de orden no debe pisar un estado más nuevo (p.ej. 👍 luego ❤️,
        // donde el 👍 llega tarde) ni resucitar una reacción ya removida.
        //
        // Se compara contra el valor CRUDO de la columna, no contra el
        // atributo casteado: `reacted_at` es timestampTz y siempre se
        // escribe en UTC (acá y en el envío saliente), pero el cast
        // 'datetime' de Eloquent reaplica config('app.timezone') al parsear
        // sin importar el offset guardado — inofensivo en Postgres (el
        // driver preserva el offset real), pero en SQLite (usado en tests)
        // el offset se pierde y el valor se relee corrido 3h. Parsear el
        // crudo como UTC explícito evita depender de esa diferencia de
        // driver. Comparación a nivel de segundo porque el timestamp de
        // Meta viene truncado a segundos, mientras que un `reacted_at`
        // seteado con now() (envío saliente desde el CRM) conserva
        // microsegundos.
        $existing = MessageReaction::where($reactorKey)->first();
        if ($existing) {
            $existingReactedAt = Carbon::parse($existing->getRawOriginal('reacted_at'), 'UTC')->startOfSecond();
            if ($eventReactedAt->lt($existingReactedAt)) {
                Log::info('WhatsApp reacción fuera de orden ignorada', [
                    'external_id' => $messageData['id'] ?? null,
                    'existing_reacted_at' => $existingReactedAt,
                    'event_reacted_at' => $eventReactedAt,
                ]);

                return;
            }
        }

        try {
            if ($emoji === '') {
                MessageReaction::where($reactorKey)->delete();
            } else {
                MessageReaction::updateOrCreate($reactorKey, [
                    'tenant_id' => $target->tenant_id,
                    'conversation_id' => $target->conversation_id,
                    'emoji' => $emoji,
                    'external_id' => $messageData['id'] ?? null,
                    'reacted_at' => $eventReactedAt,
                ]);
            }
        } catch (QueryException $e) {
            // Dos webhooks concurrentes pasando el check-then-insert a la vez
            // sobre la unique de external_id: reentrega benigna, se ignora.
            Log::info('WhatsApp reacción duplicada ignorada (unique constraint)', [
                'external_id' => $messageData['id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        try {
            broadcast(MessageReactionUpdated::forMessage($target));
        } catch (\Exception $e) {
            Log::error('Error broadcasting reacción entrante: '.$e->getMessage());
        }

        // No tocar: mantiene el flujo de analítica de difusiones intacto.
        $this->recordReactionInteraction($messageData, $channel->tenant_id);
    }

    /**
     * Registra la reacción como MessageInteraction únicamente cuando el
     * mensaje reaccionado pertenece a una campaña de difusión con resultados
     * habilitados — es la tabla de analítica de campañas, no el almacén de
     * reacciones del chat (eso es message_reactions, ver handleIncomingReaction).
     */
    private function recordReactionInteraction(array $messageData, int $tenantId): void
    {
        $targetExternalId = $messageData['reaction']['message_id'] ?? null;
        if (! $targetExternalId) {
            return;
        }
        $target = Message::query()->where('external_id', $targetExternalId)->first();
        $recipient = $target?->broadcastRecipient;
        if (! $target || ! $recipient || ! $recipient->campaign->resultsEnabled()) {
            return;
        }
        $emoji = $messageData['reaction']['emoji'] ?? null;
        MessageInteraction::firstOrCreate(
            ['deduplication_key' => 'reaction:'.($messageData['id'] ?? sha1(json_encode($messageData)))],
            [
                'broadcast_recipient_id' => $recipient->id,
                'target_message_id' => $target->id,
                'contact_id' => $target->conversation?->contact_id,
                'type' => $emoji ? 'reaction' : 'reaction_removed',
                'value' => $emoji,
                'payload' => $messageData['reaction'],
                // occurred_at es timestampTz: sin ->utc() acá queda 3h corrido
                // respecto de message_reactions.reacted_at para el mismo evento
                // (parseWebhookTimestamp devuelve hora local de la app).
                'occurred_at' => $this->parseWebhookTimestamp($messageData['timestamp'] ?? null)->utc(),
            ],
        );
        broadcast(new BroadcastResultsUpdated($recipient->campaign->id, $recipient->id));
    }

    /** Build the native WhatsApp contacts payload from CRM contacts. */
    public function buildContactCards(iterable $contacts): array
    {
        $contacts = collect($contacts)->values();
        $fields = ContactField::forTenant((int) ($contacts->first()?->tenant_id ?? 0));

        return $contacts->map(function (Contact $contact) use ($fields): array {
            $custom = is_array($contact->custom_data) ? $contact->custom_data : [];
            $phones = [];
            if ($contact->phone) {
                $phones[] = ['phone' => $contact->phone];
            }
            $emails = [];
            if ($contact->email) {
                $emails[] = ['email' => $contact->email];
            }
            foreach ($fields as $field) {
                $value = $custom[$field->key] ?? null;
                if ($value === null || $value === '' || is_array($value)) {
                    continue;
                }
                if ($field->type?->value === 'phone') {
                    $phones[] = ['phone' => (string) $value];
                }
                if ($field->type?->value === 'email') {
                    $emails[] = ['email' => (string) $value];
                }
            }
            $dedupe = static fn (array $items, string $key): array => collect($items)->unique(fn ($item) => strtolower((string) ($item[$key] ?? '')))->values()->all();
            $card = [
                'name' => ['formatted_name' => (string) ($contact->name ?: $contact->phone ?: 'Sin nombre')],
            ];
            if ($phones !== []) {
                $card['phones'] = $dedupe($phones, 'phone');
            }
            if ($emails !== []) {
                $card['emails'] = $dedupe($emails, 'email');
            }
            $org = [];
            foreach (['company' => 'company', 'department' => 'department', 'job_title' => 'title'] as $key => $target) {
                if (($custom[$key] ?? null) !== null && $custom[$key] !== '') {
                    $org[$target] = (string) $custom[$key];
                }
            }
            if ($org !== []) {
                $card['org'] = $org;
            }
            if (($birthday = $custom['birthday'] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $birthday)) {
                $card['birthday'] = $birthday;
            }
            $urls = [];
            foreach ($fields as $field) {
                if ($field->type?->value === 'url' && ! empty($custom[$field->key]) && is_string($custom[$field->key])) {
                    $urls[] = ['url' => $custom[$field->key]];
                }
            }
            if ($urls !== []) {
                $card['urls'] = $dedupe($urls, 'url');
            }

            return $card;
        })->values()->all();
    }

    public function sendContactsMessageFromCRM(Conversation $conversation, array $cards, User $user): Message
    {
        ['to' => $to, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] = $this->resolveOutboundWhatsAppContext($conversation);
        $response = Http::withToken($businessToken)->timeout(10)->post(
            'https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages",
            ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'contacts', 'contacts' => $cards]
        );
        if (! $response->successful()) {
            throw new \RuntimeException('Error enviando contactos a WhatsApp: '.$response->body());
        }
        $message = Message::create([
            'tenant_id' => $conversation->tenant_id, 'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER, 'sender_id' => $user->id,
            'content' => count($cards).' contactos compartidos', 'message_type' => MessageType::Contacts,
            'contacts' => $cards, 'direction' => MessageDirection::OUTBOUND,
            'delivered_at' => now(), 'external_id' => $response->json('messages.0.id'),
        ]);
        $conversation->update(['last_message_at' => $message->created_at, 'last_message_content' => '👤 '.count($cards).' contactos compartidos', 'ai_autoreply_enabled' => false]);
        app(AiTypingIndicatorService::class)->stop($conversation->id);
        try {
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting outbound contacts message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Detecta si un webhook entrante representa la eliminación de un mensaje
     * por parte del contacto desde su celular ("delete for everyone").
     *
     * Meta puede enviarlo como:
     *   1) type: "unsupported" con errors[].code = 131051 y original en context.id
     *   2) type: "revoke" con revoke.original_message_id
     */
    private function isMessageDeletionEvent(array $messageData): bool
    {
        $type = $messageData['type'] ?? null;

        if ($type === 'revoke') {
            return ! empty($messageData['revoke']['original_message_id']);
        }

        if ($type !== 'unsupported') {
            return false;
        }

        $errors = $messageData['errors'] ?? [];
        if (! is_array($errors)) {
            return true;
        }

        foreach ($errors as $error) {
            $code = $error['code'] ?? null;
            if ($code === 131051 || $code === '131051') {
                return true;
            }
        }

        // Si llega type=unsupported sin errors, igual asumimos delete para no
        // crear un mensaje fantasma.
        return true;
    }

    /**
     * Detecta el id original de un mensaje editado por el contacto desde su celular.
     * Devuelve null si el mensaje no parece ser una edición.
     *
     * Meta puede enviarlo con varias formas. Soportamos:
     *   1) context.edited === true (formato histórico)
     *   2) messages[].edited === true con original id en context.id
     *   3) type: "edit" con edit.original_message_id
     */
    private function detectEditedMessageOriginalId(array $messageData): ?string
    {
        $context = $messageData['context'] ?? [];
        $originalId = $context['id'] ?? null;

        if (! empty($context['edited']) && $originalId) {
            return $originalId;
        }

        if (! empty($messageData['edited']) && $originalId) {
            return $originalId;
        }

        $editOriginalId = $messageData['edit']['original_message_id'] ?? null;
        if (($messageData['type'] ?? null) === 'edit' && $editOriginalId) {
            return $editOriginalId;
        }

        return null;
    }

    /**
     * Un documento guarda su caption como contenido y el nombre original como
     * filename (igual que los archivos que se suben desde el CRM). Antes el
     * nombre iba en el contenido y el caption se perdía.
     *
     * @return array{content: string, type: string, media_id: string|null, filename: string|null}
     */
    private function extractMessageData(array $messageData): array
    {
        $type = $messageData['type'] ?? 'unknown';

        $content = match ($type) {
            'text' => $messageData['text']['body'] ?? '',
            'button' => $messageData['button']['text'] ?? '',
            'interactive' => $messageData['interactive']['button_reply']['title'] ?? $messageData['interactive']['list_reply']['title'] ?? '',
            'edit' => $messageData['edit']['message']['text']['body']
                ?? $messageData['edit']['text']['body']
                ?? '',
            'image' => $messageData['image']['caption'] ?? '',
            'sticker' => '',
            'document' => $messageData['document']['caption'] ?? '',
            'audio' => '',
            'video' => $messageData['video']['caption'] ?? '',
            'location' => 'Ubicación compartida',
            'contacts' => count($messageData['contacts'] ?? []).' contactos compartidos',
            default => '',
        };

        $mediaId = match ($type) {
            'image' => $messageData['image']['id'] ?? null,
            'sticker' => $messageData['sticker']['id'] ?? null,
            'document' => $messageData['document']['id'] ?? null,
            'audio' => $messageData['audio']['id'] ?? null,
            'video' => $messageData['video']['id'] ?? null,
            default => null,
        };

        $mappedType = match ($type) {
            'text' => 'text',
            'edit' => 'text',
            'image' => 'image',
            'sticker' => 'sticker',
            'document' => 'document',
            'audio' => 'audio',
            'video' => 'video',
            'contacts' => 'contacts',
            default => 'text',
        };

        return [
            'content' => $content,
            'type' => $mappedType,
            'media_id' => $mediaId,
            'contacts' => ($type === 'contacts' && is_array($messageData['contacts'] ?? null)) ? $messageData['contacts'] : null,
            'filename' => $type === 'document' ? ($messageData['document']['filename'] ?? null) : null,
        ];
    }

    /**
     * @return array{url: string, mime_type: string, filename: string}
     */
    private function downloadWhatsAppMedia(string $mediaId, string $accessToken, int $tenantId): array
    {

        $metaResponse = Http::withToken($accessToken)
            ->timeout(10)
            ->get("https://graph.facebook.com/{$this->graphVersion()}/{$mediaId}");

        if (! $metaResponse->successful()) {
            Log::error("Error obteniendo URL de media WhatsApp: {$metaResponse->body()}");

            return ['url' => '', 'mime_type' => '', 'filename' => ''];
        }

        $mediaUrl = $metaResponse->json('url');
        // Sin parámetros, como en Instagram y Messenger: las notas de voz llegan
        // como "audio/ogg; codecs=opus" y con eso se guardaban como .bin.
        $mimeType = trim(explode(';', (string) $metaResponse->json('mime_type', 'application/octet-stream'))[0]);

        $fileResponse = Http::withToken($accessToken)->timeout(30)->get($mediaUrl);

        if (! $fileResponse->successful()) {
            Log::error("Error descargando media de WhatsApp: {$fileResponse->status()}");

            return ['url' => '', 'mime_type' => '', 'filename' => ''];
        }

        $extension = $this->mimeToExtension($mimeType);
        $filename = uniqid('wa_').'.'.$extension;
        $path = "messages/{$tenantId}/{$filename}";

        Storage::disk('public')->put($path, $fileResponse->body());

        return [
            'url' => '/storage/'.$path,
            'mime_type' => $mimeType,
            'filename' => $filename,
        ];
    }

    public function normalizePhoneForWhatsApp(string $phone): string
    {
        if (strpos($phone, '549') === 0) {
            return '54'.substr($phone, 3);
        }

        return $phone;
    }

    private function isSiCrmAlertsPhone(?string $phone): bool
    {
        $alerts = preg_replace('/\D+/', '', (string) config('services.si_crm_alerts.display_number'));
        $candidate = preg_replace('/\D+/', '', (string) $phone);
        if (str_starts_with($alerts, '549')) {
            $alerts = '54'.substr($alerts, 3);
        }
        if (str_starts_with($candidate, '549')) {
            $candidate = '54'.substr($candidate, 3);
        }

        return $alerts !== '' && $candidate !== '' && hash_equals($alerts, $candidate);
    }

    /**
     * @return array{to: string, recipient_type: string, business_phone_id: string, business_token: string}
     */
    public function resolveOutboundWhatsAppContext(Conversation $conversation): array
    {
        $channel = $conversation->channel;
        if (! $channel) {
            throw new \InvalidArgumentException('La conversación no tiene un canal asociado.');
        }

        $credentials = $this->resolveWhatsAppCredentials($channel);

        if ($conversation->isGroup()) {
            $group = $conversation->whatsappGroup;
            if (! $group || ! $group->group_id || ! $group->isActive()) {
                throw new \InvalidArgumentException('El grupo todavía se está creando en WhatsApp o ya no está activo.');
            }

            return [
                'to' => $group->group_id,
                'recipient_type' => 'group',
                ...$credentials,
            ];
        }

        $contact = $conversation->contact;
        if ($contact?->isBlocked()) {
            throw new ContactBlockedException;
        }

        $phone = $contact?->phone;
        if (! $phone) {
            throw new \InvalidArgumentException('La conversación no tiene un teléfono de contacto válido.');
        }

        return [
            'to' => $this->normalizePhoneForWhatsApp($phone),
            'recipient_type' => 'individual',
            ...$credentials,
        ];
    }

    /**
     * Marca el último mensaje entrante como leído en Meta (doble check azul).
     * Fail-safe: registra warning y no lanza si el canal no es WA, la config falla o Meta rechaza.
     */
    public function markIncomingAsReadOnMeta(Conversation $conversation, string $externalId): void
    {
        try {
            $channel = $conversation->channel;
            if (! $channel || $channel->type !== ChannelType::WHATSAPP || ! $channel->isActive()) {
                return;
            }

            $waConfig = $channel->whatsappConfig;
            if (! $waConfig || ! $waConfig->phone_number_id) {
                return;
            }

            $businessToken = $waConfig->getDecryptedToken();
            if (! $businessToken) {
                return;
            }

            $response = Http::withToken($businessToken)
                ->timeout(10)
                ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$waConfig->phone_number_id}/messages", [
                    'messaging_product' => 'whatsapp',
                    'status' => 'read',
                    'message_id' => $externalId,
                ]);

            if (! $response->successful()) {
                Log::warning('WhatsApp markAsRead falló', [
                    'conversation_id' => $conversation->id,
                    'external_id' => $externalId,
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('WhatsApp markAsRead excepción: '.$e->getMessage(), [
                'conversation_id' => $conversation->id,
                'external_id' => $externalId,
            ]);
        }
    }

    private function mimeToExtension(string $mimeType): string
    {
        return match ($mimeType) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'video/mp4' => 'mp4',
            'video/3gpp' => '3gp',
            'audio/aac' => 'aac',
            'audio/ogg' => 'ogg',
            'audio/mpeg' => 'mp3',
            'application/pdf' => 'pdf',
            default => 'bin',
        };
    }

    /**
     * @param  bool  $isHistory  Mensaje viejo importado: no se avisa en tiempo real (miles
     *                           harían recargar cada bandeja) ni lo responde la IA. La
     *                           ventana de 24 h no lo frena: created_at es el de la importación.
     */
    private function createMessage(array $messageData, bool $isHistory = false): Message
    {
        $message = Message::create($messageData);

        // Si el contacto responde después de un mensaje saliente, necesariamente
        // abrió la conversación. Meta puede omitir el webhook `read` cuando el
        // contacto desactiva las confirmaciones de lectura; la respuesta es una
        // evidencia más fuerte y permite completar el estado sin inventarlo.
        if ($message->direction === MessageDirection::INBOUND) {
            $this->grantConsentFromInboundMessage($message);
            $this->inferReadFromInboundReply($message);
        }

        if (isset($messageData['conversation_id'])) {
            $type = $messageData['message_type'] ?? 'text';
            $lastContent = match ($type) {
                'image' => '📷 '.($messageData['content'] ?: 'Imagen'),
                'sticker' => '🏷️ Sticker',
                'video' => '🎥 '.($messageData['content'] ?: 'Video'),
                'audio' => '🎵 Audio',
                'document' => '📄 '.($messageData['content'] ?: ($messageData['media_filename'] ?? null) ?: 'Documento'),
                'contacts' => '👤 '.($messageData['content'] ?: 'Contactos compartidos'),
                default => $messageData['content'] ?? '',
            };

            $conversationUpdates = [
                'last_message_at' => $message->created_at,
                'last_message_content' => $lastContent,
            ];

            // Handoff: un eco saliente de un humano (respuesta desde el
            // WhatsApp Business App vía processSmbMessageEchoes) apaga el bot,
            // igual que los send*FromCRM. Sin esto, un INBOUND posterior podría
            // disparar la auto-respuesta pese a que ya intervino una persona.
            if ($message->direction === MessageDirection::OUTBOUND
                && $message->sender_type === SenderType::USER) {
                $conversationUpdates['ai_autoreply_enabled'] = false;
            }

            Conversation::where('id', $messageData['conversation_id'])
                ->update($conversationUpdates);
            if ($message->direction === MessageDirection::OUTBOUND
                && $message->sender_type === SenderType::USER) {
                app(AiTypingIndicatorService::class)->stop((int) $messageData['conversation_id']);
            }
        }

        if (! $isHistory) {
            $this->broadcastNewMessage($message, $messageData['tenant_id']);
            $this->maybeDispatchAiReply($message);
        }

        return $message;
    }

    private function broadcastNewMessage(Message $message, int $tenantId): void
    {
        try {
            $this->prepareForBroadcast($message);
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $tenantId));
        } catch (\Exception $e) {
            Log::error('Error broadcasting message: '.$e->getMessage());
        }
    }

    /**
     * Escribir un mensaje INBOUND es la misma evidencia de consentimiento que
     * usa el backfill de la migración 2026_08_30_090000: si la persona inició
     * o continuó la conversación, dio su opt-in. Sin esto, un contacto nuevo
     * que escribe después del deploy —o uno existente que recién ahora
     * inicia contacto— quedaría en `unknown` para siempre y una difusión de
     * marketing normal lo excluiría igual que a alguien que nunca escribió.
     *
     * No pisa `denied`: es un opt-out explícito (incluye el que deja el
     * error 131050 de Meta) y no se revierte por seguir recibiendo mensajes
     * del mismo contacto. Tampoco reescribe un `granted` ya existente.
     */
    private function grantConsentFromInboundMessage(Message $message): void
    {
        if ($message->sender_type !== SenderType::CONTACT || $message->sender_id === null) {
            return;
        }

        Contact::whereKey($message->sender_id)
            ->whereNull('marketing_consent_status')
            ->update([
                'marketing_consent_status' => MarketingConsentStatus::Granted->value,
                'marketing_consent_source' => 'inbound_message',
                'marketing_consent_at' => $message->created_at,
            ]);
    }

    /**
     * Igual que ConversationController::attachSenderNames() pero para el
     * mensaje único que se está por emitir por WebSocket: sin esto, un
     * inbound de grupo llega en vivo sin nombre de autor y sólo lo recupera
     * al recargar la conversación (show()/fetchMessages() sí lo adjuntan).
     */
    private function attachSenderNameForGroupBroadcast(Message $message): void
    {
        if ($message->sender_type !== SenderType::CONTACT || ! $message->sender_id) {
            return;
        }

        $conversation = Conversation::withoutGlobalScopes()->find($message->conversation_id);
        if (! $conversation || ! $conversation->isGroup()) {
            return;
        }

        $name = Contact::withoutGlobalScopes()->where('id', $message->sender_id)->value('name');
        if ($name) {
            $message->setAttribute('sender', ['id' => $message->sender_id, 'name' => $name]);
        }
    }

    /**
     * Deja el mensaje listo para emitir: carga la cita y adjunta el nombre del
     * autor (del mensaje y del citado) en grupos.
     */
    private function prepareForBroadcast(Message $message): void
    {
        $message->loadReplyPreview();
        $this->attachSenderNameForGroupBroadcast($message);
        if ($message->relationLoaded('replyTo') && $message->replyTo !== null) {
            $this->attachSenderNameForGroupBroadcast($message->replyTo);
        }
    }

    /**
     * `context.message_id` de la Cloud API para responder citando un mensaje.
     */
    private function replyContext(?Message $replyTo): array
    {
        return $replyTo?->external_id
            ? ['context' => ['message_id' => $replyTo->external_id]]
            : [];
    }

    private function inferReadFromInboundReply(Message $inboundMessage): void
    {
        $readAt = $inboundMessage->delivered_at ?? $inboundMessage->created_at;

        $unreadOutboundMessages = Message::query()
            ->where('conversation_id', $inboundMessage->conversation_id)
            ->where('direction', MessageDirection::OUTBOUND)
            ->whereNull('read_at')
            ->where('id', '<', $inboundMessage->id)
            ->get();

        foreach ($unreadOutboundMessages as $outboundMessage) {
            $outboundMessage->update([
                'delivered_at' => $outboundMessage->delivered_at ?? $readAt,
                'read_at' => $readAt,
            ]);

            try {
                broadcast(new MessageStatusUpdated($outboundMessage));
            } catch (\Exception $e) {
                Log::error('Error broadcasting inferred WhatsApp read status: '.$e->getMessage());
            }
        }
    }

    /**
     * Despacha la generación de respuesta automática de IA si corresponde:
     * mensaje entrante que la IA lee (MessageType::readByAi) del contacto, conversación con auto-respuesta
     * activa y tenant con config de IA habilitada. El job revalida y aplica el
     * gate BYOK (key propia) antes de responder.
     *
     * El delay + ShouldBeUnique del job agrupan ráfagas de mensajes
     * consecutivos en una sola respuesta.
     */
    private function maybeDispatchAiReply(Message $message): void
    {
        if ($message->direction !== MessageDirection::INBOUND
            || $message->sender_type !== SenderType::CONTACT
            || ! in_array($message->message_type, MessageType::readByAi(), true)) {
            return;
        }

        $conversation = Conversation::find($message->conversation_id);
        if (! $conversation || ! $conversation->aiAutoreplyActive()) {
            return;
        }

        // Guard duro: un bot respondiendo en un grupo de venta es un riesgo
        // real. No alcanza con ai_autoreply_enabled=false al crear el grupo
        // (alguien podría reactivarlo); se corta acá sin importar el flag.
        if ($conversation->isGroup()) {
            return;
        }

        // Chequeo barato para no encolar jobs no-op en tenants sin IA activa.
        // El job hace la validación completa (incluye desencriptar la key).
        if (! app(AiReplyEligibility::class)->hasUsableConfig($message->tenant_id)) {
            return;
        }

        $typing = app(AiTypingIndicatorService::class);
        $typing->start($conversation, $message);

        try {
            GenerateAiReplyJob::dispatch($conversation->id)
                ->delay(now()->addSeconds(8));
        } catch (\Throwable $e) {
            $typing->stop($conversation->id, $message->id);
            throw $e;
        }
    }

    /**
     * Procesa el webhook smb_app_state_sync (coexistencia).
     * Sincroniza los contactos del WhatsApp Business App al CRM.
     *
     * Meta sólo define dos actions: `add` (que cubre alta Y edición) y `remove`,
     * que además llega sin los campos de nombre. Aceptamos variantes extra
     * (added/edit/update/delete…) por robustez, pero no son parte del contrato.
     *
     * Ojo: el objeto `contact` de Meta trae full_name, first_name y phone_number.
     * No incluye ningún id de usuario, así que el phone es la única clave estable.
     *
     * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users
     *
     * @param  int|null  $channelId  Canal (número) de la agenda: queda como origen de los contactos sin origen.
     * @return int Contactos creados o actualizados en este lote. El caller lo usa
     *             para registrar que el sync realmente trajo datos.
     */
    public function processSmbAppStateSync(array $changeValue, int $tenantId, ?int $channelId = null): int
    {
        $upserted = 0;
        $stateSync = $changeValue['state_sync'] ?? [];

        // Acciones que significan crear/actualizar el contacto en el CRM.
        $upsertActions = ['add', 'added', 'edit', 'edited', 'update', 'updated'];

        // Acciones que significan que el contacto fue eliminado de la agenda.
        // No borramos el registro para preservar historial de conversaciones.
        $removeActions = ['remove', 'removed', 'delete', 'deleted'];

        foreach ($stateSync as $syncItem) {
            if (($syncItem['type'] ?? '') !== 'contact') {
                continue;
            }

            $contactData = $syncItem['contact'] ?? [];
            $this->logUnexpectedContactFields($contactData);
            $action = strtolower(trim($syncItem['action'] ?? 'add'));
            $phoneNumber = $contactData['phone_number'] ?? null;
            $bsuid = $contactData['user_id'] ?? null;
            $fullName = $contactData['full_name'] ?? $contactData['first_name'] ?? 'Sin nombre';

            if (! $phoneNumber && ! $bsuid) {
                Log::warning('smb_app_state_sync: contacto sin phone_number ni user_id, ignorado', [
                    'action' => $action,
                ]);

                continue;
            }

            if (in_array($action, $upsertActions, true)) {
                if ($phoneNumber) {
                    // Anti-duplicado: si antes llegó el mismo contacto sin phone (keyed por
                    // external_id/BSUID) y ahora llega con phone, actualizamos ese registro
                    // en vez de crear uno nuevo.
                    if ($bsuid) {
                        $existingByBsuid = Contact::where('tenant_id', $tenantId)
                            ->where('external_id', $bsuid)
                            ->whereNull('phone')
                            ->first();

                        if ($existingByBsuid) {
                            $existingByBsuid->update([
                                'phone' => $phoneNumber,
                                'name' => $fullName,
                            ]);
                            $upserted++;

                            continue;
                        }
                    }

                    $contact = Contact::updateOrCreate(
                        ['tenant_id' => $tenantId, 'phone' => $phoneNumber],
                        ['name' => $fullName, 'external_id' => $bsuid, 'source' => 'whatsapp']
                    );
                    $this->stampAgendaOrigin($contact, $channelId);
                    $upserted++;
                } else {
                    // Sin phone_number (username activado o sin mensajes recientes).
                    // Anti-duplicado: si ya existe por external_id, actualizamos ese registro
                    // en vez de crear uno nuevo.
                    $existingByBsuid = Contact::where('tenant_id', $tenantId)
                        ->where('external_id', $bsuid)
                        ->first();

                    if ($existingByBsuid) {
                        $existingByBsuid->update(['name' => $fullName]);
                        $upserted++;

                        continue;
                    }

                    $contact = Contact::updateOrCreate(
                        ['tenant_id' => $tenantId, 'external_id' => $bsuid],
                        ['name' => $fullName, 'source' => 'whatsapp']
                    );
                    $this->stampAgendaOrigin($contact, $channelId);
                    $upserted++;
                }
            } elseif (in_array($action, $removeActions, true)) {
                // Preservamos el contacto y su historial; solo lo logueamos.
                Log::info('smb_app_state_sync: contacto removido de WA Business App (no se elimina del CRM)', [
                    'tenant_id' => $tenantId,
                    'phone' => $phoneNumber,
                    'external_id' => $bsuid,
                    'name' => $fullName,
                ]);
            } else {
                Log::warning('smb_app_state_sync: action desconocida ignorada', [
                    'action' => $action,
                    'phone' => $phoneNumber,
                    'external_id' => $bsuid,
                ]);
            }
        }

        return $upserted;
    }

    /**
     * Un contacto que llega por la agenda de un número y todavía no tiene
     * origen queda con ese número como origen. DB::table para no mover
     * updated_at ("Últ. contacto").
     */
    private function stampAgendaOrigin(Contact $contact, ?int $channelId): void
    {
        if ($channelId === null || $contact->origin_channel_id !== null || $contact->contact_origin_id !== null) {
            return;
        }

        DB::table('contacts')
            ->where('id', $contact->id)
            ->whereNull('origin_channel_id')
            ->whereNull('contact_origin_id')
            ->update(['origin_channel_id' => $channelId]);
    }

    /**
     * Campos que Meta documenta para el objeto `contact` de smb_app_state_sync.
     *
     * `user_id` (BSUID) no figura en el ejemplo de la doc de coexistencia pero sí
     * llega cuando el feature está habilitado, y ya lo consumimos más arriba.
     *
     * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users
     */
    private const KNOWN_SMB_CONTACT_FIELDS = [
        'full_name',
        'first_name',
        'phone_number',
        'user_id',
        'parent_user_id',
        'username',
    ];

    /**
     * Loguea los NOMBRES de campos no documentados que Meta mande en el objeto
     * `contact`.
     *
     * Motivo: la doc de Meta no expone ninguna foto de perfil del contacto — el
     * único `profile_picture_url` de la Graph API pertenece al perfil del NEGOCIO,
     * no al del cliente. Esta sonda existe para verificar ese negativo contra
     * tráfico real, porque Meta a veces agrega campos antes de documentarlos. Si
     * algún día aparece algo con forma de imagen, queda registrado acá.
     *
     * Sólo se loguean las CLAVES, nunca los valores: el contenido son datos
     * personales del contacto y no deben terminar en los logs.
     */
    private function logUnexpectedContactFields(array $contactData): void
    {
        if ($contactData === []) {
            return;
        }

        $unexpected = array_diff(array_keys($contactData), self::KNOWN_SMB_CONTACT_FIELDS);

        if ($unexpected === []) {
            return;
        }

        Log::info('smb_app_state_sync: campos no documentados en el contacto', [
            'fields' => array_values($unexpected),
        ]);
    }

    /**
     * Procesa mensajes enviados desde la app de WhatsApp Business (coexistencia).
     * Estos llegan como smb_message_echoes y son mensajes OUTBOUND que el negocio
     * envió desde la app, no desde el CRM.
     */
    public function processSmbMessageEchoes(array $webhookData): void
    {
        $value = $webhookData['value'] ?? null;
        if (! is_array($value)) {
            return;
        }

        $echoes = $value['message_echoes'] ?? [];
        if (empty($echoes)) {
            return;
        }

        $channel = $this->resolveChannelFromWebhook($value, 'smb_message_echoes');
        if (! $channel) {
            return;
        }

        $tenantId = $channel->tenant_id;

        foreach ($echoes as $echo) {
            $customerPhone = $echo['to'] ?? null;
            if (! $customerPhone) {
                continue;
            }
            if ($this->isSiCrmAlertsPhone($customerPhone)) {
                continue;
            }

            $externalId = $echo['id'] ?? null;
            if ($externalId && Message::where('tenant_id', $tenantId)->where('external_id', $externalId)->exists()) {
                continue;
            }

            $echoType = $echo['type'] ?? 'unknown';
            if (! $this->isSupportedMessageType($echoType)) {
                Log::warning('smb_message_echoes: tipo no soportado, echo ignorado', [
                    'type' => $echoType,
                    'echo' => $echo,
                    'tenant_id' => $tenantId,
                ]);

                continue;
            }

            $contact = $this->findOrCreateContact(null, $customerPhone, $channel);
            $conversation = $this->findOrCreateConversation($contact, $channel);
            $sentAt = $this->parseWebhookTimestamp($echo['timestamp'] ?? null);

            // Antes de crear el eco: su broadcast refresca los contadores de no leídos.
            $conversation->markReadByNativeAppReply($sentAt);

            $extracted = $this->extractMessageData($echo);
            $mediaFields = [];
            if ($extracted['media_id'] && $extracted['type'] !== 'text') {
                $waConfig = $channel->whatsappConfig;
                if ($waConfig) {
                    $accessToken = Crypt::decryptString($waConfig->bussines_token);
                    $mediaFields = $this->downloadWhatsAppMedia(
                        $extracted['media_id'],
                        $accessToken,
                        $tenantId
                    );
                }
            }

            $this->createMessage([
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation->id,
                'sender_type' => SenderType::USER,
                'sender_id' => $channel->user_id,
                'content' => $extracted['content'],
                'message_type' => $extracted['type'],
                'media_url' => $mediaFields['url'] ?? null,
                'media_mime_type' => $mediaFields['mime_type'] ?? null,
                'media_filename' => $extracted['filename'] ?? $mediaFields['filename'] ?? null,
                'direction' => MessageDirection::OUTBOUND,
                'sent_from_native_app' => true,
                'external_id' => $externalId,
                'delivered_at' => $sentAt,
                'reply_to_message_id' => Message::replyTargetIdByExternalId($conversation->id, $echo['context']['id'] ?? null),
            ]);
        }
    }

    /**
     * Procesa el webhook del paso 2 de coexistencia (sync_type=history).
     *
     * Shape real, confirmado contra la doc oficial de Meta (Onboard WhatsApp
     * Business app users) y contra payloads de producción:
     *   value.history[] = [{
     *     metadata: { phase, chunk_order, progress },
     *     threads: [{
     *       id: "<wa_id del contacto, SIN 9 en AR>",
     *       messages: [{ id, from, to?, timestamp, type, text: {...}, history_context: { status }, ... }],
     *     }],
     *   }]
     *
     * El teléfono del contacto sale de threads[].id, no de messages[].to: `to`
     * sólo viene poblado cuando el mensaje representa un smb_message_echo, no en
     * el resto del historial (documentado explícitamente por Meta).
     *
     * La dirección se determina comparando `from` contra el número del negocio
     * (metadata.display_phone_number del propio webhook, más phone_number/
     * display_phone_number de la config) normalizados a dígitos puros vía
     * normalizePhoneForWhatsApp, porque display_phone_number en DB puede venir
     * formateado ("+54 9 223 436-3047") mientras que `from` siempre llega en
     * dígitos puros sin el 9 argentino.
     *
     * media_placeholder no se descarta: se persiste como mensaje de texto
     * provisorio. Meta promete un webhook posterior con el mismo wamid y el
     * contenido real "only if the message was sent within the last two weeks";
     * ese caso se resuelve con un updateOrCreate por external_id (ver más abajo),
     * nunca con un create nuevo, porque external_id es unique global en messages.
     *
     * @return array{imported: int, progress: int, phase: int|null, error_code: int|null}
     */
    public function processHistorySync(array $value, Channel $channel): array
    {
        $historyChunks = $value['history'] ?? [];

        // "Messaging history not shared": Meta entrega un chunk sin threads y con
        // un error explícito en vez de contenido. No es un fallo de nuestro lado.
        $errorCode = data_get($value, 'history.0.error.code') ?? data_get($value, 'errors.0.code');

        if (empty($historyChunks)) {
            return ['imported' => 0, 'progress' => 0, 'phase' => null, 'error_code' => $errorCode];
        }

        $tenantId = $channel->tenant_id;
        $waConfig = $channel->whatsappConfig;
        $businessNumbers = array_filter(array_map(
            fn (?string $n) => $n ? $this->normalizePhoneForWhatsApp(preg_replace('/\D/', '', $n)) : null,
            [
                $waConfig?->phone_number,
                $waConfig?->display_phone_number,
                data_get($value, 'metadata.display_phone_number'),
            ]
        ));

        $imported = 0;
        $progress = 0;
        $phase = null;

        foreach ($historyChunks as $chunk) {
            $progress = max($progress, (int) ($chunk['metadata']['progress'] ?? 0));
            $phase = $chunk['metadata']['phase'] ?? $phase;

            foreach ($chunk['threads'] ?? [] as $thread) {
                $threadPhone = $thread['id'] ?? null;

                foreach ($thread['messages'] ?? [] as $historyMessage) {
                    // Sólo se cuenta el `create`: un `update` es un placeholder
                    // resuelto por un webhook posterior con el mismo wamid, y
                    // Meta reentrega contenido duplicado entre chunks del mismo
                    // sync. Contar ambos infla el número muy por encima de los
                    // mensajes que realmente terminan en el chat.
                    if ($this->importHistoryMessage($historyMessage, $threadPhone, $businessNumbers, $channel, $tenantId) === 'created') {
                        $imported++;
                    }
                }
            }
        }

        return ['imported' => $imported, 'progress' => $progress, 'phase' => $phase, 'error_code' => $errorCode];
    }

    /**
     * @return 'created'|'updated'|'skipped'
     */
    private function importHistoryMessage(
        array $historyMessage,
        ?string $threadPhone,
        array $businessNumbers,
        Channel $channel,
        int $tenantId
    ): string {
        $externalId = $historyMessage['id'] ?? null;
        $type = $historyMessage['type'] ?? 'unknown';

        $isPlaceholder = $type === 'media_placeholder';
        if (! $isPlaceholder && ! $this->isSupportedMessageType($type)) {
            // reaction/edit/revoke/button/errors: mismo criterio que
            // processIncomingMessage, se ignoran sin frenar el resto del batch.
            return 'skipped';
        }

        $from = $historyMessage['from'] ?? null;
        $fromNormalized = $from ? $this->normalizePhoneForWhatsApp(preg_replace('/\D/', '', $from)) : null;
        $isOutbound = $fromNormalized && in_array($fromNormalized, $businessNumbers, true);

        // El contacto siempre es el otro extremo del thread, nunca el negocio.
        $customerPhone = $isOutbound
            ? ($threadPhone ?? $historyMessage['to'] ?? null)
            : ($from ?? $threadPhone);
        // Las alertas de SI CRM no son clientes. Sólo cuenta el otro extremo:
        // el número de alertas puede ser también el negocio de este canal.
        if ($this->isSiCrmAlertsPhone($customerPhone)) {
            return 'skipped';
        }

        if (! $customerPhone) {
            return 'skipped';
        }

        $existing = $externalId ? Message::where('external_id', $externalId)->first() : null;

        $contact = $this->findOrCreateContact(null, $customerPhone, $channel);
        if ($contact->isBlocked()) {
            return 'skipped';
        }

        $conversation = $this->findOrCreateConversation($contact, $channel);

        if ($isPlaceholder) {
            if ($existing) {
                // Ya se resolvió por un webhook de contenido posterior; nada que hacer.
                return 'skipped';
            }

            $this->createMessage([
                'tenant_id' => $tenantId,
                'conversation_id' => $conversation->id,
                'sender_type' => $isOutbound ? SenderType::USER : SenderType::CONTACT,
                'sender_id' => $isOutbound ? $channel->user_id : $contact->id,
                'content' => 'Multimedia no disponible',
                'message_type' => MessageType::Text,
                'direction' => $isOutbound ? MessageDirection::OUTBOUND : MessageDirection::INBOUND,
                'sent_from_native_app' => $isOutbound,
                'external_id' => $externalId,
                'delivered_at' => $this->parseWebhookTimestamp($historyMessage['timestamp'] ?? null),
            ], isHistory: true);

            return 'created';
        }

        $extracted = $this->extractMessageData($historyMessage);
        $status = strtoupper((string) ($historyMessage['history_context']['status'] ?? ''));

        $attributes = [
            'tenant_id' => $tenantId,
            'conversation_id' => $conversation->id,
            'sender_type' => $isOutbound ? SenderType::USER : SenderType::CONTACT,
            'sender_id' => $isOutbound ? $channel->user_id : $contact->id,
            'content' => $extracted['content'],
            'message_type' => $extracted['type'],
            'media_filename' => $extracted['filename'],
            'direction' => $isOutbound ? MessageDirection::OUTBOUND : MessageDirection::INBOUND,
            // El historial de coexistence es lo que el negocio escribió en la app.
            'sent_from_native_app' => $isOutbound,
            'external_id' => $externalId,
            'delivered_at' => $this->parseWebhookTimestamp($historyMessage['timestamp'] ?? null),
            'read_at' => $status === 'READ' ? $this->parseWebhookTimestamp($historyMessage['timestamp'] ?? null) : null,
        ];

        if ($existing) {
            // Resuelve un media_placeholder previo (mismo wamid) con el contenido
            // real que llega en un webhook history separado, dentro de las 2
            // semanas. external_id es unique global: nunca un create nuevo acá.
            $existing->update($attributes);

            return 'updated';
        }

        $this->createMessage($attributes, isHistory: true);

        return 'created';
    }

    /**
     * Reacciona a un mensaje desde el CRM. $emoji vacío o null quita la
     * reacción (contrato de Meta: mismo payload con emoji: ""). No crea un
     * Message: la reacción es un atributo de otro mensaje, no una entrada
     * nueva del timeline — por eso tampoco toca last_message_at/
     * last_message_content ni apaga ai_autoreply_enabled (una reacción no es
     * una respuesta ni un handoff).
     */
    public function sendReactionFromCRM(Message $message, ?string $emoji, User $user): ?MessageReaction
    {
        $conversation = $message->conversation;
        if (! $conversation) {
            throw new \InvalidArgumentException('El mensaje no tiene una conversación asociada.');
        }

        if ($conversation->channel?->type !== ChannelType::WHATSAPP) {
            throw new \InvalidArgumentException('Las reacciones sólo están disponibles en canales de WhatsApp.');
        }

        if (! $message->external_id) {
            throw new \InvalidArgumentException('Este mensaje todavía no se sincronizó con WhatsApp.');
        }

        if ($message->trashed()) {
            throw new \InvalidArgumentException('No se puede reaccionar a un mensaje eliminado.');
        }

        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        $emoji = trim((string) $emoji);

        $response = Http::withToken($businessToken)
            ->timeout(10)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => $recipientType,
                'to' => $to,
                'type' => 'reaction',
                'reaction' => [
                    'message_id' => $message->external_id,
                    'emoji' => $emoji,
                ],
            ]);

        if (! $response->successful()) {
            throw MetaApiException::fromGraphResponse(ChannelType::WHATSAPP, $response->json());
        }

        // Q1: el contacto sólo ve una reacción del negocio (un solo número de
        // WhatsApp), así que si otro usuario del CRM ya había reaccionado a
        // este mensaje, se reemplaza en vez de acumularse. Transacción: Meta
        // ya confirmó el envío, así que borrar la fila vieja y crear la nueva
        // deben ser atómicos — si el create fallara suelto, el mensaje
        // quedaría sin ninguna reacción local pese a que WhatsApp sí la tiene.
        $reaction = DB::transaction(function () use ($message, $conversation, $user, $emoji, $response) {
            MessageReaction::where([
                'message_id' => $message->id,
                'reactor_type' => SenderType::USER,
            ])->delete();

            if ($emoji === '') {
                return null;
            }

            return MessageReaction::create([
                'tenant_id' => $message->tenant_id,
                'message_id' => $message->id,
                'conversation_id' => $conversation->id,
                'reactor_type' => SenderType::USER,
                'reactor_id' => $user->id,
                'emoji' => $emoji,
                'external_id' => $response->json('messages.0.id'),
                'reacted_at' => now(),
            ]);
        });

        if ($emoji === '') {
            try {
                broadcast(MessageReactionUpdated::forMessage($message));
            } catch (\Exception $e) {
                Log::error('Error broadcasting reacción saliente removida: '.$e->getMessage());
            }

            return null;
        }

        try {
            broadcast(MessageReactionUpdated::forMessage($message));
        } catch (\Exception $e) {
            Log::error('Error broadcasting reacción saliente: '.$e->getMessage());
        }

        return $reaction;
    }

    public function sendTextMessageFromCRM(Conversation $conversation, string $content, User $user, ?Message $replyTo = null): Message
    {
        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        $response = Http::withToken($businessToken)
            ->timeout(10)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => $recipientType,
                'to' => $to,
                'type' => 'text',
                'text' => [
                    'body' => $content,
                ],
                ...$this->replyContext($replyTo),
            ]);

        if (! $response->successful()) {
            $this->throwIfWindowClosed($response);
            throw new \RuntimeException('Error enviando mensaje a WhatsApp: '.$response->body());
        }

        $externalId = $response->json('messages.0.id');

        $message = Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $user->id,
            'content' => $content,
            'direction' => MessageDirection::OUTBOUND,
            'message_type' => MessageType::Text,
            'external_id' => $externalId,
            'reply_to_message_id' => $replyTo?->id,
        ]);

        $conversation->update([
            'last_message_at' => $message->created_at,
            'last_message_content' => $content,
            // Handoff: si un humano responde, el bot se apaga en esta conversación.
            'ai_autoreply_enabled' => false,
        ]);
        app(AiTypingIndicatorService::class)->stop($conversation->id);

        try {
            $this->prepareForBroadcast($message);
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting outbound message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Envía un mensaje de texto generado por el sistema (auto-respuesta IA).
     * Igual que sendTextMessageFromCRM pero con sender_type SYSTEM y sin usuario,
     * y sin handoff (el bot no se apaga a sí mismo).
     */
    public function sendSystemTextMessageFromCRM(Conversation $conversation, string $content, ?TraceReference $aiTrace = null): Message
    {
        ['to' => $to, 'recipient_type' => $recipientType, 'business_phone_id' => $businessPhoneId, 'business_token' => $businessToken] =
            $this->resolveOutboundWhatsAppContext($conversation);

        // Timeout explícito: esta llamada corre en GenerateAiReplyJob (worker
        // de colas). Sin timeout, un Graph API colgado bloquearía al worker
        // indefinidamente y frenaría los jobs de auto-respuesta de otras
        // conversaciones/tenants. tries=1 en el job evita duplicar el envío.
        $response = Http::withToken($businessToken)
            ->timeout(10)
            ->post('https://graph.facebook.com/'.$this->graphVersion()."/{$businessPhoneId}/messages", [
                'messaging_product' => 'whatsapp',
                'recipient_type' => $recipientType,
                'to' => $to,
                'type' => 'text',
                'text' => [
                    'body' => $content,
                ],
            ]);

        if (! $response->successful()) {
            $this->throwIfWindowClosed($response);
            throw new \RuntimeException('Error enviando mensaje de IA a WhatsApp: '.$response->body());
        }

        $externalId = $response->json('messages.0.id');

        $message = Message::create([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::SYSTEM,
            'content' => $content,
            'direction' => MessageDirection::OUTBOUND,
            'message_type' => MessageType::Text,
            'external_id' => $externalId,
            'ai_trace_id' => $aiTrace?->traceId,
            'ai_observation_id' => $aiTrace?->observationId,
        ]);

        $conversation->update([
            'last_message_at' => $message->created_at,
            'last_message_content' => $content,
        ]);

        try {
            broadcast(new MessageSent($message));
            broadcast(new TenantMessageReceived($message, $conversation->tenant_id));
        } catch (\Exception $e) {
            Log::error('Error broadcasting AI outbound message: '.$e->getMessage());
        }

        return $message;
    }

    /**
     * Procesa la eliminación de un mensaje enviada desde el celular del contacto
     * ("delete for everyone"). Soft-elimina el mensaje en el CRM y notifica por SSE.
     */
    private function handleIncomingMessageDeleted(?string $externalId, int $tenantId): void
    {
        if (! $externalId) {
            return;
        }

        $message = Message::withTrashed()
            ->where('tenant_id', $tenantId)
            ->where('external_id', $externalId)
            ->first();

        if (! $message) {
            Log::info('handleIncomingMessageDeleted: mensaje no encontrado en CRM', [
                'external_id' => $externalId,
                'tenant_id' => $tenantId,
            ]);

            return;
        }

        // Idempotencia: si Meta reenvía el evento, no volvemos a borrar ni broadcastear.
        if ($message->trashed()) {
            return;
        }

        $conversation = $message->conversation;
        $conversationId = $message->conversation_id;
        $message->delete();

        $conversation?->syncLastMessageSummary();

        try {
            broadcast(new MessageDeleted($message, $conversationId));
            broadcast(new TenantMessageReceived($message, $tenantId));
        } catch (\Exception $e) {
            Log::error('Error broadcasting message deleted from webhook: '.$e->getMessage());
        }
    }

    /**
     * Procesa la edición de un mensaje enviada desde el celular del contacto.
     * Actualiza el contenido del mensaje original en el CRM y notifica por SSE.
     */
    private function handleIncomingMessageEdited(array $messageData, string $originalExternalId, int $tenantId): ?Message
    {
        $existingMessage = Message::where('tenant_id', $tenantId)
            ->where('external_id', $originalExternalId)
            ->first();

        if (! $existingMessage) {
            Log::info('handleIncomingMessageEdited: mensaje original no encontrado en CRM', [
                'original_external_id' => $originalExternalId,
                'tenant_id' => $tenantId,
            ]);

            return null;
        }

        $extracted = $this->extractMessageData($messageData);

        $existingMessage->update([
            'original_content' => $existingMessage->original_content ?? $existingMessage->content,
            'content' => $extracted['content'],
            'edited_at' => now(),
        ]);

        $freshMessage = $existingMessage->fresh();

        $freshMessage?->conversation?->syncLastMessageSummary();

        try {
            broadcast(new MessageEdited($freshMessage));
            broadcast(new TenantMessageReceived($freshMessage, $tenantId));
        } catch (\Exception $e) {
            Log::error('Error broadcasting message edited from webhook: '.$e->getMessage());
        }

        return $freshMessage;
    }

    /**
     * 131047 (re-engagement): Meta rechazó el texto libre porque pasaron más de
     * 24 h desde el último mensaje del contacto. Se tipa para que el usuario
     * reciba la instrucción de usar una plantilla en vez del body crudo.
     */
    public function throwIfWindowClosed(Response $response): void
    {
        if ((int) $response->json('error.code') === 131047) {
            throw MetaApiException::fromGraphResponse(ChannelType::WHATSAPP, $response->json());
        }
    }
}

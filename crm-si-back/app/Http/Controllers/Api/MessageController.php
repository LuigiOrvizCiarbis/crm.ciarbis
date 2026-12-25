<?php

namespace App\Http\Controllers\Api;

use App\Enums\ChannelType;
use App\Enums\MessageType;
use App\Events\MessageDeleted;
use App\Events\MessageEdited;
use App\Exceptions\MetaApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateMessageRequest;
use App\Http\Resources\ContactResource;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\MailMessageService;
use App\Services\Notifications\DomainNotifier;
use App\Services\OutboundMessageSender;
use App\Services\VoiceTranscoder;
use App\Services\WhatsAppMessageService;
use App\Support\OutboundDocument;
use App\Support\OutboundVideo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\JsonResponse;

class MessageController extends Controller
{
    /**
     * Mimes que aceptamos para el campo `audio` del envío general (regla de
     * validación de `store`). Laravel detecta el mime por CONTENIDO, no por lo
     * que declara el navegador, así que además de los formatos "de escritorio"
     * (mp3/ogg) sumamos lo que produce grabar/adjuntar audio desde mobile:
     * Chrome/Android graba webm/opus, Safari/iOS graba mp4 (que PHP suele
     * detectar como video/mp4 o audio/x-m4a), y las notas de voz de WhatsApp
     * reenviadas desde iOS llegan como audio/x-m4a.
     * `video/*` está acá porque son contenedores sólo-audio que PHP marca
     * como video; no habilita subir video real, sólo pasa la validación —
     * `WhatsAppMessageService` sigue tratándolo como audio.
     */
    public const ALLOWED_AUDIO_MIMES = [
        'audio/aac',
        'audio/mpeg',
        'audio/mp3',
        'audio/ogg',
        'audio/mp4',
        'audio/amr',
        'audio/3gpp',
        'audio/webm',
        'video/webm',
        'audio/x-m4a',
        'audio/wav',
        'audio/x-wav',
        'video/mp4',
    ];

    /**
     * Canales cuyo transporte soporta responder citando un mensaje
     * (WhatsApp `context`, Messenger/Instagram `reply_to`).
     */
    private const REPLYABLE_CHANNELS = [ChannelType::WHATSAPP, ChannelType::INSTAGRAM, ChannelType::FACEBOOK];

    public function __construct(
        private WhatsAppMessageService $messageService,
        private MailMessageService $mailService,
        private VoiceTranscoder $voiceTranscoder,
        private OutboundMessageSender $sender,
    ) {}

    public function index(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $messages = Message::query()
            ->with(['mailDetails', 'mailAttachments', 'interactions', 'reactions', 'linkPreview', 'replyTo'])
            ->withTrashed()
            ->where('conversation_id', $conversation->id)
            ->whereNull('mail_parent_message_id')
            ->orderBy('delivered_at')
            ->paginate((int) $request->query('per_page', 50));

        return response()->json([
            'data' => $messages->items(),
            'meta' => [
                'total' => $messages->total(),
                'current_page' => $messages->currentPage(),
                'last_page' => $messages->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'conversation_id' => 'required|exists:conversations,id',
            'content' => 'required_unless:type,image,audio,video,document,mail,contacts|nullable|string',
            'content_html' => 'nullable|string|max:200000',
            'type' => 'required|string|in:text,image,audio,video,document,mail,contacts',
            'contact_ids' => 'required_if:type,contacts|array|min:1|max:10',
            'contact_ids.*' => 'integer|distinct',
            'image' => 'required_if:type,image|image|max:10240',
            'audio' => 'required_if:type,audio|file|mimetypes:'.implode(',', self::ALLOWED_AUDIO_MIMES).'|max:16384',
            'document' => 'required_if:type,document|file|extensions:'.implode(',', array_keys(OutboundDocument::MIME_BY_EXTENSION)).'|max:'.OutboundDocument::MAX_KILOBYTES,
            'video' => 'required_if:type,video|file|mimetypes:'.implode(',', OutboundVideo::MIMES).'|max:'.OutboundVideo::MAX_KILOBYTES,
            'voice' => 'sometimes|boolean',
            'cc' => 'nullable|array|max:20',
            'cc.*' => 'required|email:rfc|max:255',
            'bcc' => 'nullable|array|max:20',
            'bcc.*' => 'required|email:rfc|max:255',
            'attachments' => 'nullable|array|max:10',
            'attachments.*' => 'file|max:10240',
            'reply_to_message_id' => 'nullable|integer',
        ], [
            'audio.mimetypes' => 'Este formato de audio no es compatible. Probá grabar de nuevo o adjuntar un MP3, OGG o M4A.',
            'document.extensions' => 'Formato no admitido. Adjuntá un CSV, Excel, PDF o PowerPoint.',
            'document.max' => 'El documento supera el máximo de '.(OutboundDocument::MAX_KILOBYTES / 1024).' MB.',
            'video.mimetypes' => 'Formato de video no admitido. Adjuntá un MP4, 3GP, MOV o WEBM.',
            'video.max' => 'El video supera el máximo de '.(OutboundVideo::MAX_KILOBYTES / 1024).' MB.',
        ]);

        $conversation = Conversation::query()
            ->with(['channel.whatsappConfig', 'channel.instagramConfig', 'channel.facebookConfig', 'channel.mailConfig', 'contact'])
            ->whereKey($data['conversation_id'])
            ->where('tenant_id', $request->user()->tenant_id)
            ->firstOrFail();

        $this->authorize('sendMessage', $conversation);

        $type = $data['type'] ?? 'text';
        $channelType = $conversation->channel?->type;

        try {
            $replyTo = isset($data['reply_to_message_id'])
                ? $this->resolveReplyTarget($conversation, $type, (int) $data['reply_to_message_id'])
                : null;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $voice = $request->boolean('voice');
        if ($voice && ($type !== 'audio' || $channelType !== ChannelType::WHATSAPP)) {
            return response()->json(['message' => 'voice sólo está disponible para audios de WhatsApp.'], 422);
        }

        // Meta no soporta mensajes de voz (grabaciones con transcripción/
        // waveform) en grupos, solo audio normal.
        if ($voice && $conversation->isGroup()) {
            return response()->json(['message' => 'Los mensajes de voz no están disponibles en grupos.'], 422);
        }

        $tenantId = $request->user()->tenant_id;

        // El servicio de transporte se elige por el tipo de canal. Las firmas de
        // los métodos send*FromCRM son idénticas entre los cuatro servicios.
        //
        // match exhaustivo con default explícito: un canal sin transporte de
        // envío (Telegram, Web, Manual) debe cortar acá con un 422 claro,
        // no caer silenciosamente a WhatsApp.
        if ($type === 'mail' && $channelType !== ChannelType::MAIL) {
            return response()->json(['message' => 'El formato email sólo está disponible en canales de correo.'], 422);
        }

        if ($type === 'contacts') {
            if ($channelType !== ChannelType::WHATSAPP) {
                return response()->json(['message' => 'Compartir contactos sólo está disponible en canales de WhatsApp.'], 422);
            }
            $contacts = Contact::query()
                ->visibleTo($request->user())
                ->whereIn('id', $data['contact_ids'] ?? [])
                ->get();
            if ($contacts->count() !== count($data['contact_ids'] ?? [])) {
                return response()->json(['message' => 'Uno o más contactos no están disponibles para compartir.'], 422);
            }
            try {
                $message = $this->messageService->sendContactsMessageFromCRM(
                    $conversation,
                    $this->messageService->buildContactCards($contacts),
                    $request->user(),
                );
            } catch (\InvalidArgumentException $e) {
                return response()->json(['message' => $e->getMessage()], 422);
            } catch (\RuntimeException $e) {
                Log::warning('Error enviando contactos por WhatsApp', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);

                return response()->json(['message' => 'No se pudieron enviar los contactos por WhatsApp.'], 422);
            }

            return response()->json(['data' => $message], 201);
        }

        if ($type === 'mail'
            && trim((string) ($data['content'] ?? '')) === ''
            && ! $request->hasFile('attachments')) {
            return response()->json(['message' => 'Escribí una respuesta o adjuntá un archivo.'], 422);
        }
        if (! $this->sender->supports($conversation)) {
            return response()->json([
                'message' => 'Este canal no admite el envío de mensajes desde el CRM.',
            ], 422);
        }

        // Instagram sólo acepta ciertos formatos de audio (aac/m4a/wav/mp4).
        // La validación general acepta formatos de WhatsApp (ogg/amr) que IG
        // rechaza; los cortamos acá con un mensaje claro antes de llamar a Meta.
        if ($type === 'audio'
            && $channelType === ChannelType::INSTAGRAM
            && $request->hasFile('audio')) {
            $mime = $request->file('audio')->getMimeType();
            $allowed = ['audio/aac', 'audio/mp4', 'audio/x-m4a', 'audio/wav', 'audio/x-wav'];
            if (! in_array($mime, $allowed, true)) {
                return response()->json([
                    'message' => 'Instagram no admite este formato de audio. Usá AAC, M4A o WAV.',
                ], 422);
            }
        }

        if ($type === 'document' && ($reason = OutboundDocument::rejectionFor($channelType, $request->file('document'))) !== null) {
            return response()->json(['message' => $reason], 422);
        }

        // Formato y peso de video que admite cada canal (WhatsApp 16 MB; Instagram/Messenger 25 MB).
        if ($type === 'video' && $request->hasFile('video')
            && ($reason = OutboundVideo::rejectionFor($channelType, $request->file('video')->getMimeType(), $request->file('video')->getSize())) !== null) {
            return response()->json(['message' => $reason], 422);
        }

        try {
            if ($type === 'mail' && $channelType === ChannelType::MAIL) {
                $attachments = [];
                foreach ($request->file('attachments', []) as $file) {
                    $path = $file->store("messages/{$tenantId}", 'public');
                    $mime = $file->getMimeType() ?: 'application/octet-stream';
                    $attachments[] = [
                        'path' => Storage::disk('public')->path($path),
                        'url' => '/storage/'.$path,
                        'name' => $file->getClientOriginalName(),
                        'mime' => $mime,
                        'type' => match (true) {
                            str_starts_with($mime, 'image/') => MessageType::Image,
                            str_starts_with($mime, 'audio/') => MessageType::Audio,
                            str_starts_with($mime, 'video/') => MessageType::Video,
                            default => MessageType::Document,
                        },
                    ];
                }

                $message = $this->mailService->sendRichTextMessageFromCRM(
                    $conversation,
                    trim((string) ($data['content'] ?? '')),
                    $request->user(),
                    $data['content_html'] ?? null,
                    array_values(array_unique($data['cc'] ?? [])),
                    array_values(array_unique($data['bcc'] ?? [])),
                    $attachments,
                );
            } elseif ($type === 'image' && $request->hasFile('image')) {
                $file = $request->file('image');
                $path = $file->store("messages/{$tenantId}", 'public');

                $message = $this->sender->send(
                    $conversation, $request->user(), 'image', $data['content'] ?? null, $path, $file->getMimeType(),
                    allowHumanAgentTag: true,
                    replyTo: $replyTo,
                );
            } elseif ($type === 'video' && $request->hasFile('video')) {
                [$path, $mime] = OutboundVideo::store($request->file('video'), $tenantId);

                $message = $this->sender->send(
                    $conversation, $request->user(), 'video', $data['content'] ?? null, $path, $mime,
                    allowHumanAgentTag: true,
                    replyTo: $replyTo,
                );
            } elseif ($type === 'document' && $request->hasFile('document')) {
                [$path, $mime] = OutboundDocument::store($request->file('document'), $tenantId);

                $message = $this->sender->send(
                    $conversation, $request->user(), 'document', $data['content'] ?? null, $path, $mime,
                    allowHumanAgentTag: true,
                    replyTo: $replyTo,
                );
            } elseif ($type === 'audio' && $request->hasFile('audio')) {
                $file = $request->file('audio');
                $voicePath = null;
                try {
                    if ($voice) {
                        $voicePath = $this->voiceTranscoder->transcode($file->getRealPath());
                        $path = "messages/{$tenantId}/".uniqid('voice_', true).'.ogg';
                        Storage::disk('public')->put($path, file_get_contents($voicePath));
                    } else {
                        $path = $file->store("messages/{$tenantId}", 'public');
                    }

                    $message = $this->sender->send(
                        $conversation, $request->user(), 'audio', null, $path,
                        $voice ? 'audio/ogg' : ($file->getMimeType() ?: 'audio/mpeg'), $voice,
                        allowHumanAgentTag: true,
                        replyTo: $replyTo,
                    );
                } finally {
                    if ($voicePath !== null && is_file($voicePath)) {
                        unlink($voicePath);
                    }
                }
            } else {
                $message = $this->sender->send(
                    $conversation, $request->user(), 'text', $data['content'],
                    allowHumanAgentTag: true,
                    replyTo: $replyTo,
                );
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (MetaApiException $e) {
            if ($e->reason === MetaApiException::REASON_TOKEN_INVALID && $conversation->channel) {
                app(DomainNotifier::class)->channelTokenInvalid($conversation->channel);
            }

            Log::warning('Error de Meta API al enviar mensaje', [
                'conversation_id' => $conversation->id,
                'tenant_id' => $request->user()->tenant_id,
                'channel_type' => $e->channelType->name,
                'reason' => $e->reason,
                'code' => $e->metaCode,
                'subcode' => $e->metaSubcode,
            ]);

            return response()->json(['message' => $e->userMessage()], 422);
        } catch (\RuntimeException $e) {
            // El mensaje de la excepción incluye el body crudo de Meta; detectamos
            // el code 190 (token expirado/revocado) para dar una instrucción accionable
            // al usuario en lugar de un genérico.
            $tokenExpired = str_contains($e->getMessage(), '"code":190')
                || str_contains($e->getMessage(), 'OAuthException');

            $logContext = [
                'conversation_id' => $conversation->id,
                'tenant_id' => $request->user()->tenant_id,
                'user_id' => $request->user()->id,
                'type' => $type,
                'token_expired' => $tokenExpired,
                'error' => $e->getMessage(),
            ];

            if ($tokenExpired) {
                Log::warning('Token de WhatsApp expirado o revocado al enviar mensaje', $logContext);
            } else {
                Log::error('No se pudo enviar el mensaje por WhatsApp', $logContext);
            }

            $errorMessage = $tokenExpired
                ? 'La conexión de WhatsApp expiró. Reconectá el canal desde Configuración para volver a enviar mensajes.'
                : 'No se pudo enviar el mensaje a WhatsApp. Verifica la configuración del canal e inténtalo de nuevo.';

            // 422: es un problema de configuración del canal (dependencia upstream),
            // no una caída de gateway. Así el front muestra el mensaje al usuario.
            return response()->json(['message' => $errorMessage], 422);
        }

        return response()->json(['data' => $message], 201);
    }

    public function saveSharedContact(Request $request, Message $message, int $index): JsonResponse
    {
        $this->authorize('view', $message);
        $cards = is_array($message->contacts) ? $message->contacts : [];
        $card = $cards[$index] ?? null;
        $messageType = $message->message_type instanceof MessageType
            ? $message->message_type->value
            : (string) $message->message_type;
        if ($messageType !== MessageType::Contacts->value || ! is_array($card)) {
            Log::warning('Tarjeta de contacto de WhatsApp no encontrada', [
                'message_id' => $message->id,
                'tenant_id' => $message->tenant_id,
                'index' => $index,
                'message_type' => $messageType,
                'contacts_count' => count($cards),
            ]);

            return response()->json(['message' => 'La tarjeta de contacto no existe.'], 404);
        }

        $validated = $request->validate(['contact_id' => ['nullable', 'integer']]);
        $user = $request->user();
        $contact = null;
        if (! empty($validated['contact_id'])) {
            $contact = Contact::query()->whereKey($validated['contact_id'])->where('tenant_id', $user->tenant_id)->firstOrFail();
            $this->authorize('update', $contact);
        } else {
            if (! $user->can('contacts.create')) {
                return response()->json(['message' => 'Tu usuario no tiene permiso para crear contactos. Pedí habilitar contacts.create en el tenant.'], 403);
            }
        }

        $rawPhone = $card['phones'][0]['phone'] ?? null;
        $phone = $rawPhone;
        // WhatsApp puede enviar el teléfono con prefijo, espacios y guiones
        // (por ejemplo, "+54 9 2236 18-4933"). Los contactos del CRM se
        // almacenan en formato internacional compacto para mantenerlos
        // consistentes con el resto de la agenda.
        if (is_string($phone)) {
            $phone = preg_replace('/\D+/', '', $phone) ?: null;
        }
        $email = $card['emails'][0]['email'] ?? null;
        $attributes = array_filter([
            'name' => $card['name']['formatted_name'] ?? 'Sin nombre',
            'phone' => $phone,
            'email' => $email,
        ], static fn ($value) => $value !== null && $value !== '');

        try {
            $updatingSelectedContact = $contact !== null;

            if (! $contact && ($phone || $email)) {
                $phoneCandidates = array_values(array_unique(array_filter([
                    is_string($rawPhone) ? $rawPhone : null,
                    $phone,
                ])));

                $contact = Contact::query()
                    ->where('tenant_id', $user->tenant_id)
                    ->where(function ($query) use ($phoneCandidates, $email) {
                        if ($phoneCandidates !== []) {
                            $query->whereIn('phone', $phoneCandidates);
                        }
                        if ($email) {
                            $method = $phoneCandidates === [] ? 'where' : 'orWhere';
                            $query->{$method}('email', $email);
                        }
                    })
                    ->first();
            }

            if ($updatingSelectedContact && $contact) {
                $contact->update($attributes);
            } elseif (! $contact) {
                $contact = Contact::create([
                    'tenant_id' => $user->tenant_id,
                    'branch_id' => $message->conversation?->branch_id,
                    'source' => 'whatsapp',
                    ...$attributes,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('No se pudo guardar tarjeta de contacto de WhatsApp', [
                'tenant_id' => $user->tenant_id,
                'message_id' => $message->id,
                'index' => $index,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => 'No se pudo guardar el contacto recibido. Verificá los permisos y los datos del contacto.'], 422);
        }

        return response()->json(['data' => new ContactResource($contact->refresh())]);
    }

    public function update(UpdateMessageRequest $request, Message $message): JsonResponse
    {
        $this->authorize('update', $message);

        if ($message->original_content === null) {
            $message->original_content = $message->content;
        }

        $message->update([
            'content' => $request->validated('content'),
            'edited_at' => now(),
            'original_content' => $message->original_content,
        ]);
        $message->translations()->delete();

        try {
            broadcast(new MessageEdited($message->fresh()));
        } catch (\Exception $e) {
            Log::error('Error broadcasting message edited: '.$e->getMessage());
        }

        return response()->json(['data' => $message->fresh()]);
    }

    public function destroy(Request $request, Message $message): JsonResponse
    {
        $this->authorize('delete', $message);

        $conversationId = $message->conversation_id;
        $message->translations()->delete();
        $message->delete();

        try {
            broadcast(new MessageDeleted($message, $conversationId));
        } catch (\Exception $e) {
            Log::error('Error broadcasting message deleted: '.$e->getMessage());
        }

        return response()->json(['message' => 'Mensaje eliminado']);
    }

    /**
     * Valida el mensaje citado: sólo envíos en vivo de texto/imagen/audio/documento por
     * canales que soportan citas, sobre un mensaje vigente de la misma
     * conversación (y por ende del mismo tenant) que ya tenga id en el canal.
     *
     * @throws \InvalidArgumentException
     */
    private function resolveReplyTarget(Conversation $conversation, string $type, int $messageId): Message
    {
        if (! in_array($type, ['text', 'image', 'audio', 'document'], true)
            || ! in_array($conversation->channel?->type, self::REPLYABLE_CHANNELS, true)) {
            throw new \InvalidArgumentException('Responder a un mensaje no está disponible para este tipo de envío.');
        }

        $target = $conversation->messages()->withoutTrashed()->whereKey($messageId)->first();
        if ($target === null) {
            throw new \InvalidArgumentException('El mensaje al que querés responder ya no está disponible.');
        }

        if (empty($target->external_id)) {
            throw new \InvalidArgumentException('Este mensaje todavía no se sincronizó con el canal y no se puede responder.');
        }

        return $target;
    }
}

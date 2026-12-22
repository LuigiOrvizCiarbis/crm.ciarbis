<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\MessageType;
use App\Exceptions\MetaApiException;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Support\OutboundDocument;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Chats › Reenviar: manda una copia de un mensaje (texto, imagen, documento,
 * audio o contactos) a otros chats. Cada destino usa el transporte y las reglas
 * de su canal, igual que un envío a mano: ventana de 24 h de WhatsApp, tag
 * HUMAN_AGENT de Instagram/Messenger, formatos de documento y audio admitidos.
 * Un destino que no se puede no frena a los demás: vuelve con el motivo.
 */
class MessageForwarder
{
    /** Tope de destinos por reenvío (como WhatsApp: hasta 5 chats; acá un poco más). */
    public const MAX_TARGETS = 20;

    private const FORWARDABLE_TYPES = [MessageType::Text, MessageType::Image, MessageType::Document, MessageType::Audio, MessageType::Contacts];

    private const INSTAGRAM_AUDIO_MIMES = ['audio/aac', 'audio/mp4', 'audio/x-m4a', 'audio/wav', 'audio/x-wav'];

    public function __construct(
        private OutboundMessageSender $sender,
        private MessagingWindowService $messagingWindow,
        private WhatsAppMessageService $whatsAppService,
    ) {}

    /** Motivo por el que el mensaje no se puede reenviar a ningún lado; null si se puede. */
    public function sourceProblem(Message $source): ?string
    {
        if ($source->deleted_at !== null) {
            return 'El mensaje fue eliminado.';
        }
        if ($source->mail_parent_message_id !== null) {
            return 'Los adjuntos de un mail se reenvían desde el mail completo.';
        }
        if (! in_array($source->message_type, self::FORWARDABLE_TYPES, true)) {
            return match ($source->message_type) {
                MessageType::Video => 'Todavía no se pueden reenviar videos.',
                MessageType::Sticker => 'Los stickers no se pueden reenviar.',
                default => 'Este tipo de mensaje no se puede reenviar.',
            };
        }
        if ($this->isMedia($source) && $this->sourcePath($source) === null) {
            return 'El archivo original ya no está disponible.';
        }
        if ($source->message_type === MessageType::Text && trim((string) $source->content) === '') {
            return 'El mensaje no tiene texto para reenviar.';
        }

        return null;
    }

    /**
     * Motivo por el que no se puede reenviar a este chat; null si se puede.
     * No llama a Meta: sólo las reglas que se conocen antes de enviar.
     */
    public function targetProblem(Message $source, Conversation $target, User $user): ?string
    {
        if (! Gate::forUser($user)->allows('sendMessage', $target)) {
            return 'No tenés permiso para escribir en este chat.';
        }
        if ($target->contact?->blocked_at !== null) {
            return 'El contacto está bloqueado.';
        }
        if (! $this->sender->supports($target)) {
            return 'Este canal no admite el envío de mensajes desde el CRM.';
        }

        $channelType = $target->channel?->type;
        if ($source->message_type === MessageType::Contacts && ($channelType !== ChannelType::WHATSAPP || $target->isGroup())) {
            return 'Los contactos sólo se pueden reenviar a chats individuales de WhatsApp.';
        }
        if ($source->message_type === MessageType::Document && $channelType !== ChannelType::MAIL
            && ! in_array($this->extension($source), OutboundDocument::extensionsFor($channelType), true)) {
            return $channelType === ChannelType::INSTAGRAM
                ? 'Instagram sólo admite documentos PDF.'
                : 'Este canal no admite este tipo de documento.';
        }
        if ($source->message_type === MessageType::Audio && $channelType === ChannelType::INSTAGRAM
            && ! in_array($source->media_mime_type, self::INSTAGRAM_AUDIO_MIMES, true)) {
            return 'Instagram no admite este formato de audio.';
        }

        try {
            $this->messagingWindow->tagForHumanSend($target);
        } catch (MetaApiException $e) {
            return $e->userMessage();
        }

        return null;
    }

    /**
     * Reenvía a cada destino. Devuelve, por chat, el mensaje creado o el motivo del rechazo.
     *
     * @param  iterable<Conversation>  $targets
     * @return list<array{conversation_id: int, ok: bool, message?: Message, error?: string}>
     */
    public function forward(Message $source, iterable $targets, User $user): array
    {
        $results = [];
        foreach ($targets as $target) {
            $problem = $this->sourceProblem($source) ?? $this->targetProblem($source, $target, $user);
            if ($problem !== null) {
                $results[] = ['conversation_id' => $target->id, 'ok' => false, 'error' => $problem];

                continue;
            }

            try {
                $message = $this->sendCopy($source, $target, $user);
                // Update directo: el modelo devuelto trae atributos armados para el broadcast (p. ej. sender) que no son columnas.
                Message::query()->whereKey($message->id)->update(['forwarded_from_message_id' => $source->id]);
                $message->setAttribute('forwarded_from_message_id', $source->id);
                $results[] = ['conversation_id' => $target->id, 'ok' => true, 'message' => $message];
            } catch (MetaApiException $e) {
                $results[] = ['conversation_id' => $target->id, 'ok' => false, 'error' => $e->userMessage()];
            } catch (\InvalidArgumentException $e) {
                $results[] = ['conversation_id' => $target->id, 'ok' => false, 'error' => $e->getMessage()];
            } catch (\RuntimeException $e) {
                Log::warning('No se pudo reenviar un mensaje', [
                    'message_id' => $source->id,
                    'conversation_id' => $target->id,
                    'error' => $e->getMessage(),
                ]);
                $results[] = ['conversation_id' => $target->id, 'ok' => false, 'error' => 'El canal rechazó el envío. Probá de nuevo o revisá la conexión del canal.'];
            }
        }

        return $results;
    }

    private function sendCopy(Message $source, Conversation $target, User $user): Message
    {
        if ($source->message_type === MessageType::Contacts) {
            return $this->whatsAppService->sendContactsMessageFromCRM($target, (array) $source->contacts, $user);
        }

        if ($source->message_type === MessageType::Text) {
            return $this->sender->send($target, $user, 'text', (string) $source->content, allowHumanAgentTag: true);
        }

        // Copia propia del archivo: borrar el original no deja al reenviado sin adjunto.
        $path = $this->copyMedia($source, (int) $target->tenant_id);
        $caption = trim((string) $source->content) !== '' && $source->message_type !== MessageType::Audio
            ? $this->captionOf($source)
            : null;

        return $this->sender->send(
            $target, $user, $source->message_type->value, $caption, $path,
            $source->media_mime_type ?: 'application/octet-stream',
            allowHumanAgentTag: true,
        );
    }

    /** El content de un adjunto sin texto propio suele ser el nombre del archivo: no se repite como pie. */
    private function captionOf(Message $source): ?string
    {
        $content = trim((string) $source->content);

        return $content === $source->media_filename ? null : $content;
    }

    private function copyMedia(Message $source, int $tenantId): string
    {
        $disk = Storage::disk('public');
        $from = $this->sourcePath($source) ?? throw new \InvalidArgumentException('El archivo original ya no está disponible.');
        $name = $source->media_filename ?: basename($from);
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', $name)) ?: basename($from);
        $to = "messages/{$tenantId}/".Str::uuid().'/'.$name;

        if (! $disk->copy($from, $to)) {
            throw new \InvalidArgumentException('No se pudo copiar el archivo para reenviarlo.');
        }

        return $to;
    }

    private function isMedia(Message $source): bool
    {
        return in_array($source->message_type, [MessageType::Image, MessageType::Document, MessageType::Audio], true);
    }

    /** Ruta en el disco `public` del adjunto, si existe. */
    private function sourcePath(Message $source): ?string
    {
        $url = (string) $source->media_url;
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            $url = (string) parse_url($url, PHP_URL_PATH);
        }
        if (! str_starts_with($url, '/storage/')) {
            return null;
        }
        $path = substr($url, strlen('/storage/'));

        return Storage::disk('public')->exists($path) ? $path : null;
    }

    private function extension(Message $source): string
    {
        $name = $source->media_filename ?: (string) $source->media_url;
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($extension !== '') {
            return $extension;
        }

        return (string) array_search($source->media_mime_type, OutboundDocument::MIME_BY_EXTENSION, true);
    }
}

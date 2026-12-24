<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\MessageType;
use App\Exceptions\ContactBlockedException;
use App\Exceptions\MetaApiException;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Support\OutboundDocument;
use App\Support\OutboundVideo;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Chats › Reenviar: manda una copia de un mensaje (texto, imagen, video, documento,
 * audio o contactos) a otros chats. Cada destino usa el transporte y las reglas
 * de su canal, igual que un envío a mano: tag HUMAN_AGENT de Instagram/Messenger,
 * formatos y pesos de documento, audio y video admitidos.
 * Los chats de WhatsApp fuera de las 24 h reciben el saludo de OutsideWindowService y la
 * copia queda en cola hasta que respondan; si el número no tiene saludo aprobado, reciben
 * la plantilla aprobada que eligió el usuario (con sus variables).
 * Un destino que no se puede no frena a los demás: vuelve con el motivo.
 */
class MessageForwarder
{
    /** Tope de destinos por reenvío (como WhatsApp: hasta 5 chats; acá un poco más). */
    public const MAX_TARGETS = 20;

    private const FORWARDABLE_TYPES = [MessageType::Text, MessageType::Image, MessageType::Video, MessageType::Document, MessageType::Audio, MessageType::Contacts];

    private const MEDIA_TYPES = [MessageType::Image, MessageType::Video, MessageType::Document, MessageType::Audio];

    private const INSTAGRAM_AUDIO_MIMES = ['audio/aac', 'audio/mp4', 'audio/x-m4a', 'audio/wav', 'audio/x-wav'];

    public const NEEDS_TEMPLATE = 'Está fuera de las 24 h de WhatsApp: elegí una plantilla para este chat.';

    public function __construct(
        private OutboundMessageSender $sender,
        private MessagingWindowService $messagingWindow,
        private WhatsAppMessageService $whatsAppService,
        private WhatsAppTemplateService $templateService,
        private OutsideWindowService $outsideWindow,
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
     * Cómo se puede reenviar a este chat. No llama a Meta: sólo las reglas que se conocen
     * antes de enviar.
     *
     * - problem: motivo por el que no se puede (null si se puede).
     * - needs_template: chat individual de WhatsApp fuera de las 24 h: el mensaje no puede
     *   salir, pero sí una plantilla aprobada que elige el usuario.
     * - outside_window: el chat está fuera de su ventana de mensajería (con o sin plantilla
     *   posible); el selector lo muestra en la sección de abajo.
     *
     * - queued: chat individual de WhatsApp fuera de las 24 h con saludo aprobado: sale el
     *   saludo y el mensaje queda en cola hasta que el cliente responda (OutsideWindowService).
     *
     * @return array{problem: ?string, needs_template: bool, outside_window: bool, queued: bool}
     */
    public function targetStatus(Message $source, Conversation $target, User $user): array
    {
        $fail = fn (string $problem, bool $outside = false) => ['problem' => $problem, 'needs_template' => false, 'outside_window' => $outside, 'queued' => false];

        if (! Gate::forUser($user)->allows('sendMessage', $target)) {
            return $fail('No tenés permiso para escribir en este chat.');
        }
        if ($target->contact?->blocked_at !== null) {
            return $fail('El contacto está bloqueado.');
        }
        if (! $this->sender->supports($target)) {
            return $fail('Este canal no admite el envío de mensajes desde el CRM.');
        }

        try {
            $this->messagingWindow->tagForHumanSend($target);
        } catch (MetaApiException $e) {
            // Instagram/Messenger no tienen plantillas, y a un grupo de WhatsApp no se le manda una.
            if ($target->channel?->type !== ChannelType::WHATSAPP || $target->isGroup()) {
                return $fail($e->userMessage(), true);
            }
            // El mismo saludo y la misma cola que el composer (los contactos no se encolan).
            if ($source->message_type !== MessageType::Contacts && $this->outsideWindow->canQueue($target)) {
                $problem = $this->formatProblem($source, $target);

                return ['problem' => $problem, 'needs_template' => false, 'outside_window' => true, 'queued' => $problem === null];
            }
            if (! Gate::forUser($user)->allows('send', WhatsAppTemplate::class)) {
                return $fail('Está fuera de las 24 h y no tenés permiso para enviar plantillas.', true);
            }

            return ['problem' => null, 'needs_template' => true, 'outside_window' => true, 'queued' => false];
        }

        return ['problem' => $this->formatProblem($source, $target), 'needs_template' => false, 'outside_window' => false, 'queued' => false];
    }

    /** Motivo por el que no se puede reenviar a este chat tal cual (sin plantilla); null si se puede. */
    public function targetProblem(Message $source, Conversation $target, User $user): ?string
    {
        $status = $this->targetStatus($source, $target, $user);

        return $status['needs_template'] ? self::NEEDS_TEMPLATE : $status['problem'];
    }

    /** Formatos que admite el canal del chat para el tipo de mensaje. */
    private function formatProblem(Message $source, Conversation $target): ?string
    {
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
        if ($source->message_type === MessageType::Video) {
            return OutboundVideo::rejectionFor($channelType, $source->media_mime_type, $this->sourceBytes($source));
        }

        return null;
    }

    /**
     * Reenvía a cada destino. Devuelve, por chat, el mensaje creado o el motivo del rechazo.
     *
     * Los chats de WhatsApp fuera de las 24 h reciben la plantilla elegida para su canal
     * ($templates por channel_id); sin plantilla elegida vuelven con el motivo.
     *
     * @param  iterable<Conversation>  $targets
     * @param  array<int, array{template: WhatsAppTemplate, components: array<int, mixed>}>  $templates
     * @return list<array{conversation_id: int, ok: bool, via?: string, message?: Message, error?: string}>
     */
    public function forward(Message $source, iterable $targets, User $user, array $templates = []): array
    {
        $results = [];
        foreach ($targets as $target) {
            $status = ($sourceProblem = $this->sourceProblem($source)) !== null
                ? ['problem' => $sourceProblem, 'needs_template' => false, 'outside_window' => false, 'queued' => false]
                : $this->targetStatus($source, $target, $user);
            if ($status['problem'] !== null) {
                $results[] = ['conversation_id' => $target->id, 'ok' => false, 'error' => $status['problem']];

                continue;
            }

            if ($status['queued']) {
                $results[] = $this->queueCopy($source, $target, $user);

                continue;
            }

            if ($status['needs_template']) {
                $results[] = $this->sendTemplate($target, $templates[(int) $target->channel_id] ?? null, $user);

                continue;
            }

            try {
                $message = $this->sendCopy($source, $target, $user);
                // Update directo: el modelo devuelto trae atributos armados para el broadcast (p. ej. sender) que no son columnas.
                Message::query()->whereKey($message->id)->update(['forwarded_from_message_id' => $source->id]);
                $message->setAttribute('forwarded_from_message_id', $source->id);
                $results[] = ['conversation_id' => $target->id, 'ok' => true, 'via' => 'forward', 'message' => $message];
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

    /**
     * Plantilla para un chat de WhatsApp fuera de las 24 h. Las variables con datos del
     * contacto ({{nombre}}, teléfono) se resuelven por chat en WhatsAppTemplateService.
     *
     * @param  array{template: WhatsAppTemplate, components: array<int, mixed>}|null  $choice
     * @return array{conversation_id: int, ok: bool, via?: string, message?: Message, error?: string}
     */
    private function sendTemplate(Conversation $target, ?array $choice, User $user): array
    {
        if ($choice === null) {
            return ['conversation_id' => $target->id, 'ok' => false, 'error' => self::NEEDS_TEMPLATE];
        }

        try {
            $message = $this->templateService->sendTemplateMessage($target, $choice['template'], $choice['components'], $user);

            return ['conversation_id' => $target->id, 'ok' => true, 'via' => 'template', 'message' => $message];
        } catch (ContactBlockedException) {
            return ['conversation_id' => $target->id, 'ok' => false, 'error' => 'El contacto está bloqueado.'];
        } catch (\InvalidArgumentException $e) {
            return ['conversation_id' => $target->id, 'ok' => false, 'error' => $e->getMessage()];
        } catch (\RuntimeException $e) {
            Log::warning('No se pudo enviar la plantilla al reenviar', [
                'conversation_id' => $target->id,
                'template_id' => $choice['template']->id,
                'error' => $e->getMessage(),
            ]);

            return ['conversation_id' => $target->id, 'ok' => false, 'error' => 'WhatsApp rechazó la plantilla. Revisá que esté aprobada y sus variables.'];
        }
    }

    /**
     * Fuera de las 24 h con saludo aprobado: sale el saludo (si no salió ya) y la copia
     * queda "pendiente, sale cuando responda".
     *
     * @return array{conversation_id: int, ok: bool, scheduled_message?: \App\Models\ScheduledMessage, error?: string}
     */
    private function queueCopy(Message $source, Conversation $target, User $user): array
    {
        $path = null;
        try {
            $path = $this->isMedia($source) ? $this->copyMedia($source, (int) $target->tenant_id) : null;
            $caption = $source->message_type === MessageType::Text
                ? (string) $source->content
                : ($source->message_type !== MessageType::Audio ? $this->captionOf($source) : null);
            $result = $this->outsideWindow->queueStored(
                $target, $user, $source->message_type->value, $caption, $path,
                $path !== null ? ($source->media_mime_type ?: 'application/octet-stream') : null,
            );

            return ['conversation_id' => $target->id, 'ok' => true, 'scheduled_message' => $result['scheduled']];
        } catch (ContactBlockedException) {
            $error = 'El contacto está bloqueado.';
        } catch (\InvalidArgumentException $e) {
            $error = $e->getMessage();
        }

        if ($path !== null) {
            Storage::disk('public')->delete($path);
        }

        return ['conversation_id' => $target->id, 'ok' => false, 'error' => $error];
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
        return in_array($source->message_type, self::MEDIA_TYPES, true);
    }

    private function sourceBytes(Message $source): ?int
    {
        $path = $this->sourcePath($source);

        return $path === null ? null : Storage::disk('public')->size($path);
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

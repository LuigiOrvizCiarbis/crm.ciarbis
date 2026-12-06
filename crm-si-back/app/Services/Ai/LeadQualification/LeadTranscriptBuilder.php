<?php

namespace App\Services\Ai\LeadQualification;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Conversación del contacto en todos sus canales, mezclada por fecha y
 * convertida a texto. Corre en un job sin usuario: filtra por tenant a mano.
 */
class LeadTranscriptBuilder
{
    private const CHANNEL_NAMES = [
        ChannelType::WHATSAPP->value => 'WhatsApp',
        ChannelType::INSTAGRAM->value => 'Instagram',
        ChannelType::FACEBOOK->value => 'Messenger',
        ChannelType::MAIL->value => 'Mail',
    ];

    /**
     * Cuándo se mandó de verdad: el historial importado tiene created_at de la
     * importación y delivered_at de la fecha original. En un mensaje en vivo
     * delivered_at es posterior (la entrega), así que gana created_at.
     */
    private const SENT_AT_SQL = 'CASE WHEN delivered_at IS NOT NULL AND delivered_at < created_at THEN delivered_at ELSE created_at END';

    /** @return list<TranscriptLine> */
    public function build(Contact $contact): array
    {
        $since = now()->subDays((int) config('services.ai.qualifier.max_days', 30));

        $messages = Message::query()
            ->with('conversation.channel:id,type')
            ->whereIn('conversation_id', self::conversationIds($contact))
            ->whereIn('message_type', MessageType::readByAi())
            ->whereRaw(self::SENT_AT_SQL.' >= ?', [$since])
            ->orderByRaw(self::SENT_AT_SQL.' DESC')
            ->orderByDesc('id')
            ->limit((int) config('services.ai.qualifier.max_messages', 60))
            ->get()
            ->reverse();

        $lines = [];
        foreach ($messages as $message) {
            $text = $this->text($message);
            if ($text === '') {
                continue;
            }

            $sentAt = $message->delivered_at !== null && $message->delivered_at->lt($message->created_at)
                ? $message->delivered_at
                : $message->created_at;

            $lines[] = new TranscriptLine(
                CarbonImmutable::instance($sentAt),
                $this->channelName($message),
                $this->author($message),
                $text,
            );
        }

        return $lines;
    }

    /** Conversaciones individuales del contacto: los grupos no califican a una persona. */
    public static function conversationIds(Contact $contact): Builder
    {
        return Conversation::withoutGlobalScopes()
            ->where('tenant_id', $contact->tenant_id)
            ->where('contact_id', $contact->id)
            ->where(fn ($query) => $query->whereNull('kind')->orWhere('kind', '!=', 'group'))
            ->select('id');
    }

    private function author(Message $message): string
    {
        if ($message->direction === MessageDirection::INBOUND) {
            return TranscriptLine::AUTHOR_CONTACT;
        }

        return $message->sender_type === SenderType::USER ? TranscriptLine::AUTHOR_SELLER : TranscriptLine::AUTHOR_BOT;
    }

    private function channelName(Message $message): string
    {
        $type = $message->conversation?->channel?->type;

        return $type instanceof ChannelType ? (self::CHANNEL_NAMES[$type->value] ?? ucfirst(strtolower($type->name))) : 'Chat';
    }

    private function text(Message $message): string
    {
        $caption = trim((string) $message->content);
        $notice = match ($message->message_type) {
            MessageType::Audio => $this->audioNotice($message),
            MessageType::Image => '[imagen]',
            MessageType::Video => '[video]',
            MessageType::Document => '[archivo: '.(trim((string) $message->media_filename) ?: 'sin nombre').']',
            MessageType::Contacts => '[compartió un contacto]',
            default => null,
        };

        // El audio ya trae lo dicho en el aviso; su content es la URL o vacío.
        if ($message->message_type === MessageType::Audio) {
            return $notice;
        }

        return trim(($notice ?? '').($notice !== null && $caption !== '' ? ' ' : '').$caption);
    }

    private function audioNotice(Message $message): string
    {
        $transcript = trim((string) $message->transcript);

        return $transcript === '' ? '[audio sin transcribir]' : '[audio] '.$transcript;
    }
}

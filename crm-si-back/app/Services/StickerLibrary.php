<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\MessageType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Sticker;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

/**
 * Biblioteca de stickers del workspace. Los stickers que llegan o se mandan
 * quedan guardados (sin duplicados, por hash) y se pueden renombrar para
 * encontrarlos buscando. Solo WhatsApp admite mandar stickers: webp, hasta
 * 100 KB estáticos y 500 KB animados (Meta), 512×512.
 */
class StickerLibrary
{
    public const MAX_BYTES = 512000;

    public const MIME = 'image/webp';

    /** Canales donde se ofrece mandar stickers. */
    public static function channelSupports(?ChannelType $type): bool
    {
        return $type === ChannelType::WHATSAPP;
    }

    /**
     * Guarda el sticker de un mensaje (entrante o saliente). Nunca rompe el
     * flujo del mensaje: si algo falla, se registra y sigue.
     */
    public function rememberFromMessage(Message $message): ?Sticker
    {
        if ($message->message_type !== MessageType::Sticker) {
            return null;
        }

        $url = (string) $message->media_url;
        if (! str_starts_with($url, '/storage/')) {
            return null;
        }

        try {
            $path = substr($url, strlen('/storage/'));
            $disk = Storage::disk('public');
            if (! $disk->exists($path)) {
                return null;
            }
            $bytes = (string) $disk->get($path);
            if (! self::isWebp($bytes) || strlen($bytes) > self::MAX_BYTES) {
                return null;
            }

            return $this->store($message->tenant_id, $bytes, $message->direction?->value === 'outbound' ? Sticker::SOURCE_SENT : Sticker::SOURCE_RECEIVED);
        } catch (\Throwable $e) {
            Log::warning('StickerLibrary: no se pudo guardar el sticker', ['message_id' => $message->id, 'error' => $e->getMessage()]);

            return null;
        }
    }

    public function upload(int $tenantId, UploadedFile $file, ?string $name = null): Sticker
    {
        $bytes = (string) file_get_contents($file->getRealPath());
        if (! self::isWebp($bytes)) {
            throw new InvalidArgumentException('El sticker tiene que ser una imagen .webp.');
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new InvalidArgumentException('El sticker no puede pasar de 500 KB.');
        }

        $sticker = $this->store($tenantId, $bytes, Sticker::SOURCE_UPLOADED);
        if ($name !== null && trim($name) !== '' && ! $sticker->name) {
            $sticker->update(['name' => trim($name)]);
        }

        return $sticker;
    }

    /**
     * Manda un sticker de la biblioteca al chat (solo WhatsApp). El mensaje
     * saliente vuelve a pasar por rememberFromMessage, que lo encuentra por
     * hash y no lo duplica.
     */
    public function send(Sticker $sticker, Conversation $conversation, User $user, OutboundMessageSender $sender, ?Message $replyTo = null): Message
    {
        if (! self::channelSupports($conversation->channel?->type)) {
            throw new InvalidArgumentException('Este canal no admite stickers.');
        }

        // Copia propia por envío: el mensaje conserva su archivo aunque después se borre el sticker.
        $copy = 'messages/'.$conversation->tenant_id.'/'.uniqid('stk_').'.webp';
        Storage::disk('public')->copy($sticker->path, $copy);

        $message = $sender->send($conversation, $user, 'sticker', null, $copy, self::MIME, allowHumanAgentTag: true, replyTo: $replyTo);

        $sticker->forceFill(['uses' => $sticker->uses + 1, 'last_used_at' => now()])->save();

        return $message;
    }

    private function store(int $tenantId, string $bytes, string $source): Sticker
    {
        $hash = hash('sha256', $bytes);
        $existing = Sticker::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('sha256', $hash)->first();
        if ($existing) {
            return $existing;
        }

        $path = "stickers/{$tenantId}/{$hash}.webp";
        Storage::disk('public')->put($path, $bytes);

        return Sticker::withoutGlobalScopes()->firstOrCreate(
            ['tenant_id' => $tenantId, 'sha256' => $hash],
            ['path' => $path, 'mime_type' => self::MIME, 'size' => strlen($bytes), 'source' => $source],
        );
    }

    public static function isWebp(string $bytes): bool
    {
        return strlen($bytes) >= 12 && substr($bytes, 0, 4) === 'RIFF' && substr($bytes, 8, 4) === 'WEBP';
    }
}

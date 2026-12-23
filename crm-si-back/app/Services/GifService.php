<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

/**
 * GIFs del composer (V5.23) con GIPHY. La key vive en el back
 * (GIPHY_API_KEY): el front busca por acá y nunca la ve. Sin key, el botón no
 * se muestra. Al mandar, el back vuelve a pedir el GIF por id (no confía en
 * una URL del cliente) y lo baja en el formato del canal: WhatsApp no tiene
 * GIF, va como video MP4 corto; Instagram y Messenger aceptan image/gif.
 */
class GifService
{
    private const API = 'https://api.giphy.com/v1/gifs';

    private const MAX_BYTES = 8 * 1024 * 1024;

    public static function enabled(): bool
    {
        return trim((string) config('services.giphy.key')) !== '';
    }

    public static function channelSupports(?ChannelType $type): bool
    {
        return in_array($type, [ChannelType::WHATSAPP, ChannelType::INSTAGRAM, ChannelType::FACEBOOK], true);
    }

    /**
     * @return array<int, array{id: string, title: string, preview: string, width: int, height: int}>
     */
    public function search(string $query, int $offset = 0): array
    {
        $this->assertEnabled();
        $query = trim($query);
        $params = [
            'api_key' => config('services.giphy.key'),
            'limit' => 24,
            'offset' => max(0, min($offset, 4975)),
            'rating' => config('services.giphy.rating', 'pg'),
            'lang' => 'es',
        ];

        $response = Http::timeout(8)->get(self::API.($query === '' ? '/trending' : '/search'), $query === '' ? $params : [...$params, 'q' => mb_substr($query, 0, 50)]);
        if (! $response->successful()) {
            throw new RuntimeException('GIPHY respondió '.$response->status());
        }

        return collect($response->json('data') ?? [])
            ->map(fn ($gif) => [
                'id' => (string) ($gif['id'] ?? ''),
                'title' => (string) ($gif['title'] ?? ''),
                'preview' => (string) ($gif['images']['fixed_width_small']['url'] ?? $gif['images']['fixed_height_small']['url'] ?? $gif['images']['fixed_height']['url'] ?? ''),
                'width' => (int) ($gif['images']['fixed_width_small']['width'] ?? 100),
                'height' => (int) ($gif['images']['fixed_width_small']['height'] ?? 100),
            ])
            ->filter(fn ($gif) => $gif['id'] !== '' && str_starts_with($gif['preview'], 'https://'))
            ->values()
            ->all();
    }

    public function send(Conversation $conversation, User $user, string $gifId, OutboundMessageSender $sender, ?Message $replyTo = null): Message
    {
        $this->assertEnabled();
        $type = $conversation->channel?->type;
        if (! self::channelSupports($type)) {
            throw new InvalidArgumentException('Este canal no admite GIFs.');
        }
        if (! preg_match('/^[A-Za-z0-9]{1,64}$/', $gifId)) {
            throw new InvalidArgumentException('GIF inválido.');
        }

        $response = Http::timeout(8)->get(self::API.'/'.$gifId, ['api_key' => config('services.giphy.key')]);
        $images = $response->successful() ? ($response->json('data.images') ?? []) : [];
        $asVideo = $type === ChannelType::WHATSAPP;
        $url = $asVideo
            ? ($images['fixed_height']['mp4'] ?? $images['original_mp4']['mp4'] ?? $images['original']['mp4'] ?? null)
            : ($images['fixed_height']['url'] ?? $images['original']['url'] ?? null);

        if (! is_string($url) || ! $this->isGiphyMedia($url)) {
            throw new RuntimeException('GIPHY no devolvió el GIF '.$gifId);
        }

        $file = Http::timeout(15)->get($url);
        $bytes = $file->successful() ? $file->body() : '';
        if ($bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new RuntimeException('No se pudo bajar el GIF '.$gifId);
        }

        $extension = $asVideo ? 'mp4' : 'gif';
        $path = 'messages/'.$conversation->tenant_id.'/'.uniqid('gif_').'.'.$extension;
        Storage::disk('public')->put($path, $bytes);

        return $sender->send(
            $conversation,
            $user,
            $asVideo ? 'video' : 'image',
            null,
            $path,
            $asVideo ? 'video/mp4' : 'image/gif',
            allowHumanAgentTag: true,
            replyTo: $replyTo,
        );
    }

    private function isGiphyMedia(string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return str_starts_with($url, 'https://') && ($host === 'giphy.com' || str_ends_with($host, '.giphy.com'));
    }

    private function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw new InvalidArgumentException('Los GIFs no están configurados (falta GIPHY_API_KEY).');
        }
    }
}

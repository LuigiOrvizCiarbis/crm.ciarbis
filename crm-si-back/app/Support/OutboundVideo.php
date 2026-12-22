<?php

namespace App\Support;

use App\Enums\ChannelType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Videos que el CRM manda (envío a mano y reenvío): formatos y peso que admite cada canal.
 *
 * - WhatsApp Cloud API: MP4 o 3GP (H.264 + AAC), hasta 16 MB.
 * - Instagram (Send API): MP4, MOV o WEBM, hasta 25 MB.
 * - Messenger (Send API): MP4 o MOV, hasta 25 MB.
 * - Mail: va como archivo adjunto (hasta 25 MB).
 *
 * El front repite estos límites (lib/chats/outbound-video.ts) para avisar antes de subir.
 */
final class OutboundVideo
{
    /** Tope general de subida (el mayor de los canales). */
    public const MAX_KILOBYTES = 25 * 1024;

    /** Mimes que puede tener un video subido o guardado. */
    public const MIMES = ['video/mp4', 'video/3gpp', 'video/quicktime', 'video/webm'];

    private const EXTENSION_BY_MIME = ['video/mp4' => 'mp4', 'video/3gpp' => '3gp', 'video/quicktime' => 'mov', 'video/webm' => 'webm'];

    /** @var array<string, array{mimes: list<string>, max_mb: int, formats: string}> */
    private const RULES = [
        'whatsapp' => ['mimes' => ['video/mp4', 'video/3gpp'], 'max_mb' => 16, 'formats' => 'MP4 o 3GP'],
        'instagram' => ['mimes' => ['video/mp4', 'video/quicktime', 'video/webm'], 'max_mb' => 25, 'formats' => 'MP4, MOV o WEBM'],
        'facebook' => ['mimes' => ['video/mp4', 'video/quicktime'], 'max_mb' => 25, 'formats' => 'MP4 o MOV'],
        'mail' => ['mimes' => self::MIMES, 'max_mb' => 25, 'formats' => 'MP4, 3GP, MOV o WEBM'],
    ];

    /**
     * Motivo por el que este canal no acepta el video; null si lo acepta.
     */
    public static function rejectionFor(?ChannelType $channelType, ?string $mime, ?int $bytes): ?string
    {
        $rules = self::RULES[self::key($channelType)] ?? null;
        if ($rules === null) {
            return 'Este canal no admite videos.';
        }

        $name = self::channelName($channelType);
        if (! in_array($mime, $rules['mimes'], true)) {
            return "{$name} sólo admite videos {$rules['formats']}.";
        }
        if ($bytes !== null && $bytes > $rules['max_mb'] * 1024 * 1024) {
            return "{$name} admite videos de hasta {$rules['max_mb']} MB.";
        }

        return null;
    }

    /**
     * Guarda el video con su nombre original (el contacto y el reenvío lo ven así).
     * La extensión sale del mime detectado, no de lo que diga el nombre.
     *
     * @return array{0: string, 1: string} [path en el disco public, mime]
     */
    public static function store(UploadedFile $file, int $tenantId): array
    {
        $mime = (string) $file->getMimeType();
        $extension = self::EXTENSION_BY_MIME[$mime] ?? 'mp4';
        $base = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        $base = trim(mb_strcut(trim($base), 0, 200, 'UTF-8'));

        $path = $file->storeAs("messages/{$tenantId}/".Str::uuid(), ($base !== '' ? $base : 'video').'.'.$extension, 'public');
        if ($path === false) {
            throw new InvalidArgumentException('No se pudo guardar el video. Intentá de nuevo.');
        }

        return [$path, $mime];
    }

    private static function key(?ChannelType $channelType): ?string
    {
        return match ($channelType) {
            ChannelType::WHATSAPP => 'whatsapp',
            ChannelType::INSTAGRAM => 'instagram',
            ChannelType::FACEBOOK => 'facebook',
            ChannelType::MAIL => 'mail',
            default => null,
        };
    }

    private static function channelName(?ChannelType $channelType): string
    {
        return match ($channelType) {
            ChannelType::WHATSAPP => 'WhatsApp',
            ChannelType::INSTAGRAM => 'Instagram',
            ChannelType::FACEBOOK => 'Messenger',
            default => 'El mail',
        };
    }
}

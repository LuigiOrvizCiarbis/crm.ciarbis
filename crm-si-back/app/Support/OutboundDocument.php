<?php

namespace App\Support;

use App\Enums\ChannelType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Documentos que se mandan desde el chat (cotizaciones, catálogos): qué
 * formatos admite cada canal, el tope de tamaño y cómo se guardan.
 *
 * El formato se decide por la extensión y no por el mime detectado: fileinfo
 * reporta los .xls/.ppt viejos como application/CDFV2 y los .csv como
 * text/plain, así que a Meta se le manda el mime canónico de la extensión.
 * El frontend replica estas reglas en lib/chat-attachments.ts.
 */
final class OutboundDocument
{
    /** 25 MB: el tope de Instagram y Messenger (WhatsApp admite hasta 100 MB). */
    public const MAX_KILOBYTES = 25 * 1024;

    public const MIME_BY_EXTENSION = [
        'pdf' => 'application/pdf',
        'csv' => 'text/csv',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /**
     * En bytes: los sistemas de archivos limitan el nombre a 255 bytes, no a
     * caracteres (un "日" ocupa 3). Deja lugar para la extensión.
     */
    private const MAX_NAME_BYTES = 200;

    /**
     * Extensiones que el canal entrega como documento. Instagram sólo recibe
     * PDF como archivo; Mail usa su propio composer con adjuntos libres.
     *
     * @return list<string>
     */
    public static function extensionsFor(?ChannelType $channelType): array
    {
        return match ($channelType) {
            ChannelType::WHATSAPP, ChannelType::FACEBOOK => array_keys(self::MIME_BY_EXTENSION),
            ChannelType::INSTAGRAM => ['pdf'],
            default => [],
        };
    }

    /** Motivo listo para mostrar si el canal no admite el archivo; null si se puede mandar. */
    public static function rejectionFor(?ChannelType $channelType, UploadedFile $file): ?string
    {
        if (in_array(self::extension($file), self::extensionsFor($channelType), true)) {
            return null;
        }

        return $channelType === ChannelType::INSTAGRAM
            ? 'Instagram sólo admite documentos PDF.'
            : 'Este canal no admite enviar documentos.';
    }

    /**
     * Guarda el archivo con su nombre original dentro de una carpeta única:
     * los servicios de envío usan basename() del path como el nombre que ve
     * el cliente.
     *
     * @return array{0: string, 1: string} [path en el disco public, mime canónico]
     *
     * @throws InvalidArgumentException si el disco no pudo guardar el archivo
     */
    public static function store(UploadedFile $file, int $tenantId): array
    {
        $extension = self::extension($file);
        $path = $file->storeAs("messages/{$tenantId}/".Str::uuid(), self::safeName($file, $extension), 'public');
        if ($path === false) {
            // storeAs no lanza: sin esto el envío seguía con un path inválido.
            throw new InvalidArgumentException('No se pudo guardar el documento. Intentá de nuevo.');
        }

        return [$path, self::MIME_BY_EXTENSION[$extension]];
    }

    private static function extension(UploadedFile $file): string
    {
        return strtolower($file->getClientOriginalExtension());
    }

    /** Sin separadores de ruta ni caracteres de control; espacios y acentos se conservan. */
    private static function safeName(UploadedFile $file, string $extension): string
    {
        $base = (string) preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', ' ', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME));
        // mb_strcut corta por bytes sin partir un carácter multibyte.
        $base = trim(mb_strcut(trim($base), 0, self::MAX_NAME_BYTES, 'UTF-8'));

        return ($base !== '' ? $base : 'documento').'.'.$extension;
    }
}

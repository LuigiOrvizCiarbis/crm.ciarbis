<?php

namespace App\Enums;

enum MessageType: string
{
    case Text = 'text';
    case Image = 'image';
    case Sticker = 'sticker';
    case Document = 'document';
    case Audio = 'audio';
    case Video = 'video';
    case Contacts = 'contacts';
    case Flow = 'flow';
    case Order = 'order';
    case FlowResponse = 'flow_response';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * Tipos que la IA ve en el historial y que, entrantes, disparan su
     * respuesta. Los de media llegan como aviso o transcripción; un sticker
     * no necesita respuesta.
     *
     * @return list<self>
     */
    public static function readByAi(): array
    {
        return [self::Text, self::Image, self::Audio, self::Document, self::Video, self::Contacts];
    }

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Texto',
            self::Image => 'Imagen',
            self::Sticker => 'Sticker',
            self::Document => 'Documento',
            self::Audio => 'Audio',
            self::Video => 'Video',
            self::Contacts => 'Contactos',
            self::Flow => 'Formulario',
            self::Order => 'Carrito',
            self::FlowResponse => 'Respuesta de formulario',
        };
    }
}

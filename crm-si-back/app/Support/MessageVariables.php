<?php

namespace App\Support;

use App\Models\Conversation;
use App\Models\User;

/**
 * Variables que el vendedor inserta con botones (+ Nombre, + Vendedor,
 * + Empresa) en el chat, los atajos y las difusiones. Se escriben como en las
 * plantillas de Meta, {{nombre}}, y se reemplazan al enviar.
 */
final class MessageVariables
{
    public const TOKENS = ['nombre', 'vendedor', 'empresa', 'telefono'];

    /** @return array<string, string> token con llaves => valor */
    public static function values(Conversation $conversation, ?User $user): array
    {
        $contact = $conversation->isGroup() ? null : $conversation->contact;

        $name = (string) ($contact?->name ?? '');
        $seller = (string) ($user?->name ?? '');
        $company = (string) ($conversation->tenant?->name ?? '');

        return [
            '{{nombre}}' => $name,
            '{{vendedor}}' => $seller,
            '{{empresa}}' => $company,
            '{{telefono}}' => (string) ($contact?->phone ?? ''),
            // Las de los atajos viejos siguen valiendo.
            '{{contact_name}}' => $name,
            '{{user_name}}' => $seller,
            '{{tenant_name}}' => $company,
        ];
    }

    public static function render(?string $text, Conversation $conversation, ?User $user): ?string
    {
        if ($text === null || ! str_contains($text, '{{')) {
            return $text;
        }

        return strtr($text, self::values($conversation, $user));
    }
}

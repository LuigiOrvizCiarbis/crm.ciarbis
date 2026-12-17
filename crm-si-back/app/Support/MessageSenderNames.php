<?php

namespace App\Support;

use App\Enums\SenderType;
use App\Models\Contact;
use App\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Adjunta `sender: {id, name}` a mensajes para que el front muestre quién
 * escribió. Message::sender() es un morphTo sin morph map (sender_type guarda
 * 'user'/'contact' planos), así que no se puede ->load('sender'): se resuelve
 * en batch. Sin global scopes: los ids salen de mensajes ya autorizados, y un
 * agente puede tener activo otro workspace (users.tenant_id distinto).
 */
final class MessageSenderNames
{
    /**
     * Usuarios siempre; contactos sólo si $includeContacts (grupos de WhatsApp).
     *
     * @param  Collection<int, Message>  $messages
     */
    public static function attach(Collection $messages, bool $includeContacts): void
    {
        $userNames = self::namesFor($messages, SenderType::USER, User::withoutGlobalScopes());
        $contactNames = $includeContacts
            ? self::namesFor($messages, SenderType::CONTACT, Contact::withoutGlobalScopes())
            : collect();

        foreach ($messages as $message) {
            $names = match ($message->sender_type) {
                SenderType::USER => $userNames,
                SenderType::CONTACT => $contactNames,
                default => null,
            };
            if ($names !== null && $names->has($message->sender_id)) {
                $message->setAttribute('sender', ['id' => $message->sender_id, 'name' => $names->get($message->sender_id)]);
            }
        }
    }

    /** @return Collection<int, string> nombre por id */
    private static function namesFor(Collection $messages, SenderType $type, Builder $query): Collection
    {
        $ids = $messages->where('sender_type', $type)->pluck('sender_id')->filter()->unique();

        return $ids->isEmpty() ? collect() : $query->whereIn('id', $ids)->pluck('name', 'id');
    }
}

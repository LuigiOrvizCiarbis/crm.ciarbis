<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Dato del contacto que se ve junto al nombre en la lista de chats.
 *
 * - Por defecto de la empresa: tenants.chat_list_extra_field. Lo fija sólo el Owner;
 *   null = no hay ninguno por defecto.
 * - Propio de cada usuario: users.preferences.chat_list_extra_field. Pisa al de la
 *   empresa. NONE ("_none") = el usuario eligió "Ninguno" aunque la empresa tenga uno;
 *   sin valor = usa el de la empresa.
 *
 * El valor es email, phone, la clave de un campo fijo del contacto (columna real de
 * contacts, p. ej. los que sume Contactos) o la de un campo personalizado (custom_data).
 * La misma resolución está en el front (lib/chats/list-extra-field.ts).
 */
final class ChatListExtraField
{
    public const NONE = '_none';

    public const VALIDATION = ['string', 'max:64', 'regex:/^[a-z0-9_]+$/'];

    /** Columnas que ya viajan siempre con el contacto de la bandeja. */
    private const BASE_COLUMNS = ['id', 'name', 'phone', 'email', 'avatar_path', 'blocked_at', 'priority_id', 'contact_type'];

    /** @var array<string, bool> */
    private static array $columnCache = [];

    public static function effective(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $own = $user->preferences['chat_list_extra_field'] ?? null;
        if (is_string($own) && $own !== '') {
            return $own === self::NONE ? null : $own;
        }

        $company = $user->tenant?->chat_list_extra_field;

        return is_string($company) && $company !== '' ? $company : null;
    }

    /**
     * Columnas del contacto para eager-load ("contact:id,name,...") según el dato elegido.
     */
    public static function contactRelation(?string $key): string
    {
        $columns = self::BASE_COLUMNS;

        if ($key !== null && ! in_array($key, $columns, true)) {
            $columns[] = self::isStandardColumn($key) ? $key : 'custom_data';
        }

        return 'contact:'.implode(',', $columns);
    }

    /**
     * Campo fijo del contacto (de ContactFieldRegistry::standard()) que existe como columna.
     */
    public static function isStandardColumn(string $key): bool
    {
        $standard = array_column(ContactFieldRegistry::standard(), 'key');
        if (! in_array($key, $standard, true)) {
            return false;
        }

        return self::$columnCache[$key] ??= Schema::hasColumn('contacts', $key);
    }
}

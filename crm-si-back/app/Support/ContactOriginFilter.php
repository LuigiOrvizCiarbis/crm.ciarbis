<?php

namespace App\Support;

use App\Enums\ChannelType;
use App\Models\Channel;
use App\Models\ContactOrigin;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Filtro de Origen del contacto: tipo de canal (`origin_types=whatsapp,...`),
 * canales sueltos (`origin_channels=1,4`) y orígenes manuales (`origins=2,3`).
 * Las tres partes se combinan con OR. Lo usan Contactos y el Embudo (sobre el
 * contacto de la oportunidad).
 */
class ContactOriginFilter
{
    private const TYPES = [
        'whatsapp' => ChannelType::WHATSAPP,
        'instagram' => ChannelType::INSTAGRAM,
        'facebook' => ChannelType::FACEBOOK,
        'mail' => ChannelType::MAIL,
    ];

    /** Clave del filtro ("whatsapp", "instagram"…) para un tipo de canal, o null si no filtra por él. */
    public static function typeKey(int $type): ?string
    {
        foreach (self::TYPES as $key => $channelType) {
            if ($channelType->value === $type) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public static function isActive(array $params): bool
    {
        return filled($params['origin_types'] ?? null)
            || filled($params['origin_channels'] ?? null)
            || filled($params['origins'] ?? null);
    }

    /**
     * Aplica el filtro sobre una consulta de contactos ya acotada al tenant.
     *
     * @param  array<string, mixed>  $params
     */
    public static function apply(Builder $contacts, array $params): void
    {
        if (! self::isActive($params)) {
            return;
        }

        $channelIds = self::ids($params['origin_channels'] ?? '');
        $originIds = self::ids($params['origins'] ?? '');
        $types = array_values(array_filter(array_map(
            fn (string $type) => self::TYPES[trim($type)]->value ?? null,
            explode(',', (string) ($params['origin_types'] ?? '')),
        )));
        $table = $contacts->getModel()->getTable();

        $contacts->where(function (Builder $w) use ($channelIds, $originIds, $types, $table) {
            $w->whereRaw('1 = 0');
            if ($types !== []) {
                // Los contactos ya vienen acotados al tenant: el id del canal alcanza.
                $typeChannels = Channel::withoutGlobalScopes()->whereIn('type', $types)->select('id');
                $w->orWhereIn("{$table}.origin_channel_id", $typeChannels)
                    ->orWhereIn("{$table}.id", self::contactsChattingIn($typeChannels));
                if (in_array(ChannelType::WHATSAPP->value, $types, true)) {
                    // La agenda de WhatsApp sin número identificado también es WhatsApp.
                    $w->orWhereIn("{$table}.contact_origin_id", DB::table('contact_origins')
                        ->where('kind', ContactOrigin::KIND_WHATSAPP_AGENDA)
                        ->select('id'));
                }
            }
            if ($channelIds !== []) {
                // Origen es el primer canal, pero el filtro lo encuentra por cualquier canal en el que tenga chat.
                $w->orWhereIn("{$table}.origin_channel_id", $channelIds)
                    ->orWhereIn("{$table}.id", self::contactsChattingIn($channelIds));
            }
            if ($originIds !== []) {
                $w->orWhereIn("{$table}.contact_origin_id", $originIds);
            }
        });
    }

    /**
     * Ids de contactos con alguna conversación en esos canales.
     *
     * @param  list<int>|Builder<Channel>  $channels
     */
    private static function contactsChattingIn(array|Builder $channels): QueryBuilder
    {
        return DB::table('conversations')
            ->whereNotNull('contact_id')
            ->whereIn('channel_id', $channels)
            ->select('contact_id');
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $raw): array
    {
        return array_values(array_filter(
            array_map('intval', explode(',', (string) $raw)),
            fn (int $id) => $id > 0,
        ));
    }
}

<?php

namespace App\Support;

use App\Enums\ChannelType;
use App\Models\Channel;
use Illuminate\Database\Eloquent\Builder;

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
                $w->orWhereIn("{$table}.origin_channel_id", Channel::withoutGlobalScopes()->whereIn('type', $types)->select('id'));
            }
            if ($channelIds !== []) {
                $w->orWhereIn("{$table}.origin_channel_id", $channelIds);
            }
            if ($originIds !== []) {
                $w->orWhereIn("{$table}.contact_origin_id", $originIds);
            }
        });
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

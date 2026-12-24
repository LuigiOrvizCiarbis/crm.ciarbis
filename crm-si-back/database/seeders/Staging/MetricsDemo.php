<?php

namespace Database\Seeders\Staging;

use Illuminate\Support\Facades\DB;

/**
 * Datos de demo para las secciones de Métricas que el resto del seeder no
 * llena: el campo fijo Tipo de cliente y un campo propio (Rubro de interés), chats que entraron por anuncios
 * de Meta y oportunidades sin etapa.
 *
 * Idempotente: se puede correr sobre un tenant de staging ya sembrado y las
 * veces que haga falta sin duplicar nada.
 * - Tipo de cliente es el campo fijo de Contactos (tipo_cliente) con sus opciones
 *   de fábrica: la demo sólo carga valores. El campo viejo de la demo
 *   ("Tipos de clientes", tipos_de_clientes) se une al fijo y se borra.
 * - Rubro de interés se busca por key; si alguien lo borró, se restaura.
 * - A cada contacto se le carga un valor sólo si todavía no tiene uno para ese campo.
 * - Cada ad_referral lleva un dedupe_key fijo por conversación.
 * - Las oportunidades sin etapa se completan hasta llegar a TARGET_WITHOUT_STAGE.
 *
 * Todo va por query builder (sin observers), como el resto del seeder. Las
 * elecciones salen de crc32 del id: misma base, mismo resultado.
 */
final class MetricsDemo
{
    /** Campo fijo de Contactos (ContactFieldRegistry): la demo usa sus opciones de fábrica. */
    public const FIELD_CUSTOMER_TYPE = 'tipo_cliente';

    /** Campo propio que creaba la demo antes de V5.14.3; se une a tipo_cliente. */
    public const LEGACY_FIELD_CUSTOMER_TYPE = 'tipos_de_clientes';

    /** Valores viejos que no son opciones de fábrica => opción de fábrica equivalente. */
    private const LEGACY_CUSTOMER_TYPE_MAP = [
        'Minorista' => 'Monotributista',
        'Empresa' => 'Responsable Inscripto',
    ];

    public const FIELD_INTEREST = 'rubro_de_interes';

    public const AD_DEDUPE_PREFIX = 'staging-demo-ad:';

    private const TARGET_ADS = 80;

    private const AD_WINDOW_DAYS = 42;

    private const TARGET_WITHOUT_STAGE = 15;

    /** valor => peso sobre 100; lo que sobra queda sin valor. */
    private const CUSTOMER_TYPES = [
        'Consumidor final' => 34,
        'Monotributista' => 14,
        'Responsable Inscripto' => 12,
        'Mayorista' => 10,
        'e-commerce' => 6,
        'Distribuidor' => 5,
        'Partner' => 3,
    ];

    private const INTERESTS = ['Electrodomésticos', 'Climatización', 'Muebles', 'Colchones', 'Tecnología'];

    /** % de contactos con al menos un rubro de interés. */
    private const INTEREST_FILL = 65;

    /** [plataforma, ad_id, título, peso]: la plataforma tiene que coincidir con el tipo de canal. */
    private const ADS = [
        ['whatsapp', '120211400000101', 'Aire split 3000 frigorías en 12 cuotas sin interés', 30],
        ['whatsapp', '120211400000102', 'Heladeras no frost con envío gratis a todo el país', 22],
        ['whatsapp', '120211400000103', 'Hot Sale Sur Hogar: hasta 35% off en lavarropas', 16],
        ['whatsapp', '120211400000104', 'Smart TV 55" 4K: llevalo hoy y pagalo en 6 cuotas', 10],
        ['instagram', '120211400000201', 'Outlet de colchones: últimas unidades', 12],
        ['instagram', '120211400000202', 'Combo dormitorio completo con instalación', 6],
        ['facebook', '120211400000301', 'Mayoristas: lista de precios de verano', 4],
    ];

    /** Tipo de canal (channels.type) => plataforma de Meta. */
    private const PLATFORM_BY_CHANNEL_TYPE = ['1' => 'whatsapp', '2' => 'instagram', '3' => 'facebook'];

    /**
     * @return array<string, int> filas creadas o modificadas, para el resumen del seeder
     */
    public static function seed(int $tenantId, int $now): array
    {
        return [
            'demo_custom_values' => self::seedCustomFields($tenantId, $now),
            'demo_ad_referrals' => self::seedAdReferrals($tenantId, $now),
            'demo_without_stage' => self::seedWithoutStage($tenantId, $now),
        ];
    }

    private static function seedCustomFields(int $tenantId, int $now): int
    {
        $stamp = date('Y-m-d H:i:s', $now);
        $order = (int) DB::table('contact_fields')->where('tenant_id', $tenantId)->max('display_order');

        $fields = [
            self::FIELD_INTEREST => ['Rubro de interés', 'multi_select', self::INTERESTS],
        ];
        foreach ($fields as $key => [$label, $type, $choices]) {
            $existing = DB::table('contact_fields')->where('tenant_id', $tenantId)->where('key', $key)->first();
            if ($existing === null) {
                DB::table('contact_fields')->insert([
                    'tenant_id' => $tenantId,
                    'key' => $key,
                    'label' => $label,
                    'type' => $type,
                    'options' => json_encode(['choices' => $choices], JSON_UNESCAPED_UNICODE),
                    'is_required' => false,
                    'is_unique' => false,
                    'display_order' => ++$order,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
            } elseif ($existing->deleted_at !== null) {
                DB::table('contact_fields')->where('id', $existing->id)->update(['deleted_at' => null, 'updated_at' => $stamp]);
            }
        }

        $updated = 0;
        DB::table('contacts')->where('tenant_id', $tenantId)->select(['id', 'custom_data'])->orderBy('id')
            ->chunkById(500, function ($contacts) use (&$updated): void {
                foreach ($contacts as $contact) {
                    $data = json_decode((string) ($contact->custom_data ?? '{}'), true);
                    $data = is_array($data) ? $data : [];
                    $changed = false;

                    if (array_key_exists(self::LEGACY_FIELD_CUSTOMER_TYPE, $data)) {
                        $legacy = $data[self::LEGACY_FIELD_CUSTOMER_TYPE];
                        unset($data[self::LEGACY_FIELD_CUSTOMER_TYPE]);
                        if (! array_key_exists(self::FIELD_CUSTOMER_TYPE, $data) && is_string($legacy) && $legacy !== '') {
                            $data[self::FIELD_CUSTOMER_TYPE] = self::LEGACY_CUSTOMER_TYPE_MAP[$legacy] ?? $legacy;
                        }
                        $changed = true;
                    }

                    if (! array_key_exists(self::FIELD_CUSTOMER_TYPE, $data)) {
                        $type = self::weighted(self::roll("type|{$contact->id}"), self::CUSTOMER_TYPES);
                        if ($type !== null) {
                            $data[self::FIELD_CUSTOMER_TYPE] = $type;
                            $changed = true;
                        }
                    }
                    if (! array_key_exists(self::FIELD_INTEREST, $data) && self::roll("interest|{$contact->id}") < self::INTEREST_FILL) {
                        $first = self::INTERESTS[crc32("interest-a|{$contact->id}") % count(self::INTERESTS)];
                        $second = self::INTERESTS[crc32("interest-b|{$contact->id}") % count(self::INTERESTS)];
                        $data[self::FIELD_INTEREST] = array_values(array_unique(
                            self::roll("interest-two|{$contact->id}") < 40 ? [$first, $second] : [$first],
                        ));
                        $changed = true;
                    }

                    if ($changed) {
                        DB::table('contacts')->where('id', $contact->id)
                            ->update(['custom_data' => json_encode($data, JSON_UNESCAPED_UNICODE)]);
                        $updated++;
                    }
                }
            });

        // El duplicado viejo ya no tiene valores: se borra.
        DB::table('contact_fields')->where('tenant_id', $tenantId)->where('key', self::LEGACY_FIELD_CUSTOMER_TYPE)->delete();

        return $updated;
    }

    /**
     * Unos TARGET_ADS chats de las últimas semanas pasan a haber entrado por un
     * anuncio de su misma plataforma. La fecha del referral es la del chat.
     */
    private static function seedAdReferrals(int $tenantId, int $now): int
    {
        $from = date('Y-m-d H:i:s', $now - self::AD_WINDOW_DAYS * 86400);
        $stamp = date('Y-m-d H:i:s', $now);

        $candidates = DB::table('conversations')
            ->join('channels', 'channels.id', '=', 'conversations.channel_id')
            ->where('conversations.tenant_id', $tenantId)
            ->where('conversations.created_at', '>=', $from)
            ->whereIn('channels.type', array_keys(self::PLATFORM_BY_CHANNEL_TYPE))
            ->get(['conversations.id', 'conversations.contact_id', 'conversations.channel_id', 'conversations.created_at', 'channels.type'])
            // Orden estable pero salteado: así no quedan todos en el mismo canal.
            ->sortBy(fn ($row) => crc32("ad|{$row->id}"))
            ->take(self::TARGET_ADS);

        $rows = [];
        foreach ($candidates as $conversation) {
            $platform = self::PLATFORM_BY_CHANNEL_TYPE[(string) $conversation->type];
            $ads = array_values(array_filter(self::ADS, fn (array $ad) => $ad[0] === $platform));
            $weights = array_combine(array_keys($ads), array_column($ads, 3));
            $index = self::weighted(self::roll("ad-pick|{$conversation->id}") * array_sum($weights) / 100, $weights) ?? 0;
            [, $adId, $headline] = $ads[$index];

            $rows[] = [
                'tenant_id' => $tenantId,
                'channel_id' => $conversation->channel_id,
                'contact_id' => $conversation->contact_id,
                'conversation_id' => $conversation->id,
                'platform' => $platform,
                'source_type' => 'ad',
                'ad_id' => $adId,
                'headline' => $headline,
                'dedupe_key' => self::AD_DEDUPE_PREFIX.$conversation->id,
                'referred_at' => $conversation->created_at,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }

        return $rows === [] ? 0 : DB::table('ad_referrals')->insertOrIgnore($rows);
    }

    /** Oportunidades abiertas a las que se les saca la etapa (conservan el embudo). */
    private static function seedWithoutStage(int $tenantId, int $now): int
    {
        $missing = self::TARGET_WITHOUT_STAGE - DB::table('opportunities')
            ->where('tenant_id', $tenantId)
            ->whereNull('pipeline_stage_id')
            ->count();
        if ($missing <= 0) {
            return 0;
        }

        $ids = DB::table('opportunities')
            ->where('tenant_id', $tenantId)
            ->where('status', 'open')
            ->whereNotNull('pipeline_stage_id')
            ->whereNotNull('pipeline_id')
            ->pluck('id')
            ->sortBy(fn ($id) => crc32("without-stage|{$id}"))
            ->take($missing)
            ->values()
            ->all();

        return DB::table('opportunities')->whereIn('id', $ids)
            ->update(['pipeline_stage_id' => null, 'updated_at' => date('Y-m-d H:i:s', $now)]);
    }

    /** 0..99 estable para una clave. */
    private static function roll(string $key): int
    {
        return crc32($key) % 100;
    }

    /**
     * @template K of array-key
     *
     * @param  array<K, int>  $weights
     * @return K|null null cuando la tirada cae fuera de la suma de pesos
     */
    private static function weighted(int|float $roll, array $weights): int|string|null
    {
        $acc = 0;
        foreach ($weights as $key => $weight) {
            $acc += $weight;
            if ($roll < $acc) {
                return $key;
            }
        }

        return null;
    }
}

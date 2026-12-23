<?php

namespace App\Services\Dashboard;

use App\Enums\ChannelType;
use App\Models\MessageRate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use libphonenumber\PhoneNumberUtil;

/**
 * Métricas › Mensajes y costos: mensajes salientes enviados (sin los fallidos),
 * separados en individuales (por canal y agente) y de difusión masiva (por
 * canal), con su costo en US$.
 *
 * Costo de WhatsApp:
 * - Con el `pricing` que manda Meta en el webhook de estado: se cobra si
 *   billable = true, a la tarifa de su categoría y del país del contacto.
 * - Sin ese dato (mensajes viejos o estado que no llegó) se ESTIMA por la
 *   categoría de la plantilla (la de la difusión si el mensaje no la tiene):
 *   marketing y autenticación se cobran siempre, utility sólo fuera de la
 *   ventana de 24 h. Lo estimado se informa aparte.
 * Meta no manda el precio: el monto sale de la tabla de tarifas (Ajustes).
 * Difusiones usa campaignCosts() para su «Inversión registrada»: mismo cálculo.
 */
class MessageCostReport
{
    public const KIND_INDIVIDUAL = 'individual';

    public const KIND_BROADCAST = 'broadcast';

    // Literal (sin bindings): Postgres sólo reconoce la misma expresión en SELECT y GROUP BY si es idéntica.
    private const KIND_SQL = "CASE WHEN br.id IS NULL THEN 'individual' ELSE 'broadcast' END";

    /** @var array<string, ?string> prefijo de teléfono → país ISO */
    private array $countryCache = [];

    /**
     * @return array{rows: list<array<string, mixed>>, totals: array<string, mixed>}
     */
    public function build(User $user, ?CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rates = $this->rates($user->tenant_id);
        $groups = [];

        foreach ($this->countQuery($user, $from, $to)->get() as $row) {
            $key = $this->groupKey($row);
            $groups[$key] ??= $this->emptyGroup($row);
            $groups[$key]['messages'] += (int) $row->messages;
        }

        foreach ($this->billableQuery($user, $from, $to)->cursor() as $row) {
            $key = $this->groupKey($row);
            $groups[$key] ??= $this->emptyGroup($row);
            [$billable, $category, $estimated] = $this->classify($row);
            if ($estimated) {
                $groups[$key]['estimated_messages']++;
            }
            if (! $billable) {
                continue;
            }

            $price = $this->price($rates, $this->country($row->phone), $category);
            $groups[$key]['billable_messages']++;
            $groups[$key]['cost_usd'] += $price;
            if ($estimated) {
                $groups[$key]['estimated_cost_usd'] += $price;
            }
        }

        $rows = array_values(array_map(function (array $group) {
            $group['cost_usd'] = round($group['cost_usd'], 4);
            $group['estimated_cost_usd'] = round($group['estimated_cost_usd'], 4);

            return $group;
        }, $groups));

        // Individuales primero; dentro, los canales que cobran (WhatsApp) antes que el resto.
        $order = fn (array $row) => [$row['kind'] === self::KIND_BROADCAST, ! $row['channel']['billed'], $row['channel']['name'], $row['agent']['name'] ?? ''];
        usort($rows, fn (array $a, array $b) => $order($a) <=> $order($b));

        $sum = fn (string $field, ?string $kind = null) => array_sum(array_column(
            $kind === null ? $rows : array_filter($rows, fn ($row) => $row['kind'] === $kind),
            $field,
        ));

        return [
            'rows' => $rows,
            'totals' => [
                'messages' => (int) $sum('messages'),
                'individual_messages' => (int) $sum('messages', self::KIND_INDIVIDUAL),
                'broadcast_messages' => (int) $sum('messages', self::KIND_BROADCAST),
                'billable_messages' => (int) $sum('billable_messages'),
                'cost_usd' => round($sum('cost_usd'), 4),
                'individual_cost_usd' => round($sum('cost_usd', self::KIND_INDIVIDUAL), 4),
                'broadcast_cost_usd' => round($sum('cost_usd', self::KIND_BROADCAST), 4),
                'estimated_cost_usd' => round($sum('estimated_cost_usd'), 4),
            ],
        ];
    }

    /**
     * Tabla efectiva de tarifas: la del workspace si la editó, si no la de referencia.
     *
     * @return array<string, array<string, float>> país → categoría → US$
     */
    public function rates(int $tenantId): array
    {
        $saved = MessageRate::withoutGlobalScopes()->where('tenant_id', $tenantId)->get();
        if ($saved->isEmpty()) {
            return config('message_rates.defaults');
        }

        $rates = [];
        foreach ($saved as $rate) {
            $rates[$rate->country][$rate->category] = (float) $rate->price_usd;
        }

        return $rates;
    }

    /** Mensajes salientes del alcance: enviados y no fallidos. Los borrados del chat cuentan: Meta ya los cobró. */
    private function base(User $user, ?CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        $query = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->join('channels as ch', 'ch.id', '=', 'c.channel_id')
            ->leftJoin('broadcast_recipients as br', 'br.message_id', '=', 'm.id')
            ->leftJoin('broadcast_campaigns as bc', 'bc.id', '=', 'br.broadcast_campaign_id')
            ->where('m.tenant_id', $user->tenant_id)
            ->where('m.direction', 'outbound')
            ->whereNull('m.failed_at')
            ->when($from !== null, fn (Builder $q) => $q->where('m.created_at', '>=', $from))
            ->where('m.created_at', '<=', $to);

        // Vendedor: sus mensajes y las difusiones que creó. Owner y Admin: todo.
        if (! $user->can('analytics.view_team')) {
            $query->where(fn (Builder $q) => $q
                ->where(fn (Builder $own) => $own->whereNull('br.id')->where('m.sender_type', 'user')->where('m.sender_id', $user->id))
                ->orWhere(fn (Builder $own) => $own->whereNotNull('br.id')->where('bc.created_by', $user->id)));
        }
        if (! $user->can('conversations.view_any')) {
            $query->whereIn('ch.id', $user->accessibleChannelIds());
        }

        return $query;
    }

    private function countQuery(User $user, ?CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $this->base($user, $from, $to)
            ->leftJoin('users as u', fn ($join) => $join->on('u.id', '=', 'm.sender_id')->where('m.sender_type', '=', 'user'))
            ->selectRaw(self::KIND_SQL.' as kind')
            ->selectRaw('ch.id as channel_id, ch.name as channel_name, ch.type as channel_type')
            ->selectRaw('CASE WHEN br.id IS NULL THEN u.id END as agent_id, CASE WHEN br.id IS NULL THEN u.name END as agent_name')
            ->selectRaw('CASE WHEN br.id IS NULL AND u.id IS NULL THEN m.sent_from_native_app END as native')
            ->selectRaw('COUNT(*) as messages')
            ->groupByRaw(self::KIND_SQL.', ch.id, ch.name, ch.type, CASE WHEN br.id IS NULL THEN u.id END, CASE WHEN br.id IS NULL THEN u.name END, CASE WHEN br.id IS NULL AND u.id IS NULL THEN m.sent_from_native_app END');
    }

    /**
     * Mensajes de WhatsApp que pueden costar: los que Meta marcó como cobrables
     * y, sin dato de Meta, las plantillas (con la categoría guardada al enviar o
     * la de la plantilla de la difusión).
     */
    private function billableQuery(User $user, ?CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $this->billable($this->base($user, $from, $to));
    }

    /**
     * Costo en US$ de cada difusión, con la misma regla y la misma tabla que
     * Métricas › Mensajes y costos: lo que muestra Difusiones como «Inversión
     * registrada» suma igual que las filas de «Difusión masiva». Cuenta los
     * mensajes enviados y no fallidos (aunque se hayan borrado del chat) vinculados a la difusión.
     *
     * @param  list<int>  $campaignIds
     * @return array<int, float> id de difusión → US$
     */
    public function campaignCosts(int $tenantId, array $campaignIds): array
    {
        $costs = array_fill_keys($campaignIds, 0.0);
        if ($campaignIds === []) {
            return $costs;
        }

        $rates = $this->rates($tenantId);
        $base = DB::table('messages as m')
            ->join('conversations as c', 'c.id', '=', 'm.conversation_id')
            ->join('channels as ch', 'ch.id', '=', 'c.channel_id')
            ->join('broadcast_recipients as br', 'br.message_id', '=', 'm.id')
            ->join('broadcast_campaigns as bc', 'bc.id', '=', 'br.broadcast_campaign_id')
            ->where('m.tenant_id', $tenantId)
            ->where('bc.tenant_id', $tenantId)
            ->whereIn('bc.id', $campaignIds)
            ->where('m.direction', 'outbound')
            ->whereNull('m.failed_at');

        foreach ($this->billable($base)->addSelect('bc.id as campaign_id')->cursor() as $row) {
            [$billable, $category] = $this->classify($row);
            if ($billable) {
                $costs[(int) $row->campaign_id] += $this->price($rates, $this->country($row->phone), $category);
            }
        }

        return array_map(fn (float $cost) => round($cost, 4), $costs);
    }

    private function billable(Builder $base): Builder
    {
        $windowStart = DB::getDriverName() === 'sqlite'
            ? "datetime(m.created_at, '-24 hours')"
            : "m.created_at - interval '24 hours'";

        return $base
            ->leftJoin('users as u', fn ($join) => $join->on('u.id', '=', 'm.sender_id')->where('m.sender_type', '=', 'user'))
            ->leftJoin('whatsapp_templates as wt', 'wt.id', '=', 'bc.whatsapp_template_id')
            ->leftJoin('contacts as ct', 'ct.id', '=', 'c.contact_id')
            ->where('ch.type', ChannelType::WHATSAPP->value)
            ->where(fn (Builder $q) => $q
                ->where('m.pricing_billable', true)
                ->orWhere(fn (Builder $estimate) => $estimate
                    ->whereNull('m.pricing_billable')
                    ->where(fn (Builder $template) => $template->whereNotNull('m.template_category')->orWhereNotNull('br.id'))))
            ->selectRaw('m.id, m.pricing_billable, m.pricing_category, m.template_category, wt.category as campaign_template_category, ct.phone')
            ->selectRaw(self::KIND_SQL.' as kind')
            ->selectRaw('ch.id as channel_id, ch.name as channel_name, ch.type as channel_type')
            ->selectRaw('CASE WHEN br.id IS NULL THEN u.id END as agent_id, CASE WHEN br.id IS NULL THEN u.name END as agent_name')
            ->selectRaw('CASE WHEN br.id IS NULL AND u.id IS NULL THEN m.sent_from_native_app END as native')
            // Ventana de 24 h: hubo un mensaje del contacto en las 24 h previas.
            ->selectRaw("CASE WHEN EXISTS (
                SELECT 1 FROM messages im
                WHERE im.conversation_id = m.conversation_id
                  AND im.direction = 'inbound'
                  AND im.created_at <= m.created_at
                  AND im.created_at >= {$windowStart}
            ) THEN 1 ELSE 0 END as in_window")
            ->orderBy('m.id');
    }

    /**
     * @return array{0: bool, 1: string, 2: bool} [se cobra, categoría, estimado]
     */
    private function classify(object $row): array
    {
        if ($row->pricing_billable !== null) {
            return [(bool) $row->pricing_billable, $this->normalizeCategory($row->pricing_category), false];
        }

        $category = $this->normalizeCategory($row->template_category ?? $row->campaign_template_category);

        // Como cobra Meta por mensaje: marketing y autenticación siempre; utility sólo
        // fuera de la ventana de 24 h; servicio nunca.
        $billable = match ($category) {
            'marketing', 'authentication' => true,
            'utility' => ! (bool) $row->in_window,
            default => false,
        };

        return [$billable, $category, true];
    }

    /** Meta usa variantes (marketing_lite, authentication_international…): van a la tarifa base. */
    private function normalizeCategory(?string $category): string
    {
        $category = strtolower((string) $category);

        return match (true) {
            str_contains($category, 'marketing') => 'marketing',
            str_contains($category, 'authentication') => 'authentication',
            str_contains($category, 'utility') => 'utility',
            // Plantilla sin categoría conocida: se estima como marketing (la más cara).
            $category === '' => 'marketing',
            default => 'service',
        };
    }

    /** @param  array<string, array<string, float>>  $rates */
    private function price(array $rates, ?string $country, string $category): float
    {
        if ($category === 'service') {
            return 0.0;
        }

        return (float) ($rates[$country ?? MessageRate::OTHER_COUNTRIES][$category]
            ?? $rates[MessageRate::OTHER_COUNTRIES][$category]
            ?? 0.0);
    }

    private function country(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '' || strlen($digits) < 6) {
            return null;
        }

        // El país sale de los primeros dígitos: alcanza con cachear por prefijo.
        $prefix = substr($digits, 0, 6);
        if (! array_key_exists($prefix, $this->countryCache)) {
            try {
                $number = PhoneNumberUtil::getInstance()->parse('+'.$digits, null);
                $region = PhoneNumberUtil::getInstance()->getRegionCodeForNumber($number);
                $this->countryCache[$prefix] = $region ?: PhoneNumberUtil::getInstance()->getRegionCodeForCountryCode($number->getCountryCode());
            } catch (\Throwable) {
                $this->countryCache[$prefix] = null;
            }
            if ($this->countryCache[$prefix] === 'ZZ') {
                $this->countryCache[$prefix] = null;
            }
        }

        return $this->countryCache[$prefix];
    }

    private function groupKey(object $row): string
    {
        return implode('|', [$row->kind, $row->channel_id, $row->agent_id ?? '', $row->agent_id === null ? (int) (bool) $row->native : '']);
    }

    /** @return array<string, mixed> */
    private function emptyGroup(object $row): array
    {
        $isIndividual = $row->kind === self::KIND_INDIVIDUAL;
        $channelType = $row->channel_type instanceof ChannelType ? $row->channel_type : ChannelType::tryFrom((int) $row->channel_type);

        return [
            'kind' => $row->kind,
            'channel' => [
                'id' => (int) $row->channel_id,
                'name' => (string) $row->channel_name,
                'type' => $channelType?->value,
                // Sólo WhatsApp cobra por mensaje.
                'billed' => $channelType === ChannelType::WHATSAPP,
            ],
            // Sin agente: lo mandó la IA o una automatización, o salió desde la app del celular.
            'agent' => $isIndividual ? [
                'id' => $row->agent_id !== null ? (int) $row->agent_id : null,
                'name' => $row->agent_name,
                'source' => $row->agent_id !== null ? 'user' : ((bool) $row->native ? 'phone' : 'automatic'),
            ] : null,
            'messages' => 0,
            'billable_messages' => 0,
            'estimated_messages' => 0,
            'cost_usd' => 0.0,
            'estimated_cost_usd' => 0.0,
        ];
    }
}

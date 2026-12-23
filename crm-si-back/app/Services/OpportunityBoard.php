<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Models\Opportunity;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Tablero de un pipeline: totales por columna contados en la base y las
 * tarjetas de cada columna paginadas por separado, así ninguna etapa le saca
 * lugar a otra. La columna 0 ("Sin asignar") junta las oportunidades sin etapa
 * del pipeline.
 */
class OpportunityBoard
{
    public const UNASSIGNED = 0;

    private const ORDER = 'COALESCE(opportunities.last_activity_at, opportunities.created_at) DESC, opportunities.id DESC';

    /** Rangos [mínimo, máximo) del filtro de valor. */
    private const VALUE_RANGES = ['low' => [0, 10_000], 'medium' => [10_000, 50_000], 'high' => [50_000, null]];

    /** Plataforma del filtro de canal: tipo de canal del chat o, sin chat, origen del contacto. */
    private const PLATFORMS = [
        'whatsapp' => [ChannelType::WHATSAPP, ['whatsapp', '1']],
        'instagram' => [ChannelType::INSTAGRAM, ['instagram', '2']],
        'facebook' => [ChannelType::FACEBOOK, ['facebook', '3']],
    ];

    /** Períodos del filtro de fecha (última actividad); `custom` usa date_from / date_to. */
    public const PERIODS = ['today', 'week', 'last_week', 'month', 'last_month', 'last_3_months', 'last_6_months', 'year', 'last_year', 'custom'];

    /** Para translate(): cada letra con tilde y su versión sin tilde, en el mismo orden. */
    private const ACCENTED = 'áàäâãéèëêíìïîóòöôõúùüûñç';

    private const PLAIN = 'aaaaaeeeeiiiiooooouuuunc';

    /**
     * @param  Collection<int, int>  $stageIds  Etapas del pipeline.
     */
    public function __construct(private readonly Builder $base, private readonly Collection $stageIds) {}

    /**
     * Filtros del encabezado del tablero. Sin filtro de estado se ocultan las
     * archivadas, como en contactos y chats.
     *
     * @param  array{search?: ?string, channel?: ?string, channel_ids?: ?string, assignee?: ?string, status?: ?string, value?: ?string, currency?: ?string, value_min?: mixed, value_max?: mixed, period?: ?string, date_from?: ?string, date_to?: ?string}  $filters
     */
    public static function applyFilters(Builder $query, array $filters): void
    {
        $status = $filters['status'] ?? 'all';
        $status === 'all' ? $query->where('opportunities.status', '!=', 'archived') : $query->where('opportunities.status', $status);

        $assignee = $filters['assignee'] ?? 'all';
        if ($assignee === 'none') {
            $query->whereNull('opportunities.assigned_to');
        } elseif ($assignee !== 'all') {
            $query->where('opportunities.assigned_to', (int) $assignee);
        }

        if ($range = self::VALUE_RANGES[$filters['value'] ?? 'all'] ?? null) {
            $query->where('opportunities.value', '>=', $range[0]);
            if ($range[1] !== null) {
                $query->where('opportunities.value', '<', $range[1]);
            }
        }

        // Moneda y rango libre: el rango sólo tiene sentido dentro de una moneda.
        if (($currency = $filters['currency'] ?? 'all') !== 'all') {
            $query->where('opportunities.currency', $currency);
        }
        if (isset($filters['value_min']) && $filters['value_min'] !== '') {
            $query->where('opportunities.value', '>=', (float) $filters['value_min']);
        }
        if (isset($filters['value_max']) && $filters['value_max'] !== '') {
            $query->where('opportunities.value', '<=', (float) $filters['value_max']);
        }
        // Rango propio de cada moneda (sirve también con "Ambas"): sólo recorta las
        // oportunidades de esa moneda; las de la otra pasan sin tocar.
        foreach (Opportunity::CURRENCIES as $code) {
            $suffix = strtolower($code);
            $min = $filters["value_min_{$suffix}"] ?? null;
            $max = $filters["value_max_{$suffix}"] ?? null;
            $min = $min === null || $min === '' ? null : (float) $min;
            $max = $max === null || $max === '' ? null : (float) $max;
            if ($min === null && $max === null) {
                continue;
            }
            $query->where(function (Builder $scope) use ($code, $min, $max) {
                $scope->where('opportunities.currency', '!=', $code)
                    ->orWhere(function (Builder $inCurrency) use ($code, $min, $max) {
                        $inCurrency->where('opportunities.currency', $code);
                        if ($min !== null) {
                            $inCurrency->where('opportunities.value', '>=', $min);
                        }
                        if ($max !== null) {
                            $inCurrency->where('opportunities.value', '<=', $max);
                        }
                    });
            });
        }

        [$since, $until] = self::periodRange($filters['period'] ?? 'all', $filters['date_from'] ?? null, $filters['date_to'] ?? null);
        if ($since) {
            $query->where('opportunities.last_activity_at', '>=', $since);
        }
        if ($until) {
            $query->where('opportunities.last_activity_at', '<', $until);
        }

        if (! empty($filters['channel_ids'])) {
            $ids = array_map('intval', explode(',', (string) $filters['channel_ids']));
            $query->whereHas('conversation', fn (Builder $conversation) => $conversation->withoutGlobalScopes()->whereIn('channel_id', $ids));
        } elseif (($channel = $filters['channel'] ?? 'all') !== 'all') {
            self::applyChannel($query, $channel);
        }

        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            self::applySearch($query, $search);
        }
    }

    /**
     * @return list<array{stage_id: int, total: int, value_sum: float, won_count: int, opportunities: Collection}>
     */
    public function columns(int $perColumn): array
    {
        $bucket = $this->bucket();

        $totals = (clone $this->base)->toBase()
            ->reorder()
            ->selectRaw("{$bucket} AS bucket, COUNT(*) AS total, COALESCE(SUM(opportunities.value), 0) AS value_sum, COALESCE(SUM(CASE WHEN opportunities.currency = 'USD' THEN opportunities.value ELSE 0 END), 0) AS value_sum_usd, SUM(CASE WHEN opportunities.value > 0 AND opportunities.currency = 'USD' THEN 1 ELSE 0 END) AS valued_usd, SUM(CASE WHEN opportunities.value > 0 AND opportunities.currency <> 'USD' THEN 1 ELSE 0 END) AS valued_ars, SUM(CASE WHEN opportunities.status = 'won' THEN 1 ELSE 0 END) AS won_count")
            ->groupByRaw($bucket)
            ->get()
            ->keyBy(fn ($row) => (int) $row->bucket);

        $ranked = (clone $this->base)->toBase()
            ->reorder()
            ->select('opportunities.id')
            ->selectRaw("ROW_NUMBER() OVER (PARTITION BY {$bucket} ORDER BY ".self::ORDER.') AS position');
        $firstIds = DB::query()->fromSub($ranked, 'ranked')->where('position', '<=', $perColumn)->pluck('id');
        $cards = (clone $this->base)->whereIn('opportunities.id', $firstIds)->reorder()->orderByRaw(self::ORDER)->get()
            ->groupBy(fn ($opportunity) => $this->bucketOf($opportunity->pipeline_stage_id));

        return collect([self::UNASSIGNED, ...$this->stageIds])
            ->map(fn (int $stageId) => [
                'stage_id' => $stageId,
                'total' => (int) ($totals->get($stageId)?->total ?? 0),
                'value_sum' => (float) ($totals->get($stageId)?->value_sum ?? 0),
                // Por moneda: AR$ y US$ no se suman entre sí.
                'value_by_currency' => [
                    'ARS' => (float) ($totals->get($stageId)?->value_sum ?? 0) - (float) ($totals->get($stageId)?->value_sum_usd ?? 0),
                    'USD' => (float) ($totals->get($stageId)?->value_sum_usd ?? 0),
                ],
                // Cuántas tienen valor en cada moneda: para el promedio por moneda.
                'valued_by_currency' => [
                    'ARS' => (int) ($totals->get($stageId)?->valued_ars ?? 0),
                    'USD' => (int) ($totals->get($stageId)?->valued_usd ?? 0),
                ],
                'won_count' => (int) ($totals->get($stageId)?->won_count ?? 0),
                'opportunities' => $cards->get($stageId, collect())->values(),
            ])
            ->all();
    }

    /** Las tarjetas siguientes de una columna. */
    public function column(int $stageId, int $offset, int $limit): Collection
    {
        $query = clone $this->base;
        if ($stageId === self::UNASSIGNED) {
            $query->where(fn ($inner) => $inner->whereNull('opportunities.pipeline_stage_id')
                ->orWhereNotIn('opportunities.pipeline_stage_id', $this->stageIds->all()));
        } else {
            $query->where('opportunities.pipeline_stage_id', $stageId);
        }

        return $query->reorder()->orderByRaw(self::ORDER)->offset($offset)->limit($limit)->get();
    }

    /**
     * Columna de cada fila, como SQL. Los ids van en línea (son enteros de la
     * base): con parámetros, Postgres no reconoce que el SELECT y el GROUP BY
     * agrupan por la misma expresión.
     */
    private function bucket(): string
    {
        if ($this->stageIds->isEmpty()) {
            return (string) self::UNASSIGNED;
        }

        $ids = $this->stageIds->map(fn ($id) => (int) $id)->implode(', ');

        return "CASE WHEN opportunities.pipeline_stage_id IN ({$ids}) THEN opportunities.pipeline_stage_id ELSE ".self::UNASSIGNED.' END';
    }

    private function bucketOf(?int $stageId): int
    {
        return $stageId !== null && $this->stageIds->contains($stageId) ? $stageId : self::UNASSIGNED;
    }

    /**
     * Desde (incluido) y hasta (excluido) de un período; null es sin límite.
     *
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private static function periodRange(string $period, ?string $from = null, ?string $to = null): array
    {
        $today = CarbonImmutable::now()->startOfDay();
        $week = $today->startOfWeek(CarbonImmutable::MONDAY);

        return match ($period) {
            'today' => [$today, null],
            'week' => [$week, null],
            'last_week' => [$week->subWeek(), $week],
            'month' => [$today->startOfMonth(), null],
            'last_month' => [$today->startOfMonth()->subMonthNoOverflow(), $today->startOfMonth()],
            'last_3_months' => [$today->subMonthsNoOverflow(3), null],
            'last_6_months' => [$today->subMonthsNoOverflow(6), null],
            'year' => [$today->startOfYear(), null],
            'last_year' => [$today->startOfYear()->subYear(), $today->startOfYear()],
            'custom' => [
                $from ? CarbonImmutable::parse($from)->startOfDay() : null,
                $to ? CarbonImmutable::parse($to)->startOfDay()->addDay() : null,
            ],
            default => [null, null],
        };
    }

    private static function applyChannel(Builder $query, string $channel): void
    {
        $withoutChannel = fn (Builder $inner) => $inner->whereDoesntHave(
            'conversation',
            fn (Builder $conversation) => $conversation->withoutGlobalScopes()->whereNotNull('channel_id'),
        );

        if ($channel === 'manual') {
            $query->where($withoutChannel)->whereHas('contact', fn (Builder $contact) => $contact->withoutGlobalScopes()
                ->where(fn (Builder $source) => $source->whereNull('source')->orWhereIn('source', ['manual', '8'])));

            return;
        }

        [$type, $sources] = self::PLATFORMS[$channel] ?? [null, []];
        if ($type === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(fn (Builder $inner) => $inner
            ->whereHas('conversation', fn (Builder $conversation) => $conversation->withoutGlobalScopes()
                ->whereIn('channel_id', DB::table('channels')->where('type', $type->value)->select('id')))
            ->orWhere(fn (Builder $fallback) => $withoutChannel($fallback)
                ->whereHas('contact', fn (Builder $contact) => $contact->withoutGlobalScopes()->whereIn('source', $sources))));
    }

    /**
     * Título o datos del contacto, sin distinguir mayúsculas ni tildes ("jose"
     * encuentra "José"); un texto con forma de teléfono también compara sólo dígitos.
     */
    private static function applySearch(Builder $query, string $search): void
    {
        $pgsql = $query->getConnection()->getDriverName() === 'pgsql';
        // Postgres no tiene unaccent instalado: translate() quita las tildes. SQLite (tests) compara tal cual.
        $text = fn (string $column) => $pgsql ? "translate(lower({$column}), '".self::ACCENTED."', '".self::PLAIN."')" : $column;
        $needle = $pgsql ? Str::lower(Str::ascii($search)) : $search;
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $needle).'%';
        $digits = preg_replace('/\D/', '', $search);
        $isPhone = $digits !== '' && preg_match('/^[\d\s()+-]+$/', $search) === 1;

        $query->where(fn (Builder $inner) => $inner
            ->whereRaw($text('opportunities.title')." like ? escape '\\'", [$pattern])
            ->orWhereHas('contact', fn (Builder $contact) => $contact->withoutGlobalScopes()->where(fn (Builder $fields) => $fields
                ->whereRaw($text('name')." like ? escape '\\'", [$pattern])
                ->orWhereRaw($text('phone')." like ? escape '\\'", [$pattern])
                ->orWhereRaw($text('email')." like ? escape '\\'", [$pattern])
                ->when($isPhone, fn (Builder $phone) => $phone->orWhereRaw(
                    "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?",
                    ['%'.$digits.'%'],
                )))));
    }
}

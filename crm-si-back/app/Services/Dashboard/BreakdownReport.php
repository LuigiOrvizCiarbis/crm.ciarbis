<?php

namespace App\Services\Dashboard;

use App\Enums\ContactFieldType;
use App\Models\AdReferral;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\Tag;
use App\Support\DashboardScope;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;

/**
 * Desgloses de Métricas que responden a todos los filtros del encabezado,
 * fecha incluida: embudo (con «Sin etapa»), etiquetas, anuncios de origen y
 * campos personalizados de opción. Cada fila trae su cantidad y su porcentaje
 * para que el front no tenga que adivinar contra qué total se calcula.
 */
class BreakdownReport
{
    /**
     * Embudo del período: oportunidades con actividad o creadas en el rango, más
     * las conversaciones con etapa que todavía no tienen oportunidad (igual que
     * el tablero). Las oportunidades sin etapa van en su propia fila.
     *
     * @param  Collection<int, PipelineStage>  $stages  etapas del filtro de pipeline, en orden
     * @return list<array<string, mixed>>
     */
    public function funnel(Collection $stages, CarbonImmutable $from, CarbonImmutable $to, DashboardScope $scope): array
    {
        $opportunities = $this->activeOpportunities($scope, $from, $to);

        $byStage = (clone $opportunities)
            ->whereNotNull('opportunities.pipeline_stage_id')
            ->toBase()
            ->selectRaw('opportunities.pipeline_stage_id AS stage_id, COUNT(*) AS total')
            ->groupBy('opportunities.pipeline_stage_id')
            ->pluck('total', 'stage_id');

        $withoutStage = (clone $opportunities)
            ->whereNull('opportunities.pipeline_stage_id')
            ->toBase()
            ->selectRaw('opportunities.pipeline_id AS pipeline_id, COUNT(*) AS total')
            ->groupBy('opportunities.pipeline_id')
            ->pluck('total', 'pipeline_id');

        $chatsByStage = $this->activeConversations($scope, $from, $to)
            ->whereIn('conversations.pipeline_stage_id', $stages->pluck('id'))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')
                ->from('opportunities')
                ->whereColumn('opportunities.conversation_id', 'conversations.id'))
            ->toBase()
            ->selectRaw('conversations.pipeline_stage_id AS stage_id, COUNT(*) AS total')
            ->groupBy('conversations.pipeline_stage_id')
            ->pluck('total', 'stage_id');

        $groups = [];
        foreach ($stages as $stage) {
            $pipelineId = (int) $stage->pipeline_id;
            $groups[$pipelineId] ??= [
                'pipeline_id' => $pipelineId,
                'pipeline_name' => (string) $stage->getAttribute('pipeline_name'),
                'stages' => [],
                'without_stage' => (int) ($withoutStage[$pipelineId] ?? 0),
            ];
            $groups[$pipelineId]['stages'][] = [
                'id' => $stage->id,
                'name' => $stage->name,
                'outcome' => $stage->outcome,
                'count' => (int) ($byStage[$stage->id] ?? 0) + (int) ($chatsByStage[$stage->id] ?? 0),
            ];
        }

        // Con todos los embudos, las oportunidades sin embudo ni etapa también se ven.
        $orphans = (int) ($withoutStage[''] ?? 0);
        if ($scope->pipelineId === null && $orphans > 0) {
            $groups[0] = ['pipeline_id' => null, 'pipeline_name' => null, 'stages' => [], 'without_stage' => $orphans];
        }

        return array_values(array_map(function (array $group): array {
            $total = array_sum(array_column($group['stages'], 'count')) + $group['without_stage'];
            $group['total'] = $total;
            $group['stages'] = array_map(fn (array $stage) => [...$stage, 'percent' => $this->percent($stage['count'], $total)], $group['stages']);
            $group['without_stage'] = ['count' => $group['without_stage'], 'percent' => $this->percent($group['without_stage'], $total)];

            return $group;
        }, $groups));
    }

    /**
     * Chats y oportunidades del período por etiqueta. Se ignora el filtro de
     * etiqueta (dejaría una sola fila). Un registro con varias etiquetas suma en
     * cada una: el % es sobre el total de chats u oportunidades, no sobre la suma.
     *
     * @return array<string, mixed>
     */
    public function tags(CarbonImmutable $from, CarbonImmutable $to, DashboardScope $scope): array
    {
        $scope = $scope->withoutTag();
        $conversationMorph = (new Conversation)->getMorphClass();
        $opportunityMorph = (new Opportunity)->getMorphClass();

        $conversations = $this->activeConversations($scope, $from, $to);
        $conversationTotal = (clone $conversations)->count();
        $conversationCounts = (clone $conversations)
            ->join('taggables', function (JoinClause $join) use ($conversationMorph): void {
                $join->on('taggables.taggable_id', '=', 'conversations.id')
                    ->where('taggables.taggable_type', $conversationMorph);
            })
            ->toBase()
            ->selectRaw('taggables.tag_id AS tag_id, COUNT(DISTINCT conversations.id) AS total')
            ->groupBy('taggables.tag_id')
            ->pluck('total', 'tag_id');

        // Como en el filtro: la oportunidad cuenta si la etiqueta la tiene ella o su conversación.
        $opportunities = $this->activeOpportunities($scope, $from, $to);
        $opportunityTotal = (clone $opportunities)->count();
        $opportunityCounts = (clone $opportunities)
            ->join('taggables', function (JoinClause $join) use ($conversationMorph, $opportunityMorph): void {
                $join->where(fn (JoinClause $own) => $own
                    ->where('taggables.taggable_type', $opportunityMorph)
                    ->whereColumn('taggables.taggable_id', 'opportunities.id'))
                    ->orWhere(fn (JoinClause $chat) => $chat
                        ->where('taggables.taggable_type', $conversationMorph)
                        ->whereColumn('taggables.taggable_id', 'opportunities.conversation_id'));
            })
            ->toBase()
            ->selectRaw('taggables.tag_id AS tag_id, COUNT(DISTINCT opportunities.id) AS total')
            ->groupBy('taggables.tag_id')
            ->pluck('total', 'tag_id');

        $tagIds = $conversationCounts->keys()->merge($opportunityCounts->keys())->unique()->all();
        $tags = Tag::query()->whereIn('id', $tagIds)->get(['id', 'name', 'color']);

        $rows = fn ($counts, int $total) => $tags
            ->filter(fn (Tag $tag) => (int) ($counts[$tag->id] ?? 0) > 0)
            ->map(fn (Tag $tag) => [
                'tag_id' => $tag->id,
                'name' => $tag->name,
                'color' => $tag->color,
                'count' => (int) $counts[$tag->id],
                'percent' => $this->percent((int) $counts[$tag->id], $total),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();

        return [
            'conversations' => ['total' => $conversationTotal, 'rows' => $rows($conversationCounts, $conversationTotal)],
            'opportunities' => ['total' => $opportunityTotal, 'rows' => $rows($opportunityCounts, $opportunityTotal)],
        ];
    }

    /**
     * Chats que entraron por cada anuncio de Meta en el período (fecha del
     * referral). Se cuentan por conversación: así cada fila respeta el canal, el
     * vendedor, la etiqueta y lo que el usuario puede ver.
     *
     * @return array{total: int, rows: list<array<string, mixed>>}
     */
    public function ads(CarbonImmutable $from, CarbonImmutable $to, DashboardScope $scope): array
    {
        $base = AdReferral::query()
            ->whereBetween('ad_referrals.referred_at', [$from, $to])
            ->whereIn('ad_referrals.conversation_id', $scope->conversations(Conversation::query()->select('conversations.id'))->toBase());

        $total = (int) (clone $base)->toBase()->selectRaw('COUNT(DISTINCT ad_referrals.conversation_id) AS total')->value('total');

        $rows = (clone $base)
            ->toBase()
            ->selectRaw('ad_referrals.ad_id AS ad_id, COUNT(DISTINCT ad_referrals.conversation_id) AS total')
            ->selectRaw('MAX(ad_referrals.headline) AS headline, MAX(ad_referrals.platform) AS platform, MAX(ad_referrals.source_type) AS source_type')
            ->groupBy('ad_referrals.ad_id')
            ->get()
            ->map(fn ($row) => [
                'ad_id' => $row->ad_id,
                'headline' => $row->headline !== null && trim((string) $row->headline) !== '' ? (string) $row->headline : null,
                'platform' => $row->platform,
                'source_type' => $row->source_type,
                'count' => (int) $row->total,
                'percent' => $this->percent((int) $row->total, $total),
            ])
            ->sortByDesc('count')
            ->values()
            ->all();

        return ['total' => $total, 'rows' => $rows];
    }

    /**
     * Por cada campo personalizado de opción (lista o lista múltiple), cuántos
     * contactos del período tienen cada valor. Contacto del período = creado en
     * el rango o con una conversación (del alcance) activa en el rango; con canal
     * o vendedor elegidos sólo vale lo segundo, porque el contacto no los tiene.
     *
     * @return list<array<string, mixed>>
     */
    public function customFields(int $tenantId, CarbonImmutable $from, CarbonImmutable $to, DashboardScope $scope): array
    {
        $fields = ContactField::forTenant($tenantId)
            ->filter(fn (ContactField $field) => in_array($field->type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true))
            ->values();

        if ($fields->isEmpty()) {
            return [];
        }

        $chatContacts = $this->activeConversations($scope, $from, $to)->select('conversations.contact_id')->toBase();
        $contacts = $scope->contacts(Contact::query())
            ->where(function (Builder $query) use ($scope, $from, $to, $chatContacts): void {
                $query->whereIn('contacts.id', $chatContacts);
                if ($scope->canalId === null && $scope->ownerId === null) {
                    $query->orWhereBetween('contacts.created_at', [$from, $to]);
                }
            });

        $total = 0;
        $tallies = $fields->mapWithKeys(fn (ContactField $field) => [$field->key => ['empty' => 0, 'values' => []]])->all();

        foreach ($contacts->toBase()->select('contacts.custom_data')->cursor() as $row) {
            $total++;
            $data = is_string($row->custom_data) ? json_decode($row->custom_data, true) : (array) $row->custom_data;
            $data = is_array($data) ? $data : [];

            foreach ($fields as $field) {
                $value = $data[$field->key] ?? null;
                $values = is_array($value) ? $value : ($value === null || $value === '' ? [] : [$value]);
                $values = array_values(array_unique(array_filter(array_map('strval', $values), fn (string $v) => $v !== '')));

                if ($values === []) {
                    $tallies[$field->key]['empty']++;

                    continue;
                }
                foreach ($values as $choice) {
                    $tallies[$field->key]['values'][$choice] = ($tallies[$field->key]['values'][$choice] ?? 0) + 1;
                }
            }
        }

        return $fields->map(function (ContactField $field) use ($tallies, $total) {
            $counts = $tallies[$field->key]['values'];
            $choices = array_values(array_filter(array_map('strval', (array) ($field->options['choices'] ?? []))));
            // Primero las opciones vigentes, en su orden; después valores viejos que ya no están en la lista.
            $ordered = array_values(array_unique([...$choices, ...array_keys($counts)]));

            return [
                'id' => $field->id,
                'key' => $field->key,
                'label' => $field->label,
                'type' => $field->type->value,
                'total' => $total,
                'rows' => array_map(fn (string $choice) => [
                    'value' => $choice,
                    'count' => $counts[$choice] ?? 0,
                    'percent' => $this->percent($counts[$choice] ?? 0, $total),
                ], $ordered),
                'empty' => ['count' => $tallies[$field->key]['empty'], 'percent' => $this->percent($tallies[$field->key]['empty'], $total)],
            ];
        })->all();
    }

    /** Mismo criterio que los KPIs: actividad o alta dentro del rango. */
    private function activeOpportunities(DashboardScope $scope, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $scope->opportunities(Opportunity::query())
            ->where(fn (Builder $query) => $query
                ->whereBetween('opportunities.last_activity_at', [$from, $to])
                ->orWhereBetween('opportunities.created_at', [$from, $to]));
    }

    private function activeConversations(DashboardScope $scope, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $scope->conversations(Conversation::query())
            ->where(fn (Builder $query) => $query
                ->whereBetween('conversations.last_message_at', [$from, $to])
                ->orWhereBetween('conversations.created_at', [$from, $to]));
    }

    private function percent(int $count, int $total): float
    {
        return $total > 0 ? round($count / $total * 100, 1) : 0.0;
    }
}

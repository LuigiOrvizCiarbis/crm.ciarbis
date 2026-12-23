<?php

namespace App\Services\Dashboard;

use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use App\Support\DashboardScope;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Módulo "Vendedores" del Panel: conversaciones que respondió cada vendedor
 * (por período), en qué etapa están hoy y cuántas cerró.
 */
final class SellerReport
{
    public const GRANULARITY_DAY = 'dia';

    public const GRANULARITIES = ['dia', 'semana', 'quincena', 'mes'];

    /** Más días que esto con agrupación diaria pasa a semanal. */
    public const MAX_DAY_BUCKETS = 62;

    public const KIND_REPLIED = 'replied';

    public const KIND_INITIATED = 'initiated';

    /** Ventana de atención de WhatsApp: después, escribir es emitir (plantilla o saludo). */
    private const REPLY_WINDOW_SECONDS = 24 * 3600;

    /** Mensajes del equipo seguidos dentro de esta pausa son la misma tanda, no un seguimiento. */
    private const SAME_BATCH_SECONDS = 3600;

    /**
     * Autor de la respuesta. Los ecos de la app nativa traen como sender a quien
     * conectó el canal: cuentan para el vendedor asignado al chat.
     */
    private const SELLER_SQL = 'CASE WHEN messages.sent_from_native_app THEN COALESCE(conversations.assigned_to, messages.sender_id) ELSE messages.sender_id END';

    /**
     * @param  Collection<int, PipelineStage>  $stages  etapas del filtro de pipeline, en orden
     * @return array<string, mixed>
     */
    public function build(
        CarbonImmutable $from,
        CarbonImmutable $to,
        DashboardScope $scope,
        string $granularity,
        Collection $stages,
        int $tenantId,
    ): array {
        $firstDay = $from->startOfDay();
        // Días calendario: $to es fin de día y diffInDays (Carbon 3) devuelve decimales.
        if ($granularity === self::GRANULARITY_DAY && $firstDay->diffInDays($to->startOfDay()) + 1 > self::MAX_DAY_BUCKETS) {
            $granularity = 'semana';
        }

        [$buckets, $bucketKeyByDay] = $this->buckets($firstDay, $to, $granularity);

        /** @var array<int, array<int, true>> $attended */
        $attended = [];
        /** @var array<int, array<string, array<int, true>>> $responded */
        $responded = [];

        /** @var array<string, array<int, array<string, array<int, true>>>> $byKind kind => seller => bucket => conversaciones */
        $byKind = [self::KIND_REPLIED => [], self::KIND_INITIATED => []];
        /** @var array<string, array<int, array<int, true>>> $kindTotals kind => seller => conversaciones */
        $kindTotals = [self::KIND_REPLIED => [], self::KIND_INITIATED => []];

        $rows = $this->replies($from, $to, $scope, $tenantId)
            ->selectRaw(self::SELLER_SQL.' AS seller_id')
            ->addSelect(['messages.conversation_id', 'messages.created_at'])
            ->selectRaw('DATE(messages.created_at) AS day')
            ->selectSub($this->previousMessageAt(inbound: true), 'previous_inbound_at')
            ->selectSub($this->previousMessageAt(inbound: false), 'previous_reply_at')
            ->cursor();

        foreach ($rows as $row) {
            if ($row->seller_id === null) {
                continue;
            }
            $seller = (int) $row->seller_id;
            $conversation = (int) $row->conversation_id;
            $attended[$seller][$conversation] = true;

            $key = $bucketKeyByDay[substr((string) $row->day, 0, 10)] ?? null;
            if ($key !== null) {
                $responded[$seller][$key][$conversation] = true;
            }

            $kind = self::kindOf((string) $row->created_at, $row->previous_inbound_at, $row->previous_reply_at);
            if ($kind !== null) {
                $kindTotals[$kind][$seller][$conversation] = true;
                if ($key !== null) {
                    $byKind[$kind][$seller][$key][$conversation] = true;
                }
            }
        }

        $stageOf = $this->currentStages($from, $to, $scope, $tenantId);
        $stageIndex = $stages->values()->mapWithKeys(fn (PipelineStage $stage, int $i) => [$stage->id => $i])->all();
        $wonIndexes = $stages->values()->filter(fn (PipelineStage $stage) => $stage->outcome === PipelineStage::OUTCOME_WON)->keys()->all();
        $lostIndexes = $stages->values()->filter(fn (PipelineStage $stage) => $stage->outcome === PipelineStage::OUTCOME_LOST)->keys()->all();

        $names = User::withoutGlobalScopes()->whereIn('id', array_keys($attended))->pluck('name', 'id');

        $sellers = [];
        $teamCounts = array_fill(0, $stages->count(), 0);
        $teamConversations = [];

        foreach ($attended as $seller => $conversations) {
            $counts = array_fill(0, $stages->count(), 0);
            foreach (array_keys($conversations) as $conversation) {
                // Una etapa fuera del filtro de pipeline cuenta como "sin etapa".
                $index = isset($stageOf[$conversation]) ? ($stageIndex[$stageOf[$conversation]] ?? null) : null;
                if ($index !== null) {
                    $counts[$index]++;
                }
                if (! isset($teamConversations[$conversation])) {
                    $teamConversations[$conversation] = true;
                    if ($index !== null) {
                        $teamCounts[$index]++;
                    }
                }
            }

            $total = count($conversations);
            $won = $this->sumAt($counts, $wonIndexes);

            $sellers[] = [
                'user_id' => $seller,
                'name' => $names[$seller] ?? null,
                'rank' => 0,
                'attended' => $total,
                'won' => $won,
                'lost' => $this->sumAt($counts, $lostIndexes),
                'without_stage' => $total - array_sum($counts),
                'effectiveness' => $this->percent($won, $total),
                'responded' => array_map(fn (array $bucket) => count($responded[$seller][$bucket['key']] ?? []), $buckets),
                // Switch "Respondidas / Emitidas" de la tabla por período (ver kindOf).
                'replied' => array_map(fn (array $bucket) => count($byKind[self::KIND_REPLIED][$seller][$bucket['key']] ?? []), $buckets),
                'replied_total' => count($kindTotals[self::KIND_REPLIED][$seller] ?? []),
                'initiated' => array_map(fn (array $bucket) => count($byKind[self::KIND_INITIATED][$seller][$bucket['key']] ?? []), $buckets),
                'initiated_total' => count($kindTotals[self::KIND_INITIATED][$seller] ?? []),
                'funnel' => $stages->values()->map(fn (PipelineStage $stage, int $i) => [
                    'stage_id' => $stage->id,
                    'count' => $counts[$i],
                    'percent' => $this->percent($counts[$i], $total),
                ])->all(),
            ];
        }

        usort($sellers, fn (array $a, array $b) => [$b['effectiveness'], $b['won'], $b['attended']] <=> [$a['effectiveness'], $a['won'], $a['attended']]
            ?: [$a['name'] === null, $a['name']] <=> [$b['name'] === null, $b['name']]);
        foreach ($sellers as $i => &$row) {
            $row['rank'] = $i + 1;
        }
        unset($row);

        $teamTotal = count($teamConversations);
        $teamWon = $this->sumAt($teamCounts, $wonIndexes);

        return [
            'granularity' => $granularity,
            'buckets' => $buckets,
            'stages' => $stages->values()->map(fn (PipelineStage $stage) => [
                'id' => $stage->id,
                'name' => $stage->name,
                'pipeline_id' => $stage->pipeline_id,
                'pipeline_name' => $stage->pipeline_name,
                'outcome' => $stage->outcome,
            ])->all(),
            'totals' => [
                'attended' => $teamTotal,
                'won' => $teamWon,
                'lost' => $this->sumAt($teamCounts, $lostIndexes),
                'effectiveness' => $this->percent($teamWon, $teamTotal),
            ],
            'sellers' => $sellers,
        ];
    }

    /**
     * Respuestas de vendedores en el rango: salientes escritas por una persona
     * (la IA y las automatizaciones son `system`), sin los envíos de difusiones.
     * El alcance va sin vendedor: una respuesta de Juan en un chat de Keila es
     * de Juan; el filtro de vendedor elige de quién son las respuestas.
     */
    private function replies(CarbonImmutable $from, CarbonImmutable $to, DashboardScope $scope, int $tenantId): Builder
    {
        return Message::query()->toBase()
            ->join('conversations', 'conversations.id', '=', 'messages.conversation_id')
            ->where('messages.tenant_id', $tenantId)
            ->whereIn('messages.conversation_id', $scope->withoutOwner()->conversations(Conversation::query()->select('conversations.id'))->toBase())
            ->where('messages.direction', MessageDirection::OUTBOUND->value)
            ->where('messages.sender_type', SenderType::USER->value)
            ->whereBetween('messages.created_at', [$from, $to])
            ->whereNotExists(fn (Builder $q) => $q->selectRaw('1')
                ->from('broadcast_recipients')
                ->whereColumn('broadcast_recipients.message_id', 'messages.id'))
            ->when($scope->ownerId !== null, fn (Builder $q) => $q->whereRaw(self::SELLER_SQL.' = ?', [$scope->ownerId]));
    }

    /**
     * Fecha del mensaje anterior de la misma conversación: el último entrante del
     * cliente o la última respuesta de una persona del equipo (mismo criterio que
     * replies: sin IA, automatizaciones ni difusiones). Usa el índice
     * (conversation_id, created_at).
     */
    private function previousMessageAt(bool $inbound): Builder
    {
        return DB::table('messages AS previous')
            ->selectRaw('MAX(previous.created_at)')
            ->whereColumn('previous.conversation_id', 'messages.conversation_id')
            ->whereColumn('previous.created_at', '<', 'messages.created_at')
            ->when(
                $inbound,
                fn (Builder $q) => $q->where('previous.direction', MessageDirection::INBOUND->value),
                fn (Builder $q) => $q->where('previous.direction', MessageDirection::OUTBOUND->value)
                    ->where('previous.sender_type', SenderType::USER->value)
                    ->whereNotExists(fn (Builder $b) => $b->selectRaw('1')
                        ->from('broadcast_recipients')
                        ->whereColumn('broadcast_recipients.message_id', 'previous.id')),
            );
    }

    /**
     * Quién inició el contacto de un mensaje del equipo:
     * - Respondida: el cliente escribió en las 24 h anteriores y todavía nadie del
     *   equipo le había contestado ese mensaje.
     * - Emitida: el agente escribe sin un mensaje del cliente pendiente: un
     *   seguimiento dentro de las 24 h o una plantilla (incluido el saludo
     *   automático de fuera de las 24 h, que sale a nombre del vendedor).
     * - null: sigue la misma tanda (menos de una hora después de otro mensaje del
     *   equipo, sin que el cliente escriba en el medio); ya contó el primero.
     */
    public static function kindOf(string $at, ?string $previousInboundAt, ?string $previousReplyAt): ?string
    {
        $time = strtotime($at);
        $inbound = $previousInboundAt !== null ? strtotime($previousInboundAt) : null;
        $reply = $previousReplyAt !== null ? strtotime($previousReplyAt) : null;

        if ($inbound !== null && $time - $inbound <= self::REPLY_WINDOW_SECONDS && ($reply === null || $inbound > $reply)) {
            return self::KIND_REPLIED;
        }
        if ($reply !== null && $time - $reply < self::SAME_BATCH_SECONDS) {
            return null;
        }

        return self::KIND_INITIATED;
    }

    /**
     * Etapa actual de cada conversación atendida: la de su oportunidad más nueva
     * (no archivada, del pipeline filtrado) o, sin ella, la del chat en el
     * pipeline predeterminado.
     *
     * @return array<int, int> conversation_id => pipeline_stage_id
     */
    private function currentStages(CarbonImmutable $from, CarbonImmutable $to, DashboardScope $scope, int $tenantId): array
    {
        $stageOf = [];

        $chats = Conversation::query()->toBase()
            ->whereIn('conversations.id', $this->replies($from, $to, $scope, $tenantId)->select('messages.conversation_id'))
            ->whereNotNull('conversations.pipeline_stage_id')
            ->select(['conversations.id', 'conversations.pipeline_stage_id'])
            ->cursor();
        foreach ($chats as $chat) {
            $stageOf[(int) $chat->id] = (int) $chat->pipeline_stage_id;
        }

        $opportunities = Opportunity::query()->toBase()
            ->whereIn('opportunities.conversation_id', $this->replies($from, $to, $scope, $tenantId)->select('messages.conversation_id'))
            ->where('opportunities.status', '!=', 'archived')
            ->whereNotNull('opportunities.pipeline_stage_id')
            ->when($scope->pipelineId !== null, fn (Builder $q) => $q->where('opportunities.pipeline_id', $scope->pipelineId))
            ->orderBy('opportunities.id')
            ->select(['opportunities.conversation_id', 'opportunities.pipeline_stage_id'])
            ->cursor();
        foreach ($opportunities as $opportunity) {
            $stageOf[(int) $opportunity->conversation_id] = (int) $opportunity->pipeline_stage_id;
        }

        return $stageOf;
    }

    /**
     * Períodos del rango, recortados al inicio del rango.
     *
     * @return array{0: list<array{key: string, start: string, end: string}>, 1: array<string, string>}
     */
    private function buckets(CarbonImmutable $firstDay, CarbonImmutable $to, string $granularity): array
    {
        $buckets = [];
        $bucketKeyByDay = [];

        for ($day = $firstDay; $day->lte($to); $day = $day->addDay()) {
            $start = match ($granularity) {
                'semana' => $day->startOfWeek(CarbonInterface::MONDAY),
                'quincena' => $day->day <= 15 ? $day->startOfMonth() : $day->setDay(16),
                'mes' => $day->startOfMonth(),
                default => $day,
            };
            $key = $start->max($firstDay)->toDateString();
            $date = $day->toDateString();

            $bucketKeyByDay[$date] = $key;
            $buckets[$key] ??= ['key' => $key, 'start' => $key, 'end' => $date];
            $buckets[$key]['end'] = $date;
        }

        return [array_values($buckets), $bucketKeyByDay];
    }

    /**
     * @param  array<int, int>  $counts
     * @param  array<int, int>  $indexes
     */
    private function sumAt(array $counts, array $indexes): int
    {
        return array_sum(array_map(fn (int $i) => $counts[$i], $indexes));
    }

    private function percent(int $part, int $total): float
    {
        return $total > 0 ? round($part / $total * 100, 1) : 0.0;
    }
}

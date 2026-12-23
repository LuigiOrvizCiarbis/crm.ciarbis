<?php

namespace App\Http\Controllers\Api;

use App\Enums\ScheduledMessageStatus;
use App\Enums\TaskStatus;
use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\ScheduledMessage;
use App\Models\Task;
use App\Models\User;
use App\Support\Birthdays;
use App\Support\ReportPeriod;
use App\Support\WorkspaceMembers;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * "Mi día": lo que el vendedor tiene que mirar hoy, en una sola pantalla.
 *
 * - El vendedor ve lo suyo (asignado a él o escrito por él).
 * - Quien tiene `analytics.view_team` (Owner y Admin) ve todo el equipo y
 *   puede filtrar por vendedor con ?owner={id}.
 *
 * Cada bloque devuelve los primeros N ítems y el total, y cada ítem trae lo
 * necesario para ir directo a su chat, tarea, oportunidad o contacto.
 */
class MyDayController extends Controller
{
    /** Mismo criterio que "Dónde se trabó" de Métricas. */
    public const STALE_AFTER_DAYS = DashboardController::STALE_AFTER_DAYS;

    private const LIMIT = 30;

    public const DEFAULT_PERIOD = 'hoy';

    /** Tope de días de cumpleaños que se buscan en un período largo (Este año, Histórico). */
    private const BIRTHDAY_MAX_DAYS = 62;

    public function __invoke(Request $request, WorkspaceMembers $members): JsonResponse
    {
        $request->validate(['owner' => ['nullable', 'string', 'max:20'], ...ReportPeriod::listRules(future: true)]);

        $user = $request->user();
        $team = $user->can('analytics.view_team');
        $sellers = $team
            ? $members->get((int) $user->tenant_id)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->map(fn (User $member) => [
                'id' => $member->id,
                'name' => $member->name,
            ])->values()
            : collect();

        $ownerId = $team ? $this->requestedOwner($request, $sellers->pluck('id')->all()) : (int) $user->id;
        $now = CarbonImmutable::now();
        $period = $this->period($request, $now);

        return response()->json([
            'scope' => ['team' => $team, 'owner_id' => $ownerId],
            'sellers' => $sellers,
            'generated_at' => $now->toIso8601String(),
            'period' => [
                'periodo' => $period['periodo'],
                'from' => $period['from']?->toIso8601String(),
                'to' => $period['to']?->toIso8601String(),
            ],
            'tasks' => $this->tasks($user, $ownerId, $now, $period),
            'waiting_chats' => $this->waitingChats($user, $ownerId),
            'queued_messages' => $this->queuedMessages($user, $ownerId),
            'stalled_opportunities' => $this->stalledOpportunities($user, $ownerId, $now),
            'birthdays' => $this->birthdays($user, $ownerId, $now, $period),
            'funnel' => $this->funnel($user, $ownerId, $now),
        ]);
    }

    /**
     * Día o rango que se mira (V5.28): Hoy por defecto, con los Períodos
     * estándar y los de a futuro, en la zona del tenant. Histórico no tiene
     * límites. Chats en espera, mensajes en cola, oportunidades trabadas y el
     * embudo son el estado actual y no dependen del período.
     *
     * @return array{periodo: string, from: ?CarbonImmutable, to: ?CarbonImmutable}
     */
    private function period(Request $request, CarbonImmutable $now): array
    {
        $periodo = ReportPeriod::normalize($request->query('periodo')) ?? self::DEFAULT_PERIOD;
        if ($periodo === 'historico') {
            return ['periodo' => $periodo, 'from' => null, 'to' => null];
        }

        $range = ReportPeriod::listRange($periodo, $request->user()->tenant, $request->query('desde'), $request->query('hasta'), $now);
        if ($range === null) {
            // Personalizado sin fechas: vuelve a Hoy.
            $periodo = self::DEFAULT_PERIOD;
            $range = ReportPeriod::listRange($periodo, $request->user()->tenant, null, null, $now);
        }

        return ['periodo' => $periodo, 'from' => $range[0], 'to' => $range[1]];
    }

    /** @param  list<int>  $memberIds */
    private function requestedOwner(Request $request, array $memberIds): ?int
    {
        $owner = $request->query('owner');
        if (! is_string($owner) || ! ctype_digit($owner)) {
            return null;
        }

        return in_array((int) $owner, $memberIds, true) ? (int) $owner : null;
    }

    /** @return array<string, mixed> */
    /**
     * Tareas abiertas. `overdue`: vencidas (todas; si el período ya terminó,
     * sólo las de ese período). `today`: las que vencen en el período y todavía
     * no vencieron (con Hoy, de ahora al fin del día, como siempre).
     *
     * @param  array{periodo: string, from: ?CarbonImmutable, to: ?CarbonImmutable}  $period
     */
    private function tasks(User $user, ?int $ownerId, CarbonImmutable $now, array $period): array
    {
        $base = Task::query()
            ->visibleTo($user)
            ->whereNotNull('deadline')
            ->whereNotIn('status', [TaskStatus::DONE->value, TaskStatus::CANCELED->value])
            ->when($ownerId !== null, fn (Builder $q) => $q->where('assigned_to', $ownerId));

        ['periodo' => $periodo, 'from' => $from, 'to' => $to] = $period;
        $past = $periodo !== 'vencidas' && $to !== null && $to->lessThan($now);

        $overdue = (clone $base)->where('deadline', '<', $now)
            ->when($past && $from !== null, fn (Builder $q) => $q->where('deadline', '>=', $from))
            ->when($past, fn (Builder $q) => $q->where('deadline', '<=', $to));

        $start = $from !== null && $from->greaterThan($now) ? $from : $now;
        $today = (clone $base)->where('deadline', '>=', $start)
            ->when($to !== null, fn (Builder $q) => $q->where('deadline', '<=', $to))
            ->when($periodo === 'vencidas' || $past, fn (Builder $q) => $q->whereRaw('1 = 0'));

        $map = fn (Task $task) => [
            'id' => $task->id,
            'name' => $task->name,
            'deadline' => $task->deadline?->toIso8601String(),
            'status' => $task->status?->value,
            'priority' => $task->priority?->value,
            'contact_name' => $task->contact?->name,
            'conversation_id' => $task->conversation_id,
            'assigned_name' => $task->assignedUser?->name,
        ];
        $with = ['contact:id,name', 'assignedUser:id,name'];

        return [
            'overdue_count' => (clone $overdue)->count(),
            'today_count' => (clone $today)->count(),
            'overdue' => $overdue->with($with)->orderByDesc('deadline')->limit(self::LIMIT)->get()->map($map)->values(),
            'today' => $today->with($with)->orderBy('deadline')->limit(self::LIMIT)->get()->map($map)->values(),
        ];
    }

    /** Chats con el cliente esperando respuesta (mismo estado que Prioritarios/Demorados). */
    private function waitingChats(User $user, ?int $ownerId): array
    {
        $query = Conversation::query()
            ->visibleTo($user)
            ->whereNull('conversations.archived_at')
            ->where('conversations.kind', '!=', 'group')
            ->whereNotNull('conversations.awaiting_reply_since')
            ->when($ownerId !== null, fn (Builder $q) => $q->where(fn (Builder $mine) => $mine
                ->where('conversations.assigned_to', $ownerId)
                ->orWhereHas('users', fn (Builder $assigned) => $assigned->where('users.id', $ownerId))));

        $items = (clone $query)
            ->with(['contact:id,name,phone', 'channel:id,type,name', 'assignedUser:id,name'])
            ->orderBy('conversations.awaiting_reply_since')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Conversation $conversation) => [
                'conversation_id' => $conversation->id,
                'contact_name' => $conversation->contact?->name ?: $conversation->contact?->phone,
                'channel_type' => $conversation->channel?->type?->value,
                'waiting_since' => $conversation->awaiting_reply_since?->toIso8601String(),
                'last_message' => Str::limit((string) $conversation->last_message_content, 120),
                'assigned_name' => $conversation->assignedUser?->name,
            ])
            ->values();

        return ['total' => $query->count(), 'items' => $items];
    }

    /** Mensajes escritos fuera de las 24 h que esperan que el cliente responda. */
    private function queuedMessages(User $user, ?int $ownerId): array
    {
        $query = ScheduledMessage::query()
            ->where('status', ScheduledMessageStatus::AwaitingReply)
            ->whereIn('conversation_id', Conversation::query()->visibleTo($user)->select('conversations.id'))
            ->when($ownerId !== null, fn (Builder $q) => $q->where('user_id', $ownerId));

        $items = (clone $query)
            ->with(['conversation:id,contact_id', 'conversation.contact:id,name,phone', 'user:id,name'])
            ->orderBy('created_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (ScheduledMessage $message) => [
                'id' => $message->id,
                'conversation_id' => $message->conversation_id,
                'contact_name' => $message->conversation?->contact?->name ?: $message->conversation?->contact?->phone,
                'message_type' => $message->message_type,
                'content' => Str::limit((string) $message->content, 120),
                'created_at' => $message->created_at?->toIso8601String(),
                'author_name' => $message->user?->name,
            ])
            ->values();

        return ['total' => $query->count(), 'items' => $items];
    }

    private function staleScope(Builder $query, CarbonImmutable $now): Builder
    {
        return $query->where('opportunities.status', 'open')
            ->whereRaw('COALESCE(opportunities.last_activity_at, opportunities.updated_at) < ?', [$now->subDays(self::STALE_AFTER_DAYS)->toDateTimeString()]);
    }

    /** Oportunidades abiertas sin movimiento hace más de 14 días (criterio de "Dónde se trabó"). */
    private function stalledOpportunities(User $user, ?int $ownerId, CarbonImmutable $now): array
    {
        $query = $this->staleScope(Opportunity::query()->visibleTo($user), $now)
            ->when($ownerId !== null, fn (Builder $q) => $q->where('opportunities.assigned_to', $ownerId));

        $items = (clone $query)
            ->with(['contact:id,name,phone', 'pipelineStage:id,name,pipeline_id', 'assignedUser:id,name'])
            ->orderByRaw('COALESCE(opportunities.last_activity_at, opportunities.updated_at)')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (Opportunity $opportunity) => [
                'id' => $opportunity->id,
                'title' => $opportunity->title,
                'contact_name' => $opportunity->contact?->name ?: $opportunity->contact?->phone,
                'stage_id' => $opportunity->pipeline_stage_id,
                'stage_name' => $opportunity->pipelineStage?->name,
                'pipeline_id' => $opportunity->pipeline_id,
                'value' => $opportunity->value !== null ? (float) $opportunity->value : null,
                'currency' => $opportunity->currency,
                'last_activity_at' => ($opportunity->last_activity_at ?? $opportunity->updated_at)?->toIso8601String(),
                'conversation_id' => $opportunity->conversation_id,
                'assigned_name' => $opportunity->assignedUser?->name,
            ])
            ->values();

        return ['total' => $query->count(), 'stale_after_days' => self::STALE_AFTER_DAYS, 'items' => $items];
    }

    /**
     * Cumpleaños (campo fijo Cumpleaños de Contactos). Con Hoy, Histórico o
     * Vencidas: hoy y los próximos 6 días, como siempre. Con otro período, los
     * días del período (hasta BIRTHDAY_MAX_DAYS). `today` son los de hoy y
     * `week` el resto.
     *
     * @param  array{periodo: string, from: ?CarbonImmutable, to: ?CarbonImmutable}  $period
     */
    private function birthdays(User $user, ?int $ownerId, CarbonImmutable $now, array $period): array
    {
        $timezone = ReportPeriod::timezone($user->tenant);
        $today = $now->setTimezone($timezone)->startOfDay();
        $first = $today;
        $last = $today->addDays(6);
        if (! in_array($period['periodo'], [self::DEFAULT_PERIOD, 'historico', 'vencidas'], true) && $period['from'] !== null && $period['to'] !== null) {
            $first = $period['from']->setTimezone($timezone)->startOfDay();
            $last = $period['to']->setTimezone($timezone)->startOfDay();
            if ($first->diffInDays($last) >= self::BIRTHDAY_MAX_DAYS) {
                $last = $first->addDays(self::BIRTHDAY_MAX_DAYS - 1);
            }
        }
        $days = collect(range(0, (int) $first->diffInDays($last)))->map(fn (int $offset) => $first->addDays($offset));

        $contacts = Birthdays::onDays(Contact::query()->visibleTo($user), $days)
            ->when($ownerId !== null, fn (Builder $q) => $q->where(fn (Builder $mine) => $mine
                ->whereHas('conversations', fn (Builder $c) => $c->where('assigned_to', $ownerId))
                ->orWhereHas('opportunities', fn (Builder $o) => $o->where('assigned_to', $ownerId))))
            ->with(['conversations' => fn ($q) => $q->select('id', 'contact_id', 'last_message_at')->whereNull('archived_at')->latest('last_message_at')])
            ->limit(200)
            ->get(['id', 'name', 'phone', 'custom_data']);

        $rows = $contacts->map(function (Contact $contact) use ($first, $last) {
            $stored = (string) data_get($contact->custom_data, Birthdays::KEY);
            // El cumpleaños que cae dentro de los días mirados (también en un período pasado).
            $next = Birthdays::next($stored, $first);

            return $next === null || $next->greaterThan($last) ? null : [
                'contact_id' => $contact->id,
                'name' => $contact->name ?: $contact->phone,
                'phone' => $contact->phone,
                'date' => $next->toDateString(),
                'age' => Birthdays::age($stored, $next),
                'conversation_id' => $contact->conversations->first()?->id,
            ];
        })->filter()->sortBy([['date', 'asc'], ['name', 'asc']])->values();

        $todayString = $today->toDateString();

        return [
            'today' => $rows->where('date', $todayString)->values(),
            'week' => $rows->where('date', '!=', $todayString)->values(),
        ];
    }

    /** Resumen corto del embudo principal: abiertas por etapa, trabadas y lo ganado en el mes. */
    private function funnel(User $user, ?int $ownerId, CarbonImmutable $now): array
    {
        $pipeline = Pipeline::query()->orderByDesc('is_default')->orderBy('id')->first(['id', 'name']);
        $scoped = fn () => Opportunity::query()
            ->visibleTo($user)
            ->when($ownerId !== null, fn (Builder $q) => $q->where('opportunities.assigned_to', $ownerId));

        $stages = [];
        if ($pipeline !== null) {
            $open = $scoped()->where('opportunities.pipeline_id', $pipeline->id)->where('opportunities.status', 'open')
                ->toBase()
                ->selectRaw('pipeline_stage_id, COUNT(*) AS open_count, COALESCE(SUM(value), 0) AS open_value')
                ->groupBy('pipeline_stage_id')
                ->get()
                ->keyBy('pipeline_stage_id');
            $stale = $this->staleScope($scoped()->where('opportunities.pipeline_id', $pipeline->id), $now)
                ->toBase()
                ->selectRaw('pipeline_stage_id, COUNT(*) AS stale_count')
                ->groupBy('pipeline_stage_id')
                ->pluck('stale_count', 'pipeline_stage_id');

            $stages = PipelineStage::query()
                ->where('pipeline_id', $pipeline->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get(['id', 'name'])
                ->map(fn (PipelineStage $stage) => [
                    'id' => $stage->id,
                    'name' => $stage->name,
                    'open_count' => (int) ($open[$stage->id]->open_count ?? 0),
                    'open_value' => (float) ($open[$stage->id]->open_value ?? 0),
                    'stale_count' => (int) ($stale[$stage->id] ?? 0),
                ])
                ->all();
        }

        $won = $scoped()->where('opportunities.status', 'won')
            ->whereBetween('opportunities.closed_at', [$now->startOfMonth(), $now])
            ->toBase()
            ->selectRaw('COUNT(*) AS won_count, COALESCE(SUM(value), 0) AS won_value')
            ->first();
        $openTotals = $scoped()->where('opportunities.status', 'open')
            ->toBase()
            ->selectRaw('COUNT(*) AS open_count, COALESCE(SUM(value), 0) AS open_value')
            ->first();

        return [
            'pipeline' => $pipeline ? ['id' => $pipeline->id, 'name' => $pipeline->name] : null,
            'stages' => $stages,
            'open_count' => (int) ($openTotals->open_count ?? 0),
            'open_value' => (float) ($openTotals->open_value ?? 0),
            'won_month_count' => (int) ($won->won_count ?? 0),
            'won_month_value' => (float) ($won->won_value ?? 0),
        ];
    }
}

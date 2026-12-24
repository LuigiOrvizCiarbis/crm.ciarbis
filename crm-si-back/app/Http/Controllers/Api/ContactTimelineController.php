<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\LeadQualification;
use App\Models\Message;
use App\Models\Note;
use App\Models\OpportunityStageChange;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ContactTimelineController extends Controller
{
    /** Lo que se devuelve sin `types`: el front actual sabe dibujar estos. */
    private const DEFAULT_TYPES = ['note', 'activity', 'task', 'message', 'stage'];

    /** Con `opportunity_id`: sólo lo de esa oportunidad del contacto (notas, actividades, tareas, su chat y sus etapas). */
    private ?int $opportunityId = null;

    /**
     * Además de los default, los que hay que pedir explícitamente: un cliente
     * que no los conoce los dibujaría como otro tipo (p. ej. un cambio de etapa vacío).
     */
    private const OPT_IN_TYPES = ['ai_qualification'];

    /**
     * Aggregate a chronological activity feed for a contact: notes, tasks,
     * message milestones and opportunity/stage events, ordered newest first.
     */
    public function show(Request $request, Contact $contact): JsonResponse
    {
        $this->authorize('view', $contact);

        $types = $this->requestedTypes($request);

        if ($request->filled('opportunity_id')) {
            $opportunityId = $request->integer('opportunity_id');
            abort_unless($contact->opportunities()->whereKey($opportunityId)->exists(), 422, 'La oportunidad no es de este contacto.');
            $this->opportunityId = $opportunityId;
        }

        $events = collect();

        if (in_array('note', $types, true)) {
            $events = $events->merge($this->noteEvents($contact));
        }

        if (in_array('activity', $types, true)) {
            $events = $events->merge($this->activityEvents($contact));
        }

        if (in_array('task', $types, true)) {
            $events = $events->merge($this->taskEvents($contact, $request));
        }

        if (in_array('message', $types, true)) {
            $events = $events->merge($this->messageEvents($contact));
        }

        if (in_array('stage', $types, true)) {
            $events = $events->merge($this->stageEvents($contact));
        }

        if (in_array('ai_qualification', $types, true)) {
            $events = $events->merge($this->aiQualificationEvents($contact));
        }

        $data = $events
            ->sortByDesc(fn (array $event) => $event['occurred_at'])
            ->values()
            ->all();

        return response()->json(['data' => $data]);
    }

    /**
     * @return list<string>
     */
    private function requestedTypes(Request $request): array
    {
        $raw = trim((string) $request->query('types', ''));

        if ($raw === '') {
            return self::DEFAULT_TYPES;
        }

        $requested = array_filter(array_map('trim', explode(',', $raw)));
        $valid = array_values(array_intersect([...self::DEFAULT_TYPES, ...self::OPT_IN_TYPES], $requested));

        return $valid === [] ? self::DEFAULT_TYPES : $valid;
    }

    private function noteEvents(Contact $contact): Collection
    {
        return $contact->notes()
            ->when($this->opportunityId, fn ($query, $id) => $query->where('opportunity_id', $id))
            ->with('author:id,name,email')
            ->get()
            ->map(fn ($note) => [
                'type' => 'note',
                'id' => "note-{$note->id}",
                'occurred_at' => $note->created_at?->toIso8601String(),
                'body' => $note->body,
                // Siempre "note": las llamadas son actividades desde V5.24.0.
                'kind' => Note::KIND_NOTE,
                'author' => $note->author?->name,
                'opportunity_id' => $note->opportunity_id,
            ]);
    }

    /** Llamadas, reuniones y videollamadas: tipo, cuándo, duración, resultado y comentario. */
    private function activityEvents(Contact $contact): Collection
    {
        return $contact->activities()
            ->when($this->opportunityId, fn ($query, $id) => $query->where('opportunity_id', $id))
            ->with('author:id,name,email')
            ->get()
            ->map(fn (Activity $activity) => [
                'type' => 'activity',
                'id' => "activity-{$activity->id}",
                'occurred_at' => $activity->occurred_at?->toIso8601String(),
                'activity_type' => $activity->type,
                'outcome' => $activity->outcome,
                'duration_minutes' => $activity->duration_minutes,
                'comment' => $activity->comment,
                'author' => $activity->author?->name,
                'opportunity_id' => $activity->opportunity_id,
            ]);
    }

    private function taskEvents(Contact $contact, Request $request): Collection
    {
        $conversationIds = $contact->conversations()->pluck('id')->all();
        // Las tareas agendadas desde el Embudo quedan atadas a la oportunidad, no al contacto.
        $opportunityIds = $contact->opportunities()->pluck('id')->all();

        return Task::query()
            ->visibleTo($request->user())
            ->where('tenant_id', $contact->tenant_id)
            ->where(function ($query) use ($contact, $conversationIds, $opportunityIds) {
                if ($this->opportunityId) {
                    $query->where('opportunity_id', $this->opportunityId);

                    return;
                }
                $query->where('contact_id', $contact->id)
                    ->orWhereIn('conversation_id', $conversationIds)
                    ->orWhereIn('opportunity_id', $opportunityIds);
            })
            ->with(['assignedUser:id,name', 'creator:id,name'])
            ->get()
            ->map(fn ($task) => [
                'type' => 'task',
                'id' => "task-{$task->id}",
                'occurred_at' => $task->created_at?->toIso8601String(),
                'name' => $task->name,
                'task_type' => $task->type?->value,
                'status' => $task->status?->value,
                'deadline' => $task->deadline?->toIso8601String(),
                'assignee' => $task->assignedUser?->name,
                'author' => $task->creator?->name,
            ]);
    }

    private function messageEvents(Contact $contact): Collection
    {
        $conversations = $contact->conversations()
            ->when($this->opportunityId, fn ($query, $id) => $query->whereKey(
                $contact->opportunities()->whereKey($id)->value('conversation_id') ?? 0,
            ))
            ->with('channel:id,name,type')
            ->get();

        return $conversations->flatMap(function ($conversation) {
            $first = Message::query()
                ->where('conversation_id', $conversation->id)
                ->orderBy('created_at')
                ->orderBy('id')
                ->first();

            $last = Message::query()
                ->where('conversation_id', $conversation->id)
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();

            $milestones = collect([$first, $last])
                ->filter()
                ->unique('id');

            return $milestones->map(fn (Message $message) => [
                'type' => 'message',
                'id' => "message-{$message->id}",
                'occurred_at' => $message->created_at?->toIso8601String(),
                'direction' => $message->direction?->value,
                'content' => $message->conversationPreviewContent(),
                'channel' => $conversation->channel?->name,
            ]);
        });
    }

    /**
     * Historial de etapas: cada alta y cada cambio (de → a) con su autor, de
     * opportunity_stage_changes. Las oportunidades de antes de ese registro
     * (sin ninguna fila) muestran su alta con la etapa actual, sin autor.
     */
    private function stageEvents(Contact $contact): Collection
    {
        $opportunities = $contact->opportunities()
            ->when($this->opportunityId, fn ($query, $id) => $query->whereKey($id))
            ->with(['pipelineStage:id,name', 'pipeline:id,name'])
            ->get();

        $changes = OpportunityStageChange::query()
            ->whereIn('opportunity_id', $opportunities->pluck('id'))
            ->with(['fromStage:id,name', 'toStage:id,name', 'changedBy:id,name'])
            ->get();

        $tracked = $changes->pluck('opportunity_id')->unique()->flip();
        $byId = $opportunities->keyBy('id');

        $recorded = $changes->map(function (OpportunityStageChange $change) use ($byId) {
            $opportunity = $byId->get($change->opportunity_id);

            return [
                'type' => 'stage',
                'id' => "stage-change-{$change->id}",
                'occurred_at' => $change->created_at?->toIso8601String(),
                'action' => $change->from_stage_id === null ? 'created' : 'changed',
                'title' => $opportunity?->title,
                'pipeline' => $opportunity?->pipeline?->name,
                'from_stage' => $change->fromStage?->name,
                'to_stage' => $change->toStage?->name,
                'stage' => $change->toStage?->name,
                'status' => $opportunity?->status,
                'author' => $change->changedBy?->name,
                'source' => $change->set_by,
            ];
        });

        $legacy = $opportunities
            ->filter(fn ($opportunity) => ! $tracked->has($opportunity->id))
            ->map(fn ($opportunity) => [
                'type' => 'stage',
                'id' => "opportunity-{$opportunity->id}",
                'occurred_at' => $opportunity->created_at?->toIso8601String(),
                'action' => 'created',
                'title' => $opportunity->title,
                'pipeline' => $opportunity->pipeline?->name,
                'from_stage' => null,
                'to_stage' => $opportunity->pipelineStage?->name,
                'stage' => $opportunity->pipelineStage?->name,
                'status' => $opportunity->status,
                'author' => null,
                'source' => null,
            ]);

        return $recorded->concat($legacy->values());
    }

    /**
     * Lo que hizo el calificador de IA y lo que la gente resolvió sobre sus
     * sugerencias, cada uno con el motivo y la cita que lo justifican.
     */
    private function aiQualificationEvents(Contact $contact): Collection
    {
        return LeadQualification::query()
            ->with(['fromStage:id,name', 'toStage:id,name', 'reviewer:id,name', 'opportunity:id,title'])
            ->whereIn('opportunity_id', $contact->opportunities()->select('id'))
            ->where(fn ($query) => $query
                ->where('outcome', LeadQualification::OUTCOME_MOVED)
                ->orWhereIn('suggestion_status', [LeadQualification::SUGGESTION_ACCEPTED, LeadQualification::SUGGESTION_REJECTED]))
            ->latest('id')
            ->limit(100)
            ->get()
            ->map(fn (LeadQualification $qualification) => [
                'type' => 'ai_qualification',
                'id' => "lead-qualification-{$qualification->id}",
                'occurred_at' => ($qualification->reviewed_at ?? $qualification->created_at)?->toIso8601String(),
                'action' => $qualification->outcome === LeadQualification::OUTCOME_MOVED ? 'moved' : $qualification->suggestion_status,
                'title' => $qualification->opportunity?->title,
                'from_stage' => $qualification->fromStage?->name,
                'to_stage' => $qualification->toStage?->name,
                'reason' => $qualification->reason,
                'evidence' => $qualification->evidence,
                'reviewer' => $qualification->reviewer?->name,
                'corrected' => $qualification->corrected_at !== null,
            ]);
    }
}

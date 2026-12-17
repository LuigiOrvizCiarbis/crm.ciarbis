<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\LeadQualification;
use App\Models\Message;
use App\Models\Task;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class ContactTimelineController extends Controller
{
    /** Lo que se devuelve sin `types`: el front actual sabe dibujar estos. */
    private const DEFAULT_TYPES = ['note', 'task', 'message', 'stage'];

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

        $events = collect();

        if (in_array('note', $types, true)) {
            $events = $events->merge($this->noteEvents($contact));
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
            ->with('author:id,name,email')
            ->get()
            ->map(fn ($note) => [
                'type' => 'note',
                'id' => "note-{$note->id}",
                'occurred_at' => $note->created_at?->toIso8601String(),
                'body' => $note->body,
                'author' => $note->author?->name,
            ]);
    }

    private function taskEvents(Contact $contact, Request $request): Collection
    {
        $conversationIds = $contact->conversations()->pluck('id')->all();

        return Task::query()
            ->visibleTo($request->user())
            ->where('tenant_id', $contact->tenant_id)
            ->where(function ($query) use ($contact, $conversationIds) {
                $query->where('contact_id', $contact->id)
                    ->orWhereIn('conversation_id', $conversationIds);
            })
            ->with('assignedUser:id,name')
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
            ]);
    }

    private function messageEvents(Contact $contact): Collection
    {
        $conversations = $contact->conversations()->with('channel:id,name,type')->get();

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

    private function stageEvents(Contact $contact): Collection
    {
        return $contact->opportunities()
            ->with('pipelineStage:id,name')
            ->get()
            ->map(fn ($opportunity) => [
                'type' => 'stage',
                'id' => "opportunity-{$opportunity->id}",
                'occurred_at' => ($opportunity->last_activity_at ?? $opportunity->created_at)?->toIso8601String(),
                'title' => $opportunity->title,
                'stage' => $opportunity->pipelineStage?->name,
                'status' => $opportunity->status,
            ]);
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

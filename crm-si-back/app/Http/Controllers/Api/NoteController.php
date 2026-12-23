<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreNoteRequest;
use App\Models\Activity;
use App\Models\Note;
use App\Services\ActivityOpportunityLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NoteController extends Controller
{
    private const EAGER_LOAD = [
        'author:id,name,email',
    ];

    public function index(Request $request): JsonResponse
    {
        $query = Note::query()
            ->visibleTo($request->user())
            ->with(self::EAGER_LOAD)
            ->latest('created_at')
            ->latest('id');

        if ($request->filled('contact_id')) {
            $query->where('contact_id', $request->integer('contact_id'));
        }

        if ($request->filled('conversation_id')) {
            $query->where('conversation_id', $request->integer('conversation_id'));
        }

        if ($request->filled('opportunity_id')) {
            $query->where('opportunity_id', $request->integer('opportunity_id'));
        }

        $notes = $query->paginate((int) $request->query('per_page', 100));

        return response()->json([
            'data' => $notes->items(),
            'meta' => [
                'total' => $notes->total(),
                'current_page' => $notes->currentPage(),
                'last_page' => $notes->lastPage(),
            ],
        ]);
    }

    public function store(StoreNoteRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $link = ActivityOpportunityLink::resolve($user->tenant_id, $validated);

        // Un cliente viejo que todavía manda kind=call: ya no es una nota, es una actividad.
        if (($validated['kind'] ?? Note::KIND_NOTE) === Note::KIND_CALL) {
            $activity = Activity::create([
                ...$link,
                'type' => Activity::TYPE_CALL,
                'occurred_at' => now(),
                'comment' => $validated['body'],
                'created_by' => $user->id,
            ]);

            return response()->json(['data' => $activity->load('author:id,name,email')], 201);
        }

        $note = Note::create([
            ...$validated,
            ...$link,
            'kind' => Note::KIND_NOTE,
            'created_by' => $user->id,
        ]);

        $note->load(self::EAGER_LOAD);

        return response()->json(['data' => $note], 201);
    }

    public function destroy(Request $request, Note $note): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            (int) $note->created_by === (int) $user->id || $user->isTenantOwner(),
            403,
        );

        $note->delete();

        return response()->json(['message' => 'Nota eliminada']);
    }
}

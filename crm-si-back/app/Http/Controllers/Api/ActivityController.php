<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreActivityRequest;
use App\Models\Activity;
use App\Services\ActivityOpportunityLink;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Llamadas, reuniones y videollamadas registradas. Las notas siguen en NoteController.
 */
class ActivityController extends Controller
{
    private const EAGER_LOAD = ['author:id,name,email'];

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'contact_id' => ['sometimes', 'integer'],
            'opportunity_id' => ['sometimes', 'integer'],
            'type' => ['sometimes', Rule::in(Activity::TYPES)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $query = Activity::query()
            ->visibleTo($request->user())
            ->with(self::EAGER_LOAD)
            ->latest('occurred_at')
            ->latest('id');

        foreach (['contact_id', 'opportunity_id', 'type'] as $filter) {
            if (isset($validated[$filter])) {
                $query->where($filter, $validated[$filter]);
            }
        }

        $activities = $query->paginate((int) ($validated['per_page'] ?? 100));

        return response()->json([
            'data' => $activities->items(),
            'meta' => [
                'total' => $activities->total(),
                'current_page' => $activities->currentPage(),
                'last_page' => $activities->lastPage(),
            ],
        ]);
    }

    public function store(StoreActivityRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();

        $activity = Activity::create([
            ...$validated,
            ...ActivityOpportunityLink::resolve($user->tenant_id, $validated),
            // El front manda ISO en UTC ("…Z"); la columna guarda hora de la app sin zona.
            'occurred_at' => isset($validated['occurred_at'])
                ? CarbonImmutable::parse($validated['occurred_at'])->setTimezone(config('app.timezone'))
                : now(),
            'comment' => isset($validated['comment']) && trim($validated['comment']) !== '' ? trim($validated['comment']) : null,
            'created_by' => $user->id,
        ]);

        $activity->load(self::EAGER_LOAD);

        return response()->json(['data' => $activity], 201);
    }

    public function destroy(Request $request, Activity $activity): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            (int) $activity->created_by === (int) $user->id || $user->isTenantOwner(),
            403,
        );

        $activity->delete();

        return response()->json(['message' => 'Actividad eliminada']);
    }

    /**
     * Base para Métricas: cantidad por vendedor, tipo y resultado en un período
     * (por defecto, los últimos 30 días). Respeta lo que cada usuario puede ver.
     */
    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date'],
            'type' => ['sometimes', Rule::in(Activity::TYPES)],
            'user_id' => ['sometimes', 'integer'],
        ]);

        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to'])->endOfDay() : CarbonImmutable::now();
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from'])->startOfDay() : $to->subDays(30)->startOfDay();

        $query = Activity::query()
            ->visibleTo($request->user())
            ->whereBetween('occurred_at', [$from, $to]);

        if (isset($validated['type'])) {
            $query->where('type', $validated['type']);
        }
        if (isset($validated['user_id'])) {
            $query->where('created_by', $validated['user_id']);
        }

        $rows = $query
            ->select('created_by', 'type', 'outcome', DB::raw('COUNT(*) as total'), DB::raw('SUM(COALESCE(duration_minutes, 0)) as minutes'))
            ->groupBy('created_by', 'type', 'outcome')
            ->orderBy('created_by')
            ->orderBy('type')
            ->get()
            ->map(fn ($row) => [
                'user_id' => $row->created_by !== null ? (int) $row->created_by : null,
                'type' => $row->type,
                'outcome' => $row->outcome,
                'total' => (int) $row->total,
                'minutes' => (int) $row->minutes,
            ]);

        return response()->json([
            'data' => $rows,
            'meta' => [
                'from' => $from->toIso8601String(),
                'to' => $to->toIso8601String(),
                'types' => Activity::TYPES,
                'outcomes' => Activity::OUTCOMES,
            ],
        ]);
    }
}

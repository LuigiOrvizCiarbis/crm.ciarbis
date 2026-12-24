<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Product;
use App\Models\User;
use App\Services\OpportunityBoard;
use App\Support\ReportPeriod;
use App\Support\BranchRuleResolver;
use App\Support\ContactOriginFilter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\JsonResponse;

class OpportunityController extends Controller
{
    private const EAGER_LOAD = [
        'contact:id,name,phone,email,source,avatar_path',
        'conversation:id,contact_id,channel_id,last_message_content,last_message_at',
        'conversation.channel:id,name,type',
        'pipelineStage:id,name,sort_order,is_default',
        'pipeline:id,name,is_default',
        'metaPurchaseEvent:id,opportunity_id,status,error,sent_at',
        'pendingAiSuggestion:id,opportunity_id,to_stage_id,reason,evidence,evidence_source,confidence,suggest_reason,suggestion_status,created_at',
        'pendingAiSuggestion.toStage:id,name,outcome',
    ];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Opportunity::class);

        $user = $request->user();

        $query = Opportunity::query()
            ->with(self::EAGER_LOAD)
            ->visibleTo($user)
            ->orderByDesc('last_activity_at')
            ->orderByDesc('updated_at');

        if ($request->filled('contact_id')) {
            $query->where('contact_id', $request->integer('contact_id'));
        }

        if ($request->filled('pipeline_id')) {
            $query->where('pipeline_id', $request->integer('pipeline_id'));
        }

        if ($request->filled('conversation_id')) {
            $query->where('conversation_id', $request->integer('conversation_id'));
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        if ($request->filled('branch_id') && ($user->isTenantOwner() || $user->can('branches.view_all'))) {
            $query->where('branch_id', (int) $request->query('branch_id'));
        }

        $opportunities = $query->paginate((int) $request->query('per_page', 100));

        return response()->json([
            'data' => $opportunities->items(),
            'meta' => [
                'total' => $opportunities->total(),
                'current_page' => $opportunities->currentPage(),
                'last_page' => $opportunities->lastPage(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorize('create', Opportunity::class);
        $validated = $request->validate($this->rules($request));
        $contact = Contact::findOrFail($validated['contact_id']);
        $conversation = $this->resolveConversation($validated, $contact->id);
        $requestedStage = $this->resolveStage($validated);
        $pipeline = $this->resolvePipeline($validated, $requestedStage);
        $stage = $requestedStage ?? $pipeline->entryStage();
        if ($stage && (int) $stage->pipeline_id !== (int) $pipeline->id) {
            abort(422, 'La etapa no pertenece al pipeline indicado');
        }
        $assignedUser = $this->resolveAssignedUser($validated);

        $payload = [
            'contact_id' => $contact->id,
            'conversation_id' => $conversation?->id,
            'pipeline_stage_id' => $stage?->id,
            'pipeline_id' => $pipeline->id,
            'assigned_to' => $assignedUser?->id,
            'title' => $validated['title'] ?? ('Oportunidad - '.$contact->name),
            'status' => $validated['status'] ?? 'open',
            'source_type' => $conversation ? 'conversation' : ($validated['source_type'] ?? 'manual'),
            'value' => $validated['value'] ?? null,
            'currency' => $validated['currency'] ?? Opportunity::DEFAULT_CURRENCY,
            ...$this->productAttributes($validated),
            'notes' => $validated['notes'] ?? null,
            'last_activity_at' => $validated['last_activity_at'] ?? ($conversation?->last_message_at ?? now()),
        ];

        if (array_key_exists('branch_id', $validated)) {
            $payload['branch_id'] = $validated['branch_id'];
        }

        $opportunity = Opportunity::create($payload);

        $opportunity->load(self::EAGER_LOAD);

        return response()->json(['data' => $opportunity], 201);
    }

    public function show($id): JsonResponse
    {
        $opportunity = Opportunity::with(self::EAGER_LOAD)->findOrFail($id);
        $this->authorize('view', $opportunity);

        return response()->json(['data' => $opportunity]);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);
        $this->authorize('update', $opportunity);
        $validated = $request->validate($this->rules($request, $opportunity));

        $contactId = $validated['contact_id'] ?? $opportunity->contact_id;

        if (array_key_exists('contact_id', $validated)) {
            $contact = Contact::findOrFail($validated['contact_id']);
            $opportunity->contact()->associate($contact);
        }

        if (array_key_exists('conversation_id', $validated)) {
            $conversation = $this->resolveConversation($validated, (int) $contactId);
            $opportunity->conversation()->associate($conversation);

            if ($conversation) {
                $opportunity->source_type = 'conversation';
            }
        }

        if (array_key_exists('pipeline_stage_id', $validated)) {
            $stage = $this->resolveStage($validated);
            if ($stage && isset($validated['pipeline_id']) && (int) $stage->pipeline_id !== (int) $validated['pipeline_id']) {
                abort(422, 'La etapa no pertenece al pipeline indicado');
            }
            $opportunity->pipelineStage()->associate($stage);
        }

        if (array_key_exists('pipeline_id', $validated)) {
            $pipeline = $this->resolvePipeline($validated, $this->resolveStage($validated));
            $opportunity->pipeline()->associate($pipeline);
            if (! array_key_exists('pipeline_stage_id', $validated)) {
                $opportunity->pipelineStage()->associate($pipeline->entryStage());
            }
        }

        if (array_key_exists('assigned_to', $validated)) {
            $opportunity->assignedUser()->associate($this->resolveAssignedUser($validated));
        }

        $opportunity->fill(collect($validated)->except(['contact_id', 'conversation_id', 'pipeline_stage_id', 'assigned_to', 'product_id', 'product_name'])->all());
        if (array_key_exists('product_id', $validated) || array_key_exists('product_name', $validated)) {
            $opportunity->fill($this->productAttributes($validated));
        }
        $opportunity->save();

        $opportunity->load(self::EAGER_LOAD);

        return response()->json(['data' => $opportunity]);
    }

    public function destroy($id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);
        $this->authorize('delete', $opportunity);
        $opportunity->delete();

        return response()->json(['message' => 'Oportunidad eliminada']);
    }

    public function updateStage(Request $request, $id): JsonResponse
    {
        $opportunity = Opportunity::findOrFail($id);
        $this->authorize('changeStage', $opportunity);

        $validated = $request->validate([
            'pipeline_id' => ['sometimes', 'integer', Rule::exists('pipelines', 'id')->where(fn ($query) => $query->where('tenant_id', $request->user()->tenant_id))],
            'pipeline_stage_id' => [
                'required',
                'integer',
                Rule::exists('pipeline_stages', 'id')->where(fn ($query) => $query->where('tenant_id', $request->user()->tenant_id)),
            ],
            // Monto cargado al mover a una etapa Ganado: entra en el mismo guardado
            // para que la venta que se informa a Meta ya lo lleve.
            'value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', Rule::in(Opportunity::CURRENCIES)],
            // Qué compra ("Depto 2 amb. Güemes"): se carga junto con el monto.
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if (array_key_exists('value', $validated) || array_key_exists('currency', $validated) || array_key_exists('title', $validated)) {
            $this->authorize('update', $opportunity);
        }
        if (array_key_exists('title', $validated)) {
            $validated['title'] = trim((string) $validated['title']);
            if ($validated['title'] === '') {
                unset($validated['title']);
            }
        }

        $stage = $this->resolveStage($validated);
        $pipeline = $this->resolvePipeline($validated, $stage);
        if ((int) $stage->pipeline_id !== (int) $pipeline->id) {
            abort(422, 'La etapa destino no pertenece al pipeline indicado');
        }

        $opportunity->update([
            'pipeline_id' => $pipeline->id,
            'pipeline_stage_id' => $stage->id,
            ...array_intersect_key($validated, ['value' => true, 'currency' => true, 'title' => true]),
        ]);

        $opportunity->load(self::EAGER_LOAD);

        return response()->json(['data' => $opportunity]);
    }

    public function summary(Request $request): JsonResponse
    {
        $this->authorize('viewSummary', Opportunity::class);

        $user = $request->user();
        $base = Opportunity::query()->visibleTo($user);

        if ($request->filled('pipeline_id')) {
            $base->where('pipeline_id', $request->integer('pipeline_id'));
        }

        $total = (clone $base)->count();
        $pipelineValue = (float) (clone $base)->sum('value');
        $wonValue = (float) (clone $base)->where('status', 'won')->sum('value');
        $wonCount = (clone $base)->where('status', 'won')->count();
        $weightedValue = $total > 0 ? $pipelineValue * ($wonCount / max($total, 1)) : 0.0;
        $avgValue = $total > 0 ? $pipelineValue / $total : 0.0;

        return response()->json([
            'total_opportunities' => $total,
            'pipeline_value' => round($pipelineValue, 2),
            'weighted_value' => round($weightedValue, 2),
            'avg_value' => round($avgValue, 2),
            'won_value' => round($wonValue, 2),
            'won_count' => $wonCount,
        ]);
    }

    /** Columnas del tablero con su total real y las primeras tarjetas de cada una. */
    public function board(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Opportunity::class);

        $board = $this->boardFor($request);
        $columns = $board->columns($request->integer('per_column', 25));

        return response()->json(['data' => [
            'columns' => $columns,
            'summary' => [
                'total' => array_sum(array_column($columns, 'total')),
                'value_sum' => round(array_sum(array_column($columns, 'value_sum')), 2),
                'value_by_currency' => collect(Opportunity::CURRENCIES)
                    ->mapWithKeys(fn (string $currency) => [$currency => round(array_sum(array_map(
                        fn (array $column) => $column['value_by_currency'][$currency] ?? 0,
                        $columns,
                    )), 2)])
                    ->all(),
                // Promedio por moneda entre las que tienen valor (sin valor no bajan el promedio).
                'value_avg_by_currency' => collect(Opportunity::CURRENCIES)
                    ->mapWithKeys(function (string $currency) use ($columns) {
                        $sum = array_sum(array_map(fn (array $column) => $column['value_by_currency'][$currency] ?? 0, $columns));
                        $count = array_sum(array_map(fn (array $column) => $column['valued_by_currency'][$currency] ?? 0, $columns));

                        return [$currency => $count > 0 ? round($sum / $count, 2) : 0.0];
                    })
                    ->all(),
            ],
            'value_bounds' => $this->valueBounds($request),
        ]]);
    }

    /** Las tarjetas siguientes de una columna (0 = "Sin asignar"). */
    public function boardColumn(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Opportunity::class);

        $validated = $request->validate([
            'stage_id' => ['required', 'integer', 'min:0'],
            'offset' => ['required', 'integer', 'min:0'],
        ]);

        $opportunities = $this->boardFor($request)
            ->column((int) $validated['stage_id'], (int) $validated['offset'], $request->integer('per_column', 25));

        return response()->json(['data' => $opportunities]);
    }

    /**
     * Mínimo y máximo reales del valor por moneda en el embudo (sin los filtros
     * del encabezado), para que el rango del filtro de valor sea coherente con
     * lo que hay cargado.
     *
     * Los cuartiles (25, 50 y 75 %) arman los atajos del filtro: cada tenant
     * maneja montos muy distintos, así que los cortes salen de sus datos.
     *
     * @return array<string, array{min: float, max: float, count: int, avg: float, quantiles: list<float>}>
     */
    private function valueBounds(Request $request): array
    {
        $values = Opportunity::query()
            ->visibleTo($request->user())
            ->where('opportunities.pipeline_id', $request->integer('pipeline_id'))
            ->where('opportunities.status', '!=', 'archived')
            ->whereNotNull('opportunities.value')
            ->where('opportunities.value', '>', 0)
            ->toBase()
            ->reorder()
            ->select(['opportunities.currency', 'opportunities.value'])
            ->get()
            ->groupBy('currency')
            ->map(fn ($rows) => $rows->pluck('value')->map(fn ($value) => (float) $value)->sort()->values());

        return collect(Opportunity::CURRENCIES)->mapWithKeys(function (string $currency) use ($values) {
            $sorted = $values->get($currency, collect());
            $count = $sorted->count();

            return [$currency => [
                'min' => (float) ($sorted->first() ?? 0),
                'max' => (float) ($sorted->last() ?? 0),
                'count' => $count,
                'avg' => $count > 0 ? round($sorted->avg(), 2) : 0.0,
                'quantiles' => $count > 0 ? array_map(fn (float $q) => self::quantile($sorted, $q), [0.25, 0.5, 0.75]) : [],
            ]];
        })->all();
    }

    /** Cuantil con interpolación lineal sobre valores ya ordenados. */
    private static function quantile(\Illuminate\Support\Collection $sorted, float $q): float
    {
        $position = ($sorted->count() - 1) * $q;
        $low = (int) floor($position);
        $high = (int) ceil($position);
        $value = $sorted[$low] + ($sorted[$high] - $sorted[$low]) * ($position - $low);

        return round($value, 2);
    }

    private function boardFor(Request $request): OpportunityBoard
    {
        $user = $request->user();
        $validated = $request->validate([
            'pipeline_id' => ['required', 'integer', Rule::exists('pipelines', 'id')->where(fn ($query) => $query->where('tenant_id', $user->tenant_id))],
            'per_column' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'channel' => ['sometimes', Rule::in(['all', 'whatsapp', 'instagram', 'facebook', 'manual'])],
            'assignee' => ['sometimes', 'string', 'regex:/^(all|none|\d+)$/'],
            'status' => ['sometimes', Rule::in(['all', 'open', 'won', 'lost', 'archived'])],
            'value' => ['sometimes', Rule::in(['all', 'low', 'medium', 'high'])],
            // Canales sueltos, como en Chats: "1,4,7". Pisa a `channel`.
            'channel_ids' => ['sometimes', 'nullable', 'string', 'regex:/^\d+(,\d+)*$/'],
            'currency' => ['sometimes', Rule::in(['all', ...Opportunity::CURRENCIES])],
            'value_min' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'value_max' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // Rango por moneda: con "Ambas" cada moneda filtra sólo lo suyo.
            'value_min_ars' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'value_max_ars' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'value_min_usd' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'value_max_usd' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // Selector estándar de Períodos (ReportPeriod) y, por clientes viejos, las claves V5.11.
            'period' => ['sometimes', Rule::in(['all', ...OpportunityBoard::PERIODS, ...ReportPeriod::PAST])],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            // Origen del contacto de la oportunidad (canal o manual), igual que en Contactos.
            'origin_types' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z]+(,[a-z]+)*$/'],
            'origin_channels' => ['sometimes', 'nullable', 'string', 'regex:/^\d+(,\d+)*$/'],
            'origins' => ['sometimes', 'nullable', 'string', 'regex:/^\d+(,\d+)*$/'],
        ]);

        $pipelineId = (int) $validated['pipeline_id'];
        $base = Opportunity::query()
            ->with(self::EAGER_LOAD)
            ->visibleTo($user)
            ->where('opportunities.pipeline_id', $pipelineId);

        if ($request->filled('branch_id') && ($user->isTenantOwner() || $user->can('branches.view_all'))) {
            $base->where('opportunities.branch_id', (int) $request->query('branch_id'));
        }

        OpportunityBoard::applyFilters($base, $validated);

        if (ContactOriginFilter::isActive($validated)) {
            $base->whereHas('contact', fn ($contacts) => ContactOriginFilter::apply($contacts, $validated));
        }

        $stageIds = PipelineStage::where('pipeline_id', $pipelineId)->orderBy('sort_order')->pluck('id');

        return new OpportunityBoard($base, $stageIds);
    }

    private function rules(Request $request, ?Opportunity $opportunity = null): array
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;
        $sometimes = $opportunity ? ['sometimes'] : ['required'];

        return [
            'contact_id' => [...$sometimes, 'integer', Rule::exists('contacts', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'pipeline_id' => [$opportunity ? 'sometimes' : 'nullable', 'integer', Rule::exists('pipelines', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'conversation_id' => ['nullable', 'integer', Rule::exists('conversations', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'pipeline_stage_id' => ['nullable', 'integer', Rule::exists('pipeline_stages', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'assigned_to' => ['nullable', 'integer', Rule::exists('users', 'id')->where(fn ($query) => $query->whereIn('id', DB::table('tenant_memberships')->select('user_id')->where('tenant_id', $tenantId)->whereNull('removed_at')))],
            'title' => [$opportunity ? 'sometimes' : 'nullable', 'string', 'max:255'],
            'status' => [$opportunity ? 'sometimes' : 'nullable', Rule::in(['open', 'won', 'lost', 'archived'])],
            'source_type' => [$opportunity ? 'sometimes' : 'nullable', Rule::in(['manual', 'conversation'])],
            'value' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', Rule::in(Opportunity::CURRENCIES)],
            // Producto: del catálogo (product_id) o texto libre (product_name).
            'product_id' => ['nullable', 'integer', Rule::exists('products', 'id')->where(fn ($query) => $query->where('tenant_id', $tenantId))],
            'product_name' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string'],
            'last_activity_at' => ['nullable', 'date'],
            'branch_id' => BranchRuleResolver::rulesFor(
                $user,
                __('No tienes permiso para asignar oportunidades a esa sucursal.')
            ),
        ];
    }

    /**
     * Producto elegido del catálogo (se copia su nombre si no vino uno) o texto
     * libre (sin product_id). Vacío limpia los dos.
     *
     * @return array{product_id: int|null, product_name: string|null}
     */
    private function productAttributes(array $validated): array
    {
        $productId = isset($validated['product_id']) ? (int) $validated['product_id'] : null;
        $name = trim((string) ($validated['product_name'] ?? ''));

        if ($productId !== null && $name === '') {
            $name = (string) Product::whereKey($productId)->value('name');
        }

        return [
            'product_id' => $productId,
            'product_name' => $name !== '' ? $name : null,
        ];
    }

    private function resolveConversation(array $validated, int $contactId): ?Conversation
    {
        if (! array_key_exists('conversation_id', $validated) || is_null($validated['conversation_id'])) {
            return null;
        }

        $conversation = Conversation::findOrFail($validated['conversation_id']);

        if ((int) $conversation->contact_id !== $contactId) {
            abort(422, 'La conversación no pertenece al contacto indicado');
        }

        return $conversation;
    }

    private function resolveStage(array $validated): ?PipelineStage
    {
        if (! array_key_exists('pipeline_stage_id', $validated) || is_null($validated['pipeline_stage_id'])) {
            return null;
        }

        return PipelineStage::findOrFail($validated['pipeline_stage_id']);
    }

    private function resolvePipeline(array $validated, ?PipelineStage $stage = null): Pipeline
    {
        if (isset($validated['pipeline_id'])) {
            return Pipeline::findOrFail($validated['pipeline_id']);
        }

        if ($stage) {
            return $stage->pipeline;
        }

        return Pipeline::where('is_default', true)->firstOrFail();
    }

    private function resolveAssignedUser(array $validated): ?User
    {
        if (! array_key_exists('assigned_to', $validated) || is_null($validated['assigned_to'])) {
            return null;
        }

        return User::withoutGlobalScopes()->whereKey($validated['assigned_to'])
            ->whereHas('memberships', fn ($query) => $query->where('tenant_id', request()->user()->tenant_id)->whereNull('removed_at'))
            ->firstOrFail();
    }
}

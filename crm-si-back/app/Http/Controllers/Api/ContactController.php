<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContactFieldType;
use App\Enums\ContactType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ImportContactsRequest;
use App\Http\Resources\ContactResource;
use App\Models\BillingConfig;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use App\Rules\ValidContactCustomData;
use App\Services\BulkContactStageService;
use App\Services\ContactImportService;
use App\Services\ContactTypeService;
use App\Support\BranchRuleResolver;
use App\Support\ContactCustomDataNormalizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContactController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Contact::class);

        $user = $request->user();

        $q = $this->filteredContacts($request)
            ->with([
                'tags',
                'conversations' => fn ($c) => $c->latest('last_message_at')->limit(1),
                'opportunities' => fn ($o) => $o->listedFor($user)
                    ->with(['pipelineStage:id,name,color,outcome', 'pipeline:id,name'])
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id'),
            ]);

        $this->applyStageFilter($q, $request);

        $sortBy = (string) $request->query('sort_by', 'updated_at');
        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $sortableColumns = ['name', 'phone', 'email', 'source', 'created_at', 'updated_at'];

        // Las columnas custom llegan como `custom:<key>`. La key se valida
        // contra los campos del tenant antes de tocar el SQL: nunca se
        // interpola, pero una key inexistente ordenaría por un JSON vacío y
        // devolvería el listado en orden arbitrario en vez de fallar visible.
        $customSortKey = str_starts_with($sortBy, 'custom:') ? substr($sortBy, 7) : null;
        $customSortField = $customSortKey !== null
            ? ContactField::forCurrentTenant()->firstWhere('key', $customSortKey)
            : null;

        if ($customSortField !== null) {
            $q->orderByCustomField($customSortField->key, $customSortField->type, $sortDir);
        } else {
            if (! in_array($sortBy, $sortableColumns, true)) {
                // Se descarta también la dirección pedida: era para otra columna,
                // y conservarla dejaba el fallback en `updated_at asc`, o sea los
                // contactos más viejos primero.
                $sortBy = 'updated_at';
                $sortDir = 'desc';
            }
            $q->orderBy($sortBy, $sortDir);
        }

        $contacts = $q->paginate(
            (int) $request->query('per_page', 20)
        );

        return response()->json([
            'data' => ContactResource::collection($contacts->getCollection()),
            'meta' => [
                'total' => $contacts->total(),
                'current_page' => $contacts->currentPage(),
                'last_page' => $contacts->lastPage(),
                'per_page' => $contacts->perPage(),
                'from' => $contacts->firstItem(),
                'to' => $contacts->lastItem(),
            ],
        ]);
    }

    /**
     * Contactos distintos por etapa (más `none`: sin oportunidad listada) sobre
     * el mismo universo filtrado que index, ignorando el propio filtro `stages`.
     */
    public function stageCounts(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);

        $user = $request->user();

        $counts = Opportunity::query()->listedFor($user)
            ->whereNotNull('pipeline_stage_id')
            ->whereIn('contact_id', $this->filteredContacts($request)->select('contacts.id'))
            ->groupBy('pipeline_stage_id')
            ->selectRaw('pipeline_stage_id, COUNT(DISTINCT contact_id) AS total')
            ->pluck('total', 'pipeline_stage_id')
            ->map(fn ($total) => (int) $total)
            ->all();

        $counts['none'] = $this->filteredContacts($request)
            ->whereDoesntHave('opportunities', fn ($o) => $o->listedFor($user))
            ->count();

        return response()->json(['data' => $counts]);
    }

    /**
     * Contactos visibles para el usuario con los filtros del listado aplicados
     * (todos salvo `stages` y el orden), compartido por index y stageCounts.
     */
    private function filteredContacts(Request $request): Builder
    {
        $user = $request->user();
        $search = trim($request->query('search', ''));

        $q = Contact::query()->visibleTo($user);

        if ($search !== '') {
            $q->where(function ($w) use ($search) {
                $w->whereLike('name', "%$search%", caseSensitive: false)
                    ->orWhereLike('phone', "%$search%", caseSensitive: false);
            });
        }

        if ($request->filled('source')) {
            $q->where('source', $request->query('source'));
        }

        // `contact_types=lead,customer`: valores desconocidos se descartan.
        $contactTypes = array_values(array_filter(array_map(
            fn (string $token) => ContactType::tryFrom(trim($token))?->value,
            explode(',', (string) $request->query('contact_types', '')),
        )));
        if ($contactTypes !== []) {
            $q->whereIn('contact_type', $contactTypes);
        }

        if ($request->filled('branch_id') && ($user->isTenantOwner() || $user->can('branches.view_all'))) {
            $q->where('branch_id', (int) $request->query('branch_id'));
        }

        if ($request->filled('tags')) {
            $q->withTagSlugs($this->parseTagSlugs((string) $request->query('tags')));
        }

        $this->applyCustomFieldFilters($q, $request);

        // Un contacto cuenta como cliente con ciclo de cobranza activo cuando
        // tiene el campo de estado cargado con alguno de los valores que el
        // motor entiende (BillingConfig::STATUSES). No hay flag ni tabla
        // aparte: la "calificación" ocurre al cargarle ese campo, sea a mano
        // o por webhook. Sin config habilitada el filtro no aplica — el front
        // tampoco ofrece el control en ese caso.
        if ($request->query('billing') === 'clients') {
            $billingConfig = BillingConfig::where('tenant_id', $user->tenant_id)
                ->where('enabled', true)
                ->first();

            if ($billingConfig) {
                $q->where(function ($w) use ($billingConfig) {
                    foreach (BillingConfig::STATUSES as $status) {
                        $w->orWhereRaw('custom_data ->> ? = ?', [$billingConfig->status_field_key, $status]);
                    }
                });
            }
        }

        return $q;
    }

    /**
     * `stages=<id>,<id>,none`: el contacto tiene alguna oportunidad listada en
     * esas etapas, o (con `none`) no tiene ninguna. Ids ajenos no matchean nada.
     */
    private function applyStageFilter(Builder $q, Request $request): void
    {
        $tokens = array_filter(
            array_map('trim', explode(',', (string) $request->query('stages', ''))),
            fn (string $token) => $token !== '',
        );
        if ($tokens === []) {
            return;
        }

        $user = $request->user();
        $includeNone = in_array('none', $tokens, true);
        $stageIds = array_values(array_map('intval', array_filter($tokens, 'ctype_digit')));

        $q->where(function (Builder $w) use ($stageIds, $includeNone, $user) {
            $w->whereRaw('1 = 0');
            if ($stageIds !== []) {
                $w->orWhereHas('opportunities', fn ($o) => $o->listedFor($user)
                    ->whereIn('pipeline_stage_id', $stageIds));
            }
            if ($includeNone) {
                $w->orWhereDoesntHave('opportunities', fn ($o) => $o->listedFor($user));
            }
        });
    }

    public function summary(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);

        $user = $request->user();
        $monthAgo = now()->subDays(30);

        $base = fn () => Contact::query()->visibleTo($user);

        $total = $base()->count();
        $newThisMonth = $base()
            ->where('created_at', '>=', $monthAgo)
            ->count();

        $activeLeads = $base()
            ->whereHas('conversations', fn ($q) => $q->where('status', 'open'))
            ->count();

        $qualified = $base()
            ->whereHas('opportunities', fn ($q) => $q->whereIn('status', ['won', 'open'])->whereNotNull('pipeline_stage_id'))
            ->count();

        $customers = $base()->where('contact_type', ContactType::Customer)->count();

        // Misma ventana de 30 días que new_this_month. Sin "Cliente desde" no cuenta.
        $newCustomers = $base()
            ->where('contact_type', ContactType::Customer)
            ->where('customer_since', '>=', $monthAgo->toDateString())
            ->count();

        // "Otro" (proveedores, colegas) no es un cliente potencial: no entra en la base de la conversión.
        $prospects = $base()->whereIn('contact_type', [ContactType::Lead, ContactType::Customer])->count();
        $conversionRate = $prospects > 0 ? round(($customers / $prospects) * 100, 1) : 0.0;

        return response()->json([
            'total_contacts' => $total,
            'new_this_month' => $newThisMonth,
            'active_leads' => $activeLeads,
            'qualified' => $qualified,
            'customers' => $customers,
            'new_customers_this_month' => $newCustomers,
            'conversion_rate' => $conversionRate,
            ...$this->billingSummary($user),
        ]);
    }

    /**
     * Buckets de cobranzas (al_dia / por_vencer / vencido) para las tarjetas
     * de /contactos. Si el tenant no tiene billing_configs o está
     * deshabilitado, no se emite ninguna clave: el front no muestra las
     * tarjetas en vez de mostrarlas en 0 (que confundiría "no configurado"
     * con "todo al día").
     *
     * "Por vencer" es una ventana fija de 7 días — mismo horizonte que el
     * ejemplo de filtro de la Fase 1 ("vence esta semana"). El plan no
     * define ese número para los KPIs; se ancla al único precedente que da.
     *
     * @return array<string, int>
     */
    private function billingSummary(User $user): array
    {
        $config = BillingConfig::where('tenant_id', $user->tenant_id)
            ->where('enabled', true)
            ->first();

        if (! $config) {
            return [];
        }

        $today = now($config->timezone)->format('Y-m-d');
        $weekOut = now($config->timezone)->addDays(7)->format('Y-m-d');

        $base = fn () => Contact::query()->visibleTo($user);

        $alDia = $base()
            ->whereCustomField($config->status_field_key, 'al_dia')
            ->count();

        $unpaidStatuses = fn ($q) => $q->where(function ($w) use ($config) {
            $w->whereRaw('custom_data ->> ? = ?', [$config->status_field_key, 'impago'])
                ->orWhereRaw('custom_data ->> ? = ?', [$config->status_field_key, 'en_prueba']);
        });

        $porVencer = $base()
            ->tap($unpaidStatuses)
            ->whereCustomFieldRange($config->due_date_field_key, ContactFieldType::Date, $today, $weekOut)
            ->count();

        $vencido = $base()
            ->tap($unpaidStatuses)
            ->whereCustomFieldRange($config->due_date_field_key, ContactFieldType::Date, null, $today)
            // El corte de "por vencer" ya cuenta hoy, así que vencido excluye
            // hoy para no duplicar el contacto en las dos tarjetas.
            ->whereRaw('custom_data ->> ? != ?', [$config->due_date_field_key, $today])
            ->count();

        return [
            'billing_al_dia' => $alDia,
            'billing_por_vencer' => $porVencer,
            'billing_vencido' => $vencido,
        ];
    }

    public function store(Request $request, ContactTypeService $contactTypes)
    {
        $this->authorize('create', Contact::class);
        $tenantId = $request->user()->tenant_id;
        $customData = ContactCustomDataNormalizer::normalize((array) $request->input('custom_data', []), $tenantId);
        $request->merge(['custom_data' => $customData]);
        $validated = $request->validate($this->contactRules());
        $typeChange = $this->pullTypeChange($validated);

        $contact = Contact::create([
            'tenant_id' => $request->user()->tenant_id,
            ...$validated,
            'source' => $validated['source'] ?? 'manual',
            'custom_data' => $validated['custom_data'] ?? [],
        ]);
        $this->applyTypeChange($contactTypes, $contact, $typeChange);

        $contact->load('tags');

        return response()->json(['data' => new ContactResource($contact)], 201);
    }

    public function show(Request $request, Contact $contact)
    {
        $this->authorize('view', $contact);

        $user = $request->user();

        $contact->load([
            'tags',
            'conversations' => fn ($c) => $c->latest('last_message_at')
                ->with(['pipelineStage:id,name', 'assignedUser:id,name,email'])
                ->limit(5),
            'opportunities' => fn ($o) => $o->listedFor($user)
                ->with(['pipelineStage:id,name,color,outcome', 'pipeline:id,name'])
                ->orderByDesc('updated_at')
                ->orderByDesc('id'),
            // whereHas aplica el BranchScope de Conversation; los huérfanos (conversación borrada) quedan visibles.
            'adReferrals' => fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('conversation_id')->orWhereHas('conversation'))
                ->orderByDesc('referred_at')->orderByDesc('id')
                ->limit(10),
        ]);

        return response()->json(['data' => new ContactResource($contact)]);
    }

    public function update(Request $request, Contact $contact, ContactTypeService $contactTypes)
    {
        $this->authorize('update', $contact);

        $providedCustomKeys = [];
        if ($request->has('custom_data')) {
            $incoming = ContactCustomDataNormalizer::normalize((array) $request->input('custom_data'), $contact->tenant_id);
            $providedCustomKeys = array_keys($incoming);
            $merged = array_merge($contact->custom_data ?? [], $incoming);
            $request->merge(['custom_data' => $merged]);
        } else {
            $request->merge(['custom_data' => $contact->custom_data ?? []]);
        }

        $validated = $request->validate($this->contactRules(
            partial: true,
            contactId: $contact->id,
            providedCustomKeys: $providedCustomKeys,
        ));
        $typeChange = $this->pullTypeChange($validated);

        $contact->update($validated);
        $this->applyTypeChange($contactTypes, $contact, $typeChange);
        $contact->load('tags');

        return response()->json(['data' => new ContactResource($contact)]);
    }

    public function destroy(Request $request, Contact $contact)
    {
        $this->authorize('delete', $contact);

        $contact->delete();

        return response()->json(['message' => 'Contacto eliminado']);
    }

    public function import(ImportContactsRequest $request): JsonResponse
    {
        $this->authorize('import', Contact::class);
        $mapping = $request->decodedMapping();
        $tenantId = $request->user()->tenant_id;

        $service = new ContactImportService;
        $result = $service->import($request->file('file'), $mapping, $tenantId);

        return response()->json(['data' => $result]);
    }

    public function bulkTags(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer'],
            'action' => ['required', 'in:add,remove,replace'],
            'tag_ids' => ['present', 'array'],
            'tag_ids.*' => [
                'integer',
                Rule::exists('tags', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
        ]);

        if (in_array($validated['action'], ['add', 'remove'], true) && count($validated['tag_ids']) === 0) {
            return response()->json([
                'message' => 'Debe seleccionar al menos una etiqueta.',
                'errors' => ['tag_ids' => ['Seleccione al menos una etiqueta.']],
            ], 422);
        }

        $contacts = Contact::query()->whereIn('id', $validated['ids'])->get();

        $authorized = $contacts->filter(fn (Contact $contact) => $user->can('update', $contact));

        $pivotData = collect($validated['tag_ids'])->mapWithKeys(fn (int $tagId) => [
            $tagId => [
                'tenant_id' => $tenantId,
                'assigned_by' => $user->id,
            ],
        ])->all();

        foreach ($authorized as $contact) {
            match ($validated['action']) {
                'add' => $contact->addTags($pivotData),
                'remove' => $contact->removeTags($validated['tag_ids']),
                'replace' => $contact->replaceTags($pivotData),
            };
        }

        return response()->json([
            'updated' => $authorized->count(),
            'failed' => count($validated['ids']) - $authorized->count(),
            'action' => $validated['action'],
        ]);
    }

    /**
     * Updates the same set of simple fields for a selection of contacts.
     *
     * Each contact is authorized and validated independently. This preserves
     * the same rules as the single-contact editor while allowing permitted
     * contacts to succeed when another selected contact cannot be updated.
     */
    public function bulkFields(Request $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
            'updates' => ['required', 'array', 'min:1'],
            'updates.name' => ['sometimes', 'required', 'string', 'max:255'],
            'updates.phone' => ['sometimes', 'nullable', 'string', 'max:50'],
            'updates.email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'updates.source' => ['sometimes', 'required', 'string', 'in:whatsapp,instagram,facebook,manual'],
            'updates.custom_data' => ['sometimes', 'array'],
        ]);

        $updates = $validated['updates'];
        $allowedUpdateKeys = ['name', 'phone', 'email', 'source', 'custom_data'];
        $unknownUpdateKeys = array_diff(array_keys($updates), $allowedUpdateKeys);
        if ($unknownUpdateKeys !== []) {
            throw ValidationException::withMessages([
                'updates' => ['Contiene campos que no se pueden editar en lote.'],
            ]);
        }

        $customUpdates = (array) ($updates['custom_data'] ?? []);
        $fieldsByKey = ContactField::forTenant($user->tenant_id)->keyBy('key');
        foreach (array_keys($customUpdates) as $key) {
            $field = $fieldsByKey->get($key);
            if ($field === null) {
                throw ValidationException::withMessages([
                    "updates.custom_data.{$key}" => ['El campo no existe en este espacio.'],
                ]);
            }

            if ($field->is_unique || in_array($field->type, [ContactFieldType::File, ContactFieldType::Repeater], true)) {
                throw ValidationException::withMessages([
                    "updates.custom_data.{$key}" => ['Este campo no se puede editar en lote.'],
                ]);
            }
        }

        $contacts = Contact::query()->whereIn('id', $validated['ids'])->get()->keyBy('id');
        $updated = 0;
        $failures = [];

        foreach ($validated['ids'] as $id) {
            /** @var Contact|null $contact */
            $contact = $contacts->get($id);
            if ($contact === null || ! $user->can('update', $contact)) {
                $failures[] = ['id' => $id, 'reason' => 'No tienes permiso para actualizar este contacto.'];

                continue;
            }

            $payload = $updates;
            $providedCustomKeys = array_keys($customUpdates);
            if (array_key_exists('custom_data', $updates)) {
                $payload['custom_data'] = array_merge(
                    $contact->custom_data ?? [],
                    ContactCustomDataNormalizer::normalize($customUpdates, $contact->tenant_id),
                );
            }

            $validator = Validator::make($payload, $this->contactRules(
                partial: true,
                contactId: $contact->id,
                providedCustomKeys: $providedCustomKeys,
            ));

            if ($validator->fails()) {
                $failures[] = ['id' => $id, 'reason' => $validator->errors()->first()];

                continue;
            }

            try {
                $contact->update($validator->validated());
                $updated++;
            } catch (\Throwable $e) {
                report($e);
                $failures[] = ['id' => $id, 'reason' => 'No se pudo actualizar este contacto.'];
            }
        }

        return response()->json([
            'updated' => $updated,
            'failed' => count($failures),
            'failures' => $failures,
        ]);
    }

    /**
     * Cambia el tipo de contacto de una selección. Cuenta como cambio manual:
     * ningún proceso automático lo revierte. Igual que bulkFields, lo
     * permitido se aplica aunque otro contacto falle.
     */
    public function bulkType(Request $request, ContactTypeService $contactTypes): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
            'contact_type' => ['required', Rule::enum(ContactType::class)],
            'customer_since' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        $type = ContactType::from($validated['contact_type']);
        $sinceGiven = array_key_exists('customer_since', $validated);
        $contacts = Contact::query()->whereIn('id', $validated['ids'])->get()->keyBy('id');
        $updated = 0;
        $failures = [];

        foreach ($validated['ids'] as $id) {
            /** @var Contact|null $contact */
            $contact = $contacts->get($id);
            if ($contact === null || ! $user->can('update', $contact)) {
                $failures[] = ['id' => $id, 'reason' => 'No tienes permiso para actualizar este contacto.'];

                continue;
            }

            $contactTypes->setManually($contact, $type, $validated['customer_since'] ?? null, $sinceGiven, explicitChoice: true);
            $updated++;
        }

        return response()->json([
            'updated' => $updated,
            'failed' => count($failures),
            'failures' => $failures,
        ]);
    }

    /**
     * Lleva a los contactos seleccionados a una etapa: cada uno mueve su
     * oportunidad en ese embudo o, si no tiene, suma una nueva. Igual que
     * bulkFields, lo permitido se aplica aunque otro contacto falle.
     */
    public function bulkStage(Request $request, BulkContactStageService $service): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'distinct'],
            'pipeline_stage_id' => [
                'required',
                'integer',
                Rule::exists('pipeline_stages', 'id')->where(fn ($q) => $q->where('tenant_id', $user->tenant_id)),
            ],
            // Monto de la venta al pasar a Ganado; se carga sólo donde falta.
            'value' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
        ]);

        $value = isset($validated['value']) ? (float) $validated['value'] : null;
        if ($value !== null && ! $user->can('opportunities.update')) {
            abort(403, 'No tenés permiso para cargar el valor de la oportunidad.');
        }

        $stage = PipelineStage::findOrFail($validated['pipeline_stage_id']);

        return response()->json($service->apply($user, $validated['ids'], $stage, $value));
    }

    /**
     * @param  list<string>|null  $providedCustomKeys  Custom field keys explicitly sent in this request, used to scope
     *                                                 required-field validation to a partial update.
     */
    private function contactRules(bool $partial = false, ?int $contactId = null, ?array $providedCustomKeys = null): array
    {
        $nameRule = $partial ? 'sometimes|required|string|max:255' : 'required|string|max:255';
        $user = request()->user();

        return [
            'name' => $nameRule,
            'phone' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'source' => 'nullable|string|in:whatsapp,instagram,facebook,manual',
            'custom_data' => ['nullable', 'array', new ValidContactCustomData($contactId, $providedCustomKeys)],
            'branch_id' => BranchRuleResolver::rulesFor(
                $user,
                __('No tienes permiso para asignar contactos a esa sucursal.')
            ),
            'contact_type' => ['sometimes', Rule::enum(ContactType::class)],
            'customer_since' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ];
    }

    /**
     * Saca del payload validado el cambio de tipo: no es fillable y lo escribe
     * ContactTypeService como cambio manual.
     *
     * @param  array<string, mixed>  $validated
     * @return array{type: ?ContactType, since: ?string, since_given: bool}|null
     */
    private function pullTypeChange(array &$validated): ?array
    {
        $typeGiven = array_key_exists('contact_type', $validated);
        $sinceGiven = array_key_exists('customer_since', $validated);
        $type = Arr::pull($validated, 'contact_type');
        $since = Arr::pull($validated, 'customer_since');

        if (! $typeGiven && ! $sinceGiven) {
            return null;
        }

        return ['type' => $type !== null ? ContactType::from($type) : null, 'since' => $since, 'since_given' => $sinceGiven];
    }

    /** @param  array{type: ?ContactType, since: ?string, since_given: bool}|null  $change */
    private function applyTypeChange(ContactTypeService $contactTypes, Contact $contact, ?array $change): void
    {
        if ($change === null) {
            return;
        }

        $contactTypes->setManually($contact, $change['type'] ?? $contact->contact_type, $change['since'], $change['since_given']);
    }

    /**
     * Filtros sobre `custom_data`, uno por operador:
     * - `custom[key]`: igualdad (en Boolean, "false" incluye a quien no lo cargó).
     * - `custom_any[key][]`: Select es alguno de / Multi-select contiene alguno de.
     * - `custom_contains[key]`: Text, Email, URL y Teléfono contienen el texto.
     * - `custom_range[key][from|to]`: Date, Number y Currency dentro del rango.
     *
     * Cada key se valida contra los campos del tenant y cada operador solo
     * aplica a los tipos que lo admiten: lo que no encaja se descarta en vez de
     * fallar, igual que el resto de los filtros del listado.
     */
    private function applyCustomFieldFilters(Builder $q, Request $request): void
    {
        $filters = array_filter([
            'custom' => $request->query('custom'),
            'custom_any' => $request->query('custom_any'),
            'custom_contains' => $request->query('custom_contains'),
            'custom_range' => $request->query('custom_range'),
        ], fn ($values) => is_array($values) && $values !== []);

        if ($filters === []) {
            return;
        }

        $fieldsByKey = ContactField::forCurrentTenant()->keyBy('key');

        foreach ($filters as $param => $values) {
            foreach ($values as $key => $value) {
                $field = is_string($key) ? $fieldsByKey->get($key) : null;
                if ($field === null) {
                    continue;
                }

                match ($param) {
                    'custom' => $this->applyCustomEquals($q, $field, $value),
                    'custom_any' => $this->applyCustomAny($q, $field, $value),
                    'custom_contains' => $this->applyCustomContains($q, $field, $value),
                    'custom_range' => $this->applyCustomRange($q, $field, $value),
                };
            }
        }
    }

    private function applyCustomEquals(Builder $q, ContactField $field, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if ($field->type !== ContactFieldType::Boolean) {
            $q->whereCustomField($field->key, $value);

            return;
        }

        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($boolean !== null) {
            $q->whereCustomBoolean($field->key, $boolean);
        }
    }

    private function applyCustomAny(Builder $q, ContactField $field, mixed $value): void
    {
        if (! in_array($field->type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true)) {
            return;
        }

        $choices = array_values(array_filter(
            is_array($value) ? $value : [$value],
            fn ($choice) => is_string($choice) && $choice !== '',
        ));
        if ($choices === []) {
            return;
        }

        $q->whereCustomFieldAny($field->key, $field->type, $choices);
    }

    private function applyCustomContains(Builder $q, ContactField $field, mixed $value): void
    {
        $textTypes = [ContactFieldType::Text, ContactFieldType::Email, ContactFieldType::Url, ContactFieldType::Phone];
        if (! in_array($field->type, $textTypes, true) || ! is_string($value) || trim($value) === '') {
            return;
        }

        $q->whereLike("custom_data->{$field->key}", '%'.trim($value).'%', caseSensitive: false);
    }

    private function applyCustomRange(Builder $q, ContactField $field, mixed $range): void
    {
        $rangeTypes = [ContactFieldType::Date, ContactFieldType::Number, ContactFieldType::Currency];
        if (! is_array($range) || ! in_array($field->type, $rangeTypes, true)) {
            return;
        }

        $from = isset($range['from']) && $range['from'] !== '' ? (string) $range['from'] : null;
        $to = isset($range['to']) && $range['to'] !== '' ? (string) $range['to'] : null;

        $q->whereCustomFieldRange($field->key, $field->type, $from, $to);
    }

    private function parseTagSlugs(string $tags): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $tags))));
    }
}

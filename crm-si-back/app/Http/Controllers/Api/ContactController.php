<?php

namespace App\Http\Controllers\Api;

use App\Enums\ChannelType;
use App\Enums\ContactFieldType;
use App\Enums\ContactType;
use App\Http\Controllers\Controller;
use App\Http\Requests\ImportContactsRequest;
use App\Http\Resources\ContactResource;
use App\Models\BillingConfig;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactField;
use App\Models\ContactOrigin;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use App\Rules\ValidContactCustomData;
use App\Services\BulkContactStageService;
use App\Services\ContactImportService;
use App\Services\ContactTypeService;
use App\Support\BranchRuleResolver;
use App\Support\ContactCustomDataNormalizer;
use App\Support\ContactOriginFilter;
use App\Support\CustomFieldFilterQuery;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
                'originChannel:id,name,type',
                'contactOrigin:id,name,kind',
                'conversations' => fn ($c) => $c->latest('last_message_at')->limit(1)->with('assignedUser:id,name'),
                'opportunities' => fn ($o) => $o->listedFor($user)
                    ->with(['pipelineStage:id,name,color,outcome', 'pipeline:id,name'])
                    ->orderByDesc('updated_at')
                    ->orderByDesc('id'),
            ]);

        $this->applyStageFilter($q, $request);

        $this->applySort($q, $request);

        $contacts = $q->paginate($this->perPage($request));
        $this->loadChatChannels($contacts->getCollection());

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
     * Contactos por canal, tipo de canal y origen con los demás filtros
     * aplicados (sin el de Origen), para los números del filtro. Un canal
     * cuenta a los que entraron por él y a los que tienen algún chat en él, igual
     * que el filtro; por eso los números de canales distintos pueden sumar más
     * que el total.
     */
    public function originCounts(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);

        $ids = $this->filteredContacts($request, withOrigin: false)->select('contacts.id');

        $pairs = DB::query()->fromSub(
            DB::table('contacts')->whereIn('id', $ids)->whereNotNull('origin_channel_id')
                ->select('id as contact_id', 'origin_channel_id as channel_id')
                ->union(DB::table('conversations')->whereIn('contact_id', (clone $ids))->whereNotNull('channel_id')
                    ->select('contact_id', 'channel_id')),
            'pairs',
        );

        $channels = (clone $pairs)->groupBy('channel_id')
            ->selectRaw('channel_id, COUNT(DISTINCT contact_id) AS total')
            ->pluck('total', 'channel_id')
            ->map(fn ($total) => (int) $total);

        $agendaIds = DB::table('contact_origins')->where('tenant_id', $request->user()->tenant_id)
            ->where('kind', ContactOrigin::KIND_WHATSAPP_AGENDA)->pluck('id');

        $types = (clone $pairs)->join('channels', 'channels.id', '=', 'pairs.channel_id')
            ->groupBy('channels.type')
            ->selectRaw('channels.type AS type, COUNT(DISTINCT pairs.contact_id) AS total')
            ->pluck('total', 'type')
            ->mapWithKeys(fn ($total, $type) => [ContactOriginFilter::typeKey((int) $type) ?? (string) $type => (int) $total]);

        if ($agendaIds->isNotEmpty()) {
            // "Todos los WhatsApp" también trae la agenda sin número identificado.
            $types['whatsapp'] = (clone $pairs)->join('channels', 'channels.id', '=', 'pairs.channel_id')
                ->where('channels.type', ChannelType::WHATSAPP->value)->select('pairs.contact_id')
                ->union(DB::table('contacts')->whereIn('id', (clone $ids))->whereIn('contact_origin_id', $agendaIds)->select('id'))
                ->count();
        }

        $origins = DB::table('contacts')->whereIn('id', (clone $ids))->whereNotNull('contact_origin_id')
            ->groupBy('contact_origin_id')
            ->selectRaw('contact_origin_id, COUNT(*) AS total')
            ->pluck('total', 'contact_origin_id')
            ->map(fn ($total) => (int) $total);

        return response()->json(['data' => [
            'channels' => (object) $channels->all(),
            'types' => (object) $types->all(),
            'origins' => (object) $origins->all(),
        ]]);
    }

    /**
     * Canales en los que cada contacto tiene chat (para "también en"), como
     * relación `chatChannels`: lista de canales sin repetir, en orden de id.
     *
     * @param  Collection<int, Contact>  $contacts
     */
    private function loadChatChannels(Collection $contacts): void
    {
        if ($contacts->isEmpty()) {
            return;
        }

        $rows = DB::table('conversations')
            ->join('channels', 'channels.id', '=', 'conversations.channel_id')
            ->whereIn('conversations.contact_id', $contacts->pluck('id'))
            ->select('conversations.contact_id', 'channels.id', 'channels.name', 'channels.type')
            ->distinct()
            ->orderBy('channels.id')
            ->get()
            ->groupBy('contact_id');

        foreach ($contacts as $contact) {
            $contact->setRelation('chatChannels', collect($rows->get($contact->id, []))->map(fn ($row) => [
                'id' => (int) $row->id,
                'name' => $row->name,
                'channel_type' => (int) $row->type,
            ])->values());
        }
    }

    /**
     * Contactos visibles para el usuario con los filtros del listado aplicados
     * (todos salvo `stages` y el orden), compartido por index y stageCounts.
     * originCounts los pide sin el filtro de Origen.
     */
    private function filteredContacts(Request $request, bool $withOrigin = true): Builder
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

        if ($withOrigin) {
            ContactOriginFilter::apply($q, $request->query());
        }

        if ($request->filled('branch_id') && ($user->isTenantOwner() || $user->can('branches.view_all'))) {
            $q->where('branch_id', (int) $request->query('branch_id'));
        }

        if ($request->filled('tags')) {
            $q->withTagSlugs($this->parseTagSlugs((string) $request->query('tags')));
        }

        CustomFieldFilterQuery::apply($q, $request, fn () => ContactField::forCurrentTenant());

        $this->applyDateFilter($q, $request);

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

    /** Sobre qué fecha corre el selector de Períodos: alta del contacto o su último mensaje. */
    public const DATE_BASES = ['alta', 'mensaje'];

    /**
     * Selector estándar de Períodos (V5.28): `periodo` (+ `desde`/`hasta` en
     * Personalizado) sobre `fecha=alta` (created_at, por defecto) o
     * `fecha=mensaje` (el último mensaje de cualquiera de sus chats). Sin
     * período o con Histórico no filtra. Lo comparten index, los conteos y
     * "Saltar a", así todos ven el mismo universo.
     */
    private function applyDateFilter(Builder $q, Request $request): void
    {
        $request->validate([
            ...ReportPeriod::listRules(),
            'fecha' => ['sometimes', 'nullable', Rule::in(self::DATE_BASES)],
        ]);

        $range = ReportPeriod::listRange(
            $request->query('periodo'),
            $request->user()->tenant,
            $request->query('desde'),
            $request->query('hasta'),
        );
        if ($range === null) {
            return;
        }

        $expression = $request->query('fecha') === 'mensaje'
            ? '(SELECT MAX(conversations.last_message_at) FROM conversations WHERE conversations.contact_id = contacts.id)'
            : 'contacts.created_at';

        ReportPeriod::applyRange($q, $expression, $range);
    }

    private function perPage(Request $request): int
    {
        return max(1, min(200, (int) $request->query('per_page', 20)));
    }

    /**
     * Orden pedido, ya validado: columna del contacto o `custom:<key>` de un
     * campo existente. Lo inválido cae a `updated_at desc`.
     *
     * @return array{column: string, dir: 'asc'|'desc', field: ContactField|null}
     */
    private function sortSpec(Request $request): array
    {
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
            return ['column' => $sortBy, 'dir' => $sortDir, 'field' => $customSortField];
        }

        if (! in_array($sortBy, $sortableColumns, true)) {
            // Se descarta también la dirección pedida: era para otra columna,
            // y conservarla dejaba el fallback en `updated_at asc`, o sea los
            // contactos más viejos primero.
            return ['column' => 'updated_at', 'dir' => 'desc', 'field' => null];
        }

        return ['column' => $sortBy, 'dir' => $sortDir, 'field' => null];
    }

    private function applySort(Builder $q, Request $request): void
    {
        $spec = $this->sortSpec($request);

        if ($spec['field'] !== null) {
            $q->orderByCustomField($spec['field']->key, $spec['field']->type, $spec['dir']);
        } else {
            $q->orderBy($spec['column'], $spec['dir']);
        }

        // Desempate estable: sin él, una página puede repetir o saltear filas
        // con el mismo valor, y "saltar a" no podría calcular la página.
        $q->orderBy('contacts.id', $spec['dir']);
    }

    /**
     * "Saltar a" del listado (todavía sin UI: Luigi elige entre dos diseños).
     * Con los mismos filtros, orden y per_page que index, dice en qué página
     * cae el primer contacto que empieza con `letter` (orden por texto) o el
     * primero de la fecha `date` (orden por fecha). Si no hay ninguno exacto,
     * devuelve la página donde estaría (`exact: false`).
     */
    public function locate(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Contact::class);

        $validated = $request->validate([
            'letter' => ['required_without:date', 'nullable', 'string', 'size:1'],
            'date' => ['required_without:letter', 'nullable', 'date_format:Y-m-d'],
        ]);

        $spec = $this->sortSpec($request);
        $field = $spec['field'];
        $dateColumns = ['created_at', 'updated_at'];
        $isDateSort = in_array($spec['column'], $dateColumns, true)
            || ($field !== null && $field->type === ContactFieldType::Date);
        $isTextSort = in_array($spec['column'], ['name', 'phone', 'email', 'source'], true)
            || ($field !== null && in_array($field->type, [ContactFieldType::Text, ContactFieldType::Email, ContactFieldType::Phone, ContactFieldType::Select, ContactFieldType::Url], true));

        if (($validated['letter'] ?? null) !== null && ! $isTextSort) {
            throw ValidationException::withMessages(['letter' => ['El orden actual no es por un texto.']]);
        }
        if (($validated['date'] ?? null) !== null && ! $isDateSort) {
            throw ValidationException::withMessages(['date' => ['El orden actual no es por una fecha.']]);
        }

        // Expresión del valor de orden; la key custom ya se validó contra el tenant.
        $expression = $field !== null ? 'custom_data ->> ?' : $spec['column'];
        $bindings = $field !== null ? [$field->key] : [];
        $asc = $spec['dir'] === 'asc';

        if (($validated['letter'] ?? null) !== null) {
            $letter = mb_strtolower($validated['letter']);
            $next = mb_chr(mb_ord($letter) + 1);
            $lower = "LOWER({$expression})";
            // Asc: van antes los menores a la letra. Desc: los que empiezan con una letra posterior.
            [$beforeSql, $beforeBindings] = $asc
                ? ["{$lower} < ?", [...$bindings, $letter]]
                : ["{$lower} >= ?", [...$bindings, $next]];
            [$matchSql, $matchBindings] = ["{$lower} >= ? AND {$lower} < ?", [...$bindings, $letter, ...$bindings, $next]];
        } else {
            $day = (string) $validated['date'];
            $value = $field !== null ? $expression : "CAST({$expression} AS DATE)";
            if ($field === null) {
                // Fechas con hora: se compara contra el inicio/fin del día.
                [$beforeSql, $beforeBindings] = $asc
                    ? ["{$expression} < ?", [$day.' 00:00:00']]
                    : ["{$expression} > ?", [$day.' 23:59:59']];
                [$matchSql, $matchBindings] = ["{$expression} >= ? AND {$expression} <= ?", [$day.' 00:00:00', $day.' 23:59:59']];
            } else {
                [$beforeSql, $beforeBindings] = $asc
                    ? ["{$value} < ?", [...$bindings, $day]]
                    : ["{$value} > ?", [...$bindings, $day]];
                [$matchSql, $matchBindings] = ["{$value} = ?", [...$bindings, $day]];
            }
        }

        $base = fn (): Builder => tap($this->filteredContacts($request), fn (Builder $q) => $this->applyStageFilter($q, $request));
        $before = $base()->whereRaw($beforeSql, $beforeBindings);
        // En desc los vacíos (NULL) van primero en Postgres: cuentan como "antes".
        if (! $asc && $field !== null) {
            $before = $base()->where(fn (Builder $w) => $w->whereRaw($beforeSql, $beforeBindings)->orWhereRaw("{$expression} IS NULL", $bindings));
        }

        $offset = $before->count();
        $perPage = $this->perPage($request);
        $total = $base()->count();

        return response()->json([
            'data' => [
                'page' => max(1, min((int) ceil(max($total, 1) / $perPage), intdiv($offset, $perPage) + 1)),
                'position' => $offset + 1,
                'exact' => $base()->whereRaw($matchSql, $matchBindings)->exists(),
                'total' => $total,
            ],
        ]);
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

        $validated = $this->resolveOrigin($validated, $tenantId);
        if (! array_key_exists('origin_channel_id', $validated) && ! array_key_exists('contact_origin_id', $validated)
            && ($validated['source'] ?? 'manual') === 'manual') {
            $validated['contact_origin_id'] = ContactOrigin::manualIdFor($tenantId);
        }

        $contact = Contact::create([
            'tenant_id' => $request->user()->tenant_id,
            ...$validated,
            'source' => $validated['source'] ?? 'manual',
            'custom_data' => $validated['custom_data'] ?? [],
        ]);
        $this->applyTypeChange($contactTypes, $contact, $typeChange);
        $contact->load(['originChannel:id,name,type', 'contactOrigin:id,name,kind']);

        $contact->load('tags');

        return response()->json(['data' => new ContactResource($contact)], 201);
    }

    public function show(Request $request, Contact $contact)
    {
        $this->authorize('view', $contact);

        $user = $request->user();

        $contact->load([
            'tags',
            'priority',
            'originChannel:id,name,type',
            'contactOrigin:id,name,kind',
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
        $this->loadChatChannels(collect([$contact]));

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

        $contact->update($this->resolveOrigin($validated, $contact->tenant_id));
        $this->applyTypeChange($contactTypes, $contact, $typeChange);
        $contact->load(['originChannel:id,name,type', 'contactOrigin:id,name,kind']);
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
            'source' => 'nullable|string|in:whatsapp,instagram,facebook,mail,manual',
            'origin_channel_id' => ['sometimes', 'nullable', 'integer', Rule::exists('channels', 'id')->where('tenant_id', $user?->tenant_id)],
            'contact_origin_id' => ['sometimes', 'nullable', 'integer', Rule::exists('contact_origins', 'id')->where('tenant_id', $user?->tenant_id)],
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
     * Un contacto tiene un solo origen: un canal o un origen manual. Elegir uno
     * borra el otro y deja `source` (el tipo, que usan filtros viejos) al día.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function resolveOrigin(array $validated, int $tenantId): array
    {
        if (! empty($validated['origin_channel_id'])) {
            $type = Channel::withoutGlobalScopes()->where('tenant_id', $tenantId)->whereKey($validated['origin_channel_id'])->value('type');
            $validated['contact_origin_id'] = null;
            $validated['source'] = match ($type instanceof ChannelType ? $type : ChannelType::tryFrom((int) $type)) {
                ChannelType::WHATSAPP => 'whatsapp',
                ChannelType::INSTAGRAM => 'instagram',
                ChannelType::FACEBOOK => 'facebook',
                ChannelType::MAIL => 'mail',
                default => 'manual',
            };
        } elseif (! empty($validated['contact_origin_id'])) {
            $validated['origin_channel_id'] = null;
            $validated['source'] = 'manual';
        }

        return $validated;
    }

    private function parseTagSlugs(string $tags): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $tags))));
    }
}

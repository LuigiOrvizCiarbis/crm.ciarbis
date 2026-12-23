<?php

namespace App\Http\Controllers\Api;

use App\Enums\MessageDirection;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdReferralResource;
use App\Models\AdReferral;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\ManualAiDraft;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use App\Services\AiTypingIndicatorService;
use App\Services\Channels\ChannelAccess;
use App\Services\ConversationListQuery;
use App\Services\ConversationStageService;
use App\Services\HumanHandoffService;
use App\Services\Notifications\DomainNotifier;
use App\Services\Observability\Langfuse\AiQualitySignals;
use App\Services\WhatsAppMessageService;
use App\Support\MessageSenderNames;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\JsonResponse;

class ConversationController extends Controller
{
    public function __construct(private ConversationListQuery $listQuery) {}

    public function index(Request $request)
    {
        $this->authorize('viewAny', Conversation::class);

        $this->validateListFilters($request, [
            'search' => 'sometimes|string|min:2|max:100',
            'per_page' => 'sometimes|integer|min:1|max:100',
            'cursor_mode' => 'sometimes|boolean',
        ]);

        $user = $request->user();

        $q = $this->filteredConversations($request)
            ->with([
                $this->contactColumns($request),
                'contact.priority',
                // Página de Meta del canal: el chat enlaza a su bandeja en Business Suite.
                'channel:id,name,type,status,instagram_config_id,messenger_config_id',
                'channel.instagramConfig:id,page_id,username',
                'channel.facebookConfig:id,page_id',
                'tags',
                // Sólo las etapas de las oportunidades listadas: la bandeja filtra por etapa en cualquier pipeline.
                'opportunities' => fn ($opportunities) => $opportunities->listedFor($user)
                    ->select('id', 'conversation_id', 'pipeline_stage_id'),
                'whatsappGroup:id,conversation_id,subject,status,group_id,total_participant_count,invite_link',
                'activeHumanHandoff',
                'latestAdReferral',
                // Sólo los ids: la bandeja filtra por cualquier anuncio del historial del chat.
                'adReferrals:id,conversation_id,ad_id',
            ])
            ->withCount(['messages as unread_count' => function ($query) {
                $query->where('direction', MessageDirection::INBOUND)
                    ->whereNull('mail_parent_message_id')
                    ->whereNull('read_at')
                    ->whereNull('deleted_at');
            }]);

        $search = trim((string) $request->query('search', ''));
        if ($search !== '' && mb_strlen($search) >= 2) {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
            // ilike usa el índice pg_trgm en Postgres; en SQLite (tests) LIKE ya es case-insensitive
            $likeOperator = Conversation::query()->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';

            // ESCAPE explícito: SQLite no tiene carácter de escape por defecto en LIKE.
            // La relación messages() usa withTrashed(), por eso el whereNull explícito.
            $q->whereHas('messages', function ($mq) use ($escaped, $likeOperator) {
                $mq->whereNull('messages.deleted_at')
                    ->where(function ($contentQuery) use ($escaped, $likeOperator) {
                        $contentQuery
                            ->whereRaw("content {$likeOperator} ? escape '\\'", ["%{$escaped}%"])
                            ->orWhereHas('mailDetails', function ($detailQuery) use ($escaped, $likeOperator) {
                                $detailQuery->whereRaw("subject {$likeOperator} ? escape '\\'", ["%{$escaped}%"]);
                            });
                    });
            });

            $q->select('conversations.*')->addSelect([
                'matched_message_snippet' => Message::select('content')
                    ->whereColumn('messages.conversation_id', 'conversations.id')
                    ->whereRaw("content {$likeOperator} ? escape '\\'", ["%{$escaped}%"])
                    ->orderByDesc('created_at')
                    ->limit(1),
            ]);
        }

        if ($request->query('summary') === 'unread_count') {
            $messageUnreadCount = (clone $q)
                ->reorder()
                ->join('messages', 'messages.conversation_id', '=', 'conversations.id')
                ->where('messages.direction', MessageDirection::INBOUND->value)
                ->whereNull('messages.mail_parent_message_id')
                ->whereNull('messages.read_at')
                ->whereNull('messages.deleted_at')
                ->count('messages.id');

            $manualUnreadCount = (clone $q)
                ->reorder()
                ->where('conversations.manual_unread', true)
                ->whereDoesntHave('messages', function ($query) {
                    $query->where('direction', MessageDirection::INBOUND)
                        ->whereNull('mail_parent_message_id')
                        ->whereNull('read_at')
                        ->whereNull('deleted_at');
                })
                ->count('conversations.id');

            return response()->json([
                'data' => [
                    'unread_count' => $messageUnreadCount + $manualUnreadCount,
                ],
            ]);
        }

        // CursorPaginator no puede construir un cursor fiable con columnas
        // NULL. Una conversación nueva puede no tener mensajes todavía, por
        // eso se ordena por su fecha de creación en ese caso. El id deja el
        // orden determinista cuando dos filas comparten fecha.
        $q->addSelect(DB::raw('COALESCE(conversations.last_message_at, conversations.created_at) as inbox_cursor_at'))
            ->orderByDesc('inbox_cursor_at')
            ->orderByDesc('id');

        $perPage = (int) $request->query('per_page', 20);
        $usesCursor = $request->boolean('cursor_mode') || $request->filled('cursor');
        $conversations = $usesCursor
            ? $q->cursorPaginate($perPage)
            : $q->paginate($perPage);

        $data = $conversations->items();

        $transformed = array_map(function ($conversation) {
            return [
                'id' => $conversation->id,
                'channel_id' => $conversation->channel_id,
                'contact_id' => $conversation->contact_id,
                'contact' => $conversation->contact,
                'kind' => $conversation->kind,
                'group' => $conversation->whatsappGroup,
                'channel' => $conversation->channel,
                'last_message_at' => $conversation->last_message_at,
                'last_message' => $conversation->last_message_content ?? 'Sin mensajes',
                'unread_count' => $conversation->unread_count ?? 0,
                'manual_unread' => (bool) $conversation->manual_unread,
                'unread' => ($conversation->unread_count ?? 0) > 0 || (bool) $conversation->manual_unread,
                'lead_score' => $conversation->lead_score,
                'pipeline_stage_id' => $conversation->pipeline_stage_id,
                'opportunity_stage_ids' => $conversation->opportunities->pluck('pipeline_stage_id')->filter()->unique()->values(),
                'assigned_to' => $conversation->assigned_to,
                'archived_at' => $conversation->archived_at,
                'archived' => $conversation->archived,
                'ai_autoreply_enabled' => (bool) $conversation->ai_autoreply_enabled,
                'human_handoff' => $conversation->activeHumanHandoff,
                'ad_referral' => $this->adReferralPayload($conversation),
                'ad_ids' => $conversation->adReferrals->pluck('ad_id')->filter()->unique()->values(),
                'contact_language' => $conversation->contact_language,
                'awaiting_reply_since' => $conversation->awaiting_reply_since,
                'last_replied_at' => $conversation->last_replied_at,
                'created_at' => $conversation->created_at,
                'updated_at' => $conversation->updated_at,
                // El detalle carga sus mensajes desde show(); traerlos para
                // cada tarjeta de la bandeja escala con todo el historial.
                'messages' => [],
                'tags' => $conversation->tags,
                'matched_message_snippet' => $conversation->matched_message_snippet !== null
                    ? Str::limit($conversation->matched_message_snippet, 120)
                    : null,
            ];
        }, $data);

        return response()->json([
            'data' => $transformed,
            'meta' => $usesCursor
                ? [
                    'next_cursor' => $conversations->nextCursor()?->encode(),
                    'previous_cursor' => $conversations->previousCursor()?->encode(),
                    'has_more' => $conversations->hasMorePages(),
                ]
                : [
                    'total' => $conversations->total(),
                    'current_page' => $conversations->currentPage(),
                    'last_page' => $conversations->lastPage(),
                ],
        ]);
    }

    /**
     * Columnas del contacto para la bandeja. custom_data viaja sólo si el usuario
     * eligió un campo personalizado para ver junto al nombre (Ajustes › Chats).
     */
    private function contactColumns(Request $request): string
    {
        $columns = 'contact:id,name,phone,email,avatar_path,blocked_at,priority_id';
        $extra = $request->user()?->preferences['chat_list_extra_field'] ?? null;

        return is_string($extra) && $extra !== '' && ! in_array($extra, ['email', 'phone'], true)
            ? $columns.',custom_data'
            : $columns;
    }

    public function show(Request $request, $id): JsonResponse
    {

        $conversation = Conversation::with([
            $this->contactColumns($request),
            'contact.priority',
            'channel:id,name,type,status,instagram_config_id,messenger_config_id',
            'channel.instagramConfig:id,page_id,username',
            'channel.facebookConfig:id,page_id',
            'tags',
            'whatsappGroup:id,conversation_id,subject,status,group_id,total_participant_count,invite_link',
            'activeHumanHandoff',
        ])
            ->findOrFail($id);

        $this->authorize('view', $conversation);

        // Query directa y no eager load con limit: el eager load numera con row_number()
        // todos los mensajes de la conversación; así corta en 20 con el índice (conversation_id, created_at).
        $messages = $conversation->messages()
            ->with(['mailDetails', 'mailAttachments', 'reactions', 'linkPreview', 'replyTo', 'aiFeedback' => $this->currentUserFeedback($request)])
            ->whereNull('mail_parent_message_id')
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get();

        $conversation->setRelation('messages', $messages->sortBy('created_at')->values());
        $this->attachSenderNames($conversation->messages, $conversation->isGroup());

        // Agregar assigned_to explícitamente
        $data = $conversation->toArray();
        $data['assigned_to'] = $conversation->assigned_to;
        $data['human_handoff'] = $conversation->activeHumanHandoff;
        $data['ad_referral'] = $this->adReferralPayload($conversation);
        $data['ad_ids'] = $conversation->adReferrals()->whereNotNull('ad_id')->distinct()->pluck('ad_id');
        if ($conversation->relationLoaded('whatsappGroup') && $conversation->whatsappGroup) {
            $data['group'] = $conversation->whatsappGroup;
        }

        return response()->json(['data' => $data]);
    }

    /**
     * Último anuncio de Meta por el que entró la conversación; misma forma en la bandeja y en el detalle.
     *
     * @return array<string, mixed>|null
     */
    private function adReferralPayload(Conversation $conversation): ?array
    {
        return $conversation->latestAdReferral
            ? AdReferralResource::make($conversation->latestAdReferral)->resolve()
            : null;
    }

    /**
     * Adjunta `sender: {id, name}` a los mensajes de agentes siempre y, en
     * grupos, también a los de contactos, junto con los mensajes que citan.
     *
     * @param  Collection<int, Message>  $messages
     */
    private function attachSenderNames(Collection $messages, bool $includeContacts): void
    {
        MessageSenderNames::attach($messages->concat($messages->pluck('replyTo')->filter()), $includeContacts);
    }

    /** Restringe el eager load de aiFeedback a la calificación del usuario actual. */
    private function currentUserFeedback(Request $request): \Closure
    {
        return fn ($query) => $query->where('user_id', $request->user()->id);
    }

    // NUEVO MÉTODO: Obtener mensajes paginados (Infinite Scroll)
    public function fetchMessages(Request $request, $id)
    {
        $conversation = Conversation::findOrFail($id);
        $this->authorize('view', $conversation);

        $perPage = (int) $request->query('per_page', 20);

        // Obtenemos mensajes ordenados por fecha descendente (del más nuevo al más viejo)
        // Laravel Paginator se encarga de 'page=1', 'page=2', etc.
        $messages = $conversation->messages()
            ->with(['mailDetails', 'mailAttachments', 'reactions', 'linkPreview', 'replyTo', 'aiFeedback' => $this->currentUserFeedback($request)])
            ->whereNull('mail_parent_message_id')
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        $this->attachSenderNames($messages->getCollection(), $conversation->isGroup());

        return response()->json($messages);
    }

    /**
     * Los números de la bandeja, contados sobre todos los chats con los
     * filtros activos. Cada grupo ignora su propio filtro (lo que mostraría
     * elegir esa opción): etapas sin `stages`, anuncios sin `ads`, vistas sin `view`.
     */
    public function counts(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Conversation::class);
        $this->validateListFilters($request);

        return response()->json(['data' => [
            'stages' => $this->stageCounts($this->filteredConversations($request, except: 'stages'), $request->user()),
            'ads' => $this->adCounts($this->filteredConversations($request, except: 'ads')),
            'views' => $this->viewCounts($this->filteredConversations($request, except: 'view'), $request),
            'channels' => $this->channelCounts($request),
        ]]);
    }

    /**
     * Chats sin leer por canal, con los filtros activos salvo los canales
     * elegidos y la vista: el selector de canales muestra cuántos esperan en cada uno.
     *
     * @return array<int, int>
     */
    private function channelCounts(Request $request): array
    {
        $query = $this->filteredConversations($request, except: ['channels', 'view']);
        $this->listQuery->applyViewFilter($query, 'unread');

        return $query->reorder()
            ->groupBy('conversations.channel_id')
            ->selectRaw('conversations.channel_id, COUNT(*) AS total')
            ->pluck('total', 'channel_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Chats por etapa: cuentan en cada etapa donde tienen alguna oportunidad
     * listada; `none`, los que no tienen ninguna con etapa.
     *
     * @return array<int|string, int>
     */
    private function stageCounts(Builder $conversations, User $user): array
    {
        $counts = Opportunity::query()->listedFor($user)
            ->whereNotNull('pipeline_stage_id')
            ->whereIn('conversation_id', (clone $conversations)->select('conversations.id'))
            ->groupBy('pipeline_stage_id')
            ->selectRaw('pipeline_stage_id, COUNT(DISTINCT conversation_id) AS total')
            ->pluck('total', 'pipeline_stage_id')
            ->map(fn ($total) => (int) $total)
            ->all();

        $counts['none'] = $conversations
            ->whereDoesntHave('opportunities', fn ($opportunities) => $this->listQuery->stagedOpportunities($opportunities, $user))
            ->count();

        return $counts;
    }

    /**
     * Chats por anuncio de su historial; `any`, los que vinieron de alguno.
     *
     * @return array<string, int>
     */
    private function adCounts(Builder $conversations): array
    {
        $counts = AdReferral::withoutGlobalScopes()
            ->whereNotNull('ad_id')
            ->whereIn('conversation_id', (clone $conversations)->select('conversations.id'))
            ->groupBy('ad_id')
            ->selectRaw('ad_id, COUNT(DISTINCT conversation_id) AS total')
            ->pluck('total', 'ad_id')
            ->map(fn ($total) => (int) $total)
            ->all();

        $counts['any'] = $conversations->whereHas('adReferrals')->count();

        return $counts;
    }

    /** @return array<string, int> Chats de cada vista de la bandeja. */
    private function viewCounts(Builder $conversations, Request $request): array
    {
        return collect(['inbox', 'unread', 'waiting', 'priority', 'delayed', 'archived'])
            ->mapWithKeys(function (string $view) use ($conversations, $request) {
                $query = clone $conversations;
                $this->listQuery->applyViewFilter($query, $view, $request->user());

                return [$view => $query->count()];
            })
            ->all();
    }

    public function updateStage(Request $request, ConversationStageService $stages, $id)
    {
        $conversation = Conversation::where('id', $id)->firstOrFail();
        $this->authorize('changeStage', $conversation);

        if ($conversation->isGroup()) {
            return response()->json(['message' => 'Los grupos no tienen etapa.'], 422);
        }

        $validated = $request->validate([
            'pipeline_stage_id' => 'required|exists:pipeline_stages,id',
            // Monto de la oportunidad que se crea (p. ej. al ganar desde el chat).
            'value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', \Illuminate\Validation\Rule::in(Opportunity::CURRENCIES)],
            // Qué compra; sin él, la oportunidad se llama "Oportunidad - contacto".
            'title' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if ((array_key_exists('value', $validated) || array_key_exists('currency', $validated) || array_key_exists('title', $validated))
            && ! $request->user()->can('opportunities.update')) {
            abort(403, 'No tenés permiso para cargar el valor de la oportunidad.');
        }

        // Validar que la etapa destino pertenezca al mismo tenant (seguridad extra)
        $stage = PipelineStage::where('id', $request->pipeline_stage_id)->firstOrFail();

        // La etapa del chat vive en el pipeline predeterminado.
        if (! $stage->pipeline?->is_default) {
            return response()->json(['message' => 'La etapa del chat tiene que ser del pipeline predeterminado.'], 422);
        }

        // Si el chat tiene una oportunidad en ese pipeline, la etapa la maneja ella.
        if (Opportunity::where('conversation_id', $conversation->id)->inDefaultPipeline()->exists()) {
            return response()->json(['message' => 'La etapa de este chat sigue a su oportunidad. Mové la oportunidad.'], 422);
        }

        $stages->assign(
            $conversation,
            $stage,
            isset($validated['value']) ? (float) $validated['value'] : null,
            $validated['currency'] ?? null,
            isset($validated['title']) ? trim((string) $validated['title']) : null,
        );

        return response()->json($conversation->refresh());
    }

    /**
     * Sólo se asigna a quien ve el canal del chat: si no, quedaría a cargo de
     * una conversación que no puede abrir.
     *
     * @param  list<int>  $userIds
     */
    private function assertSeeChannel(ChannelAccess $access, Conversation $conversation, array $userIds, string $field): void
    {
        $channel = Channel::withoutGlobalScopes()->findOrFail($conversation->channel_id);

        if (array_diff($userIds, $access->viewerIds($channel)) !== []) {
            throw ValidationException::withMessages([$field => 'Sólo se puede asignar el chat a quien ve su canal.']);
        }
    }

    /**
     * Asignar/derivar usuarios a una conversación
     */
    public function assignUsers(Request $request, ChannelAccess $access, $id)
    {
        $conversation = Conversation::where('id', $id)->firstOrFail();
        $this->authorize('assign', $conversation);

        $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);
        $this->assertSeeChannel($access, $conversation, array_map('intval', $request->user_ids), 'user_ids');
        $currentUserId = auth()->id();

        // Sincronizar usuarios con pivot data
        $syncData = [];
        foreach ($request->user_ids as $userId) {
            $syncData[$userId] = ['assigned_by' => $currentUserId];
        }

        $changes = $conversation->users()->sync($syncData);
        app(DomainNotifier::class)->conversationAssignmentChanged(
            $conversation,
            array_map('intval', $changes['attached']),
            array_map('intval', $changes['detached']),
            $request->user(),
        );

        return response()->json([
            'message' => 'Usuarios asignados correctamente',
            'users' => $conversation->users,
        ]);
    }

    /**
     * Agregar un usuario adicional a la conversación
     */
    public function addUser(Request $request, ChannelAccess $access, $id)
    {
        $conversation = Conversation::where('id', $id)->firstOrFail();
        $this->authorize('assign', $conversation);

        $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);
        $this->assertSeeChannel($access, $conversation, [(int) $request->user_id], 'user_id');
        $currentUserId = auth()->id();

        $wasAssigned = (int) $conversation->assigned_to === (int) $request->user_id
            || $conversation->users()->where('users.id', $request->user_id)->exists();

        // Actualizar el responsable principal
        $conversation->update(['assigned_to' => $request->user_id]);

        // Attach sin eliminar existentes (para historial many-to-many)
        $conversation->users()->syncWithoutDetaching([
            $request->user_id => ['assigned_by' => $currentUserId],
        ]);

        if (! $wasAssigned) {
            app(DomainNotifier::class)->conversationAssignmentChanged($conversation, [(int) $request->user_id], [], $request->user());
        }

        return response()->json([
            'message' => 'Usuario asignado correctamente',
            'assigned_to' => $conversation->assigned_to,
            'users' => $conversation->users,
        ]);
    }

    /**
     * Remover un usuario de la conversación
     */
    public function removeUser(Request $request, $id, $userId)
    {
        $conversation = Conversation::where('id', $id)->firstOrFail();
        $this->authorize('assign', $conversation);

        if ($conversation->users()->detach($userId) > 0) {
            app(DomainNotifier::class)->conversationAssignmentChanged($conversation, [], [(int) $userId], $request->user());
        }

        return response()->json([
            'message' => 'Usuario removido correctamente',
            'users' => $conversation->users,
        ]);
    }

    public function markAsRead(Request $request, WhatsAppMessageService $whatsappService, $id): JsonResponse
    {
        $conversation = Conversation::with('channel')->where('id', $id)->firstOrFail();
        $this->authorize('view', $conversation);

        $unreadMessages = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::INBOUND)
            ->whereNull('read_at')
            ->orderBy('created_at')
            ->get();

        $clearedManualFlag = false;
        if ($conversation->manual_unread) {
            $conversation->update(['manual_unread' => false]);
            $clearedManualFlag = true;
        }

        if ($unreadMessages->isEmpty()) {
            return response()->json([
                'data' => [
                    'conversation_id' => $conversation->id,
                    'unread_count' => 0,
                    'marked' => $clearedManualFlag ? 1 : 0,
                ],
            ]);
        }

        $now = now();
        Message::query()
            ->whereIn('id', $unreadMessages->pluck('id'))
            ->update(['read_at' => $now]);

        $latestExternalId = $unreadMessages
            ->reverse()
            ->pluck('external_id')
            ->first(fn ($id) => filled($id));

        if ($latestExternalId) {
            $whatsappService->markIncomingAsReadOnMeta($conversation, $latestExternalId);
        }

        return response()->json([
            'data' => [
                'conversation_id' => $conversation->id,
                'unread_count' => 0,
                'marked' => $unreadMessages->count(),
            ],
        ]);
    }

    public function markAsUnread(Request $request, $id): JsonResponse
    {
        $conversation = Conversation::where('id', $id)->firstOrFail();
        $this->authorize('view', $conversation);

        $conversation->update(['manual_unread' => true]);

        return response()->json([
            'data' => [
                'conversation_id' => $conversation->id,
                'unread_count' => 1,
                'marked' => 1,
            ],
        ]);
    }

    public function archive(Request $request, $id): JsonResponse
    {
        $conversation = Conversation::where('id', $id)->firstOrFail();
        $this->authorize('update', $conversation);

        $validated = $request->validate([
            'archived' => 'required|boolean',
        ]);

        if ($validated['archived']) {
            $conversation->archive();
        } else {
            $conversation->unarchive();
        }

        return response()->json([
            'data' => [
                'id' => $conversation->id,
                'archived' => $conversation->archived,
                'archived_at' => $conversation->archived_at,
            ],
        ]);
    }

    /**
     * Activa o desactiva la auto-respuesta de IA para la conversación.
     */
    public function aiAutoreply(
        Request $request,
        HumanHandoffService $handoffService,
        AiTypingIndicatorService $typingIndicatorService,
        AiQualitySignals $qualitySignals,
        $id,
    ): JsonResponse {
        $conversation = Conversation::where('id', $id)->firstOrFail();
        $this->authorize('update', $conversation);

        $validated = $request->validate([
            'enabled' => 'required|boolean',
        ]);

        $conversation->update(['ai_autoreply_enabled' => $validated['enabled']]);

        if (! $validated['enabled']) {
            $typingIndicatorService->stop($conversation->id);
        }

        // Apagarlo de a una es una decisión sobre esta conversación; el apagado masivo no dice nada de una respuesta.
        if (! $validated['enabled'] && $conversation->wasChanged('ai_autoreply_enabled')) {
            $qualitySignals->botDisabled($conversation);
        }

        if ($validated['enabled']) {
            ManualAiDraft::cancelActiveFor($conversation->id);
            $handoffService->cancelActive($conversation);
        }

        return response()->json([
            'data' => [
                'id' => $conversation->id,
                'ai_autoreply_enabled' => $conversation->ai_autoreply_enabled,
            ],
        ]);
    }

    public function acknowledgeHumanHandoff(Request $request, HumanHandoffService $service, $id): JsonResponse
    {
        $conversation = Conversation::query()->with('activeHumanHandoff')->whereKey($id)->firstOrFail();
        // Tomarla es comprometerse a responder: pide el mismo permiso que
        // escribir en la conversación, no sólo verla.
        $this->authorize('sendMessage', $conversation);
        $handoff = $conversation->activeHumanHandoff;
        if (! $handoff) {
            return response()->json(['message' => 'No hay una derivación activa.'], 404);
        }

        return response()->json(['data' => $service->acknowledge($handoff, $request->user())]);
    }

    /** @param  array<string, mixed>  $extra */
    private function validateListFilters(Request $request, array $extra = []): void
    {
        $request->validate([...$extra, ...ConversationListQuery::rules()]);
    }

    /**
     * Chats visibles con los filtros de la bandeja de la URL, compartido por
     * index y counts. `$except` deja afuera filtros para contar sus opciones.
     *
     * @param  string|list<string>|null  $except
     */
    private function filteredConversations(Request $request, string|array|null $except = null): Builder
    {
        return $this->listQuery->build($request->user(), $request->query(), $except);
    }
}

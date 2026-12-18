<?php

namespace App\Http\Controllers\Api;

use App\Enums\MessageDirection;
use App\Events\ManualAiDraftUpdated;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdReferralResource;
use App\Jobs\SendBroadcastMessageJob;
use App\Models\AdReferral;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\ManualAiDraft;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Rules\TemplateHeaderMediaLinks;
use App\Services\AiTypingIndicatorService;
use App\Services\Channels\ChannelAccess;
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
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\JsonResponse;

class ConversationController extends Controller
{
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
                'contact:id,name,phone,email,avatar_path,blocked_at',
                // Página de Meta del canal: el chat enlaza a su bandeja en Business Suite.
                'channel:id,name,type,instagram_config_id,messenger_config_id',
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

    public function show(Request $request, $id): JsonResponse
    {

        $conversation = Conversation::with([
            'contact:id,name,phone,email,avatar_path,blocked_at',
            'channel:id,name,type,instagram_config_id,messenger_config_id',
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
            'views' => $this->viewCounts($this->filteredConversations($request, except: 'view')),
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
        $this->applyViewFilter($query, 'unread');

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
            ->whereDoesntHave('opportunities', fn ($opportunities) => $this->stagedOpportunities($opportunities, $user))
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
    private function viewCounts(Builder $conversations): array
    {
        return collect(['inbox', 'unread', 'waiting', 'archived'])
            ->mapWithKeys(function (string $view) use ($conversations) {
                $query = clone $conversations;
                $this->applyViewFilter($query, $view);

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
        ]);

        if (array_key_exists('value', $validated) && ! $request->user()->can('opportunities.update')) {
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

        $stages->assign($conversation, $stage, isset($validated['value']) ? (float) $validated['value'] : null);

        return response()->json($conversation->refresh());
    }

    public function bulkStage(Request $request, ConversationStageService $stages): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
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
        if (! $stage->pipeline?->is_default) {
            return response()->json(['message' => 'La etapa del chat tiene que ser del pipeline predeterminado.'], 422);
        }

        return response()->json($stages->bulkApply($user, $validated['ids'], $stage, $value));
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
            $this->cancelManualAiDrafts($conversation);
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

    public function bulkTags(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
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

        $conversations = Conversation::query()->whereIn('id', $validated['ids'])->get();

        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('update', $conversation));

        $pivotData = collect($validated['tag_ids'])->mapWithKeys(fn (int $tagId) => [
            $tagId => [
                'tenant_id' => $tenantId,
                'assigned_by' => $user->id,
            ],
        ])->all();

        foreach ($authorized as $conversation) {
            match ($validated['action']) {
                'add' => $conversation->tags()->syncWithoutDetaching($pivotData),
                'remove' => $conversation->tags()->detach($validated['tag_ids']),
                'replace' => $conversation->tags()->sync($pivotData),
            };
        }

        return response()->json([
            'updated' => $authorized->count(),
            'failed' => count($validated['ids']) - $authorized->count(),
            'action' => $validated['action'],
        ]);
    }

    public function bulkAssign(Request $request, ChannelAccess $access): JsonResponse
    {
        $user = $request->user();
        $tenantId = $user->tenant_id;

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
            'user_id' => [
                'required',
                'integer',
                Rule::exists('users', 'id')->where(fn ($q) => $q->whereIn('id', DB::table('tenant_memberships')->select('user_id')->where('tenant_id', $tenantId)->whereNull('removed_at'))),
            ],
        ]);

        $conversations = Conversation::query()->whereIn('id', $validated['ids'])->get();

        // Los chats de canales que el usuario elegido no ve cuentan como fallidos.
        $assigneeId = (int) $validated['user_id'];
        $seesChannel = Channel::withoutGlobalScopes()
            ->whereKey($conversations->pluck('channel_id')->unique()->values())
            ->get()
            ->mapWithKeys(fn (Channel $channel) => [$channel->id => $access->canView($channel, $assigneeId)]);

        [$inSeenChannels, $outsideChannels] = $conversations->partition(fn (Conversation $conversation) => $seesChannel->get($conversation->channel_id, false));
        $authorized = $inSeenChannels->filter(fn (Conversation $conversation) => $user->can('assign', $conversation));

        foreach ($authorized as $conversation) {
            $conversation->update(['assigned_to' => $validated['user_id']]);
            $conversation->users()->syncWithoutDetaching([
                $validated['user_id'] => ['assigned_by' => $user->id],
            ]);
        }

        return response()->json([
            'updated' => $authorized->count(),
            'failed' => count($validated['ids']) - $authorized->count(),
            // Parte de `failed`: chats de canales que la persona elegida no ve.
            'outside_channel_access' => $outsideChannels->count(),
            'assigned_to' => $validated['user_id'],
        ]);
    }

    public function bulkArchive(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
            'archived' => ['required', 'boolean'],
        ]);

        $conversations = Conversation::query()->whereIn('id', $validated['ids'])->get();

        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('update', $conversation));

        foreach ($authorized as $conversation) {
            if ($validated['archived']) {
                $conversation->archive();
            } else {
                $conversation->unarchive();
            }
        }

        return response()->json([
            'updated' => $authorized->count(),
            'failed' => count($validated['ids']) - $authorized->count(),
            'archived' => $validated['archived'],
        ]);
    }

    /**
     * Activa o desactiva la auto-respuesta de IA para múltiples conversaciones.
     */
    public function bulkAiAutoreply(
        Request $request,
        HumanHandoffService $handoffService,
        AiTypingIndicatorService $typingIndicatorService,
    ): JsonResponse {
        $user = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
            'enabled' => ['required', 'boolean'],
        ]);

        $conversations = Conversation::query()->whereIn('id', $validated['ids'])->get();

        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('update', $conversation));

        foreach ($authorized as $conversation) {
            $conversation->update(['ai_autoreply_enabled' => $validated['enabled']]);
            if ($validated['enabled']) {
                $this->cancelManualAiDrafts($conversation);
                $handoffService->cancelActive($conversation);
            } else {
                $typingIndicatorService->stop($conversation->id);
            }
        }

        return response()->json([
            'updated' => $authorized->count(),
            'failed' => count($validated['ids']) - $authorized->count(),
            'enabled' => $validated['enabled'],
        ]);
    }

    private function cancelManualAiDrafts(Conversation $conversation): void
    {
        $drafts = ManualAiDraft::where('conversation_id', $conversation->id)
            ->whereIn('status', ['pending', 'ready'])
            ->get();

        foreach ($drafts as $draft) {
            $draft->update(['status' => 'cancelled']);
            broadcast(new ManualAiDraftUpdated($draft->fresh()));
        }
    }

    /**
     * Difusión: envía una plantilla de WhatsApp aprobada a varias conversaciones.
     * Despacha un job por conversación con delay escalonado (~20 msg/s) para
     * no exceder el throughput de Meta. Responde de inmediato con el conteo encolado.
     */
    public function bulkBroadcast(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
            'template_id' => ['required', 'integer', 'exists:whatsapp_templates,id'],
            'components' => ['nullable', 'array', new TemplateHeaderMediaLinks],
        ]);

        $conversations = Conversation::query()
            ->whereIn('id', $validated['ids'])
            // Las difusiones son 1:1 por contacto; un grupo de WhatsApp no
            // tiene sentido acá (8 personas, no miles) y Meta ni siquiera
            // reporta métricas de plantilla para mensajes de grupo.
            ->where('kind', 'direct')
            // Un contacto bloqueado cuenta como fallido en la respuesta.
            ->whereDoesntHave('contact', fn ($query) => $query->whereNotNull('blocked_at'))
            ->with('channel.whatsappConfig')
            ->get();

        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('sendMessage', $conversation));

        if ($authorized->isEmpty()) {
            return response()->json([
                'message' => 'No hay conversaciones autorizadas para enviar la difusión.',
            ], 422);
        }

        // Una difusión opera sobre UN solo número de WhatsApp: las plantillas
        // son por canal. El front ya lo garantiza; esto es defensa server-side.
        $configIds = $authorized
            ->map(fn (Conversation $conversation) => $conversation->channel?->whatsappConfig?->id)
            ->unique();

        if ($configIds->count() !== 1 || $configIds->first() === null) {
            return response()->json([
                'message' => 'Todas las conversaciones deben pertenecer al mismo canal de WhatsApp.',
            ], 422);
        }

        $template = WhatsAppTemplate::query()->findOrFail($validated['template_id']);

        if (! $template->status->isApproved() || $template->whatsapp_config_id !== $configIds->first()) {
            return response()->json([
                'message' => 'La plantilla debe estar aprobada y pertenecer al canal seleccionado.',
            ], 422);
        }

        $components = $validated['components'] ?? [];

        foreach ($authorized->values() as $index => $conversation) {
            SendBroadcastMessageJob::dispatch(
                $conversation->id,
                $template->id,
                $components,
                $user->id,
                $user->tenant_id,
            )->delay(now()->addMilliseconds($index * 50));
        }

        return response()->json([
            'queued' => $authorized->count(),
            'failed' => count($validated['ids']) - $authorized->count(),
        ]);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
        ]);

        $conversations = Conversation::query()->whereIn('id', $validated['ids'])->get();

        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('delete', $conversation));

        $deleted = 0;
        foreach ($authorized as $conversation) {
            $conversation->delete();
            $deleted++;
        }

        return response()->json([
            'deleted' => $deleted,
            'failed' => count($validated['ids']) - $deleted,
        ]);
    }

    /**
     * Máximo de conversaciones a sincronizar como "visto" en Meta por request de bulk.
     * El throughput de Cloud API (80 mps por número, inbound + outbound) es compartido
     * con los mensajes reales, así que se acota para no consumir esa cuota.
     */
    private const BULK_READ_META_SYNC_CAP = 20;

    /**
     * Ventana en la que Meta acepta marcar un mensaje entrante como leído.
     * Fuera de ella la API responde "(#100) Message ID does not exist".
     */
    private const META_READ_WINDOW_HOURS = 24;

    public function bulkMarkRead(Request $request, WhatsAppMessageService $whatsappService): JsonResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:5000'],
            'ids.*' => ['integer'],
            'read' => ['required', 'boolean'],
        ]);

        $conversations = Conversation::query()
            ->with('channel')
            ->whereIn('id', $validated['ids'])
            ->get();

        $authorized = $conversations->filter(fn (Conversation $conversation) => $user->can('view', $conversation));

        if ($validated['read']) {
            $this->bulkMarkConversationsRead($authorized, $whatsappService);
        } else {
            $this->bulkMarkConversationsUnread($authorized);
        }

        return response()->json([
            'updated' => $authorized->count(),
            'failed' => count($validated['ids']) - $authorized->count(),
            'read' => $validated['read'],
        ]);
    }

    /**
     * Marca como leídas en bloque. Sincroniza el estado "visto" con Meta solo para
     * un subconjunto acotado de conversaciones recientes, para evitar errores por
     * message IDs expirados y no agotar el throughput de la Cloud API.
     *
     * @param  Collection<int, Conversation>  $conversations
     */
    private function bulkMarkConversationsRead(Collection $conversations, WhatsAppMessageService $whatsappService): void
    {
        $conversationIds = $conversations->pluck('id');

        if ($conversationIds->isEmpty()) {
            return;
        }

        $conversationsWithUnread = Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('direction', MessageDirection::INBOUND)
            ->whereNull('read_at')
            ->distinct()
            ->pluck('conversation_id');

        $manuallyUnreadIds = $conversations
            ->filter(fn (Conversation $conversation) => $conversation->manual_unread)
            ->pluck('id');

        if ($conversationsWithUnread->isEmpty() && $manuallyUnreadIds->isEmpty()) {
            return;
        }

        $metaSyncTargets = $this->resolveRecentMetaReadTargets($conversationsWithUnread);

        if ($conversationsWithUnread->isNotEmpty()) {
            Message::query()
                ->whereIn('conversation_id', $conversationsWithUnread)
                ->where('direction', MessageDirection::INBOUND)
                ->whereNull('read_at')
                ->update(['read_at' => now()]);
        }

        if ($manuallyUnreadIds->isNotEmpty()) {
            Conversation::query()
                ->whereIn('id', $manuallyUnreadIds)
                ->update(['manual_unread' => false]);
        }

        foreach ($conversations as $conversation) {
            $externalId = $metaSyncTargets->get($conversation->id);
            if ($externalId) {
                $whatsappService->markIncomingAsReadOnMeta($conversation, $externalId);
            }
        }
    }

    /**
     * Resuelve hasta BULK_READ_META_SYNC_CAP conversaciones cuyo último mensaje
     * entrante sin leer está dentro de la ventana aceptada por Meta, devolviendo
     * su external_id para sincronizar el "visto".
     *
     * @param  Collection<int, int>  $conversationIds
     * @return Collection<int, string> conversation_id => external_id
     */
    private function resolveRecentMetaReadTargets(Collection $conversationIds): Collection
    {
        return Message::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('direction', MessageDirection::INBOUND)
            ->whereNull('read_at')
            ->whereNotNull('external_id')
            ->where('created_at', '>=', now()->subHours(self::META_READ_WINDOW_HOURS))
            ->orderBy('created_at')
            ->get(['conversation_id', 'external_id'])
            ->groupBy('conversation_id')
            ->map(fn ($messages) => $messages->last()->external_id)
            ->take(self::BULK_READ_META_SYNC_CAP);
    }

    /**
     * Marca como no leídas en bloque mediante el flag manual_unread, que funciona
     * en cualquier conversación (incluso sin mensajes entrantes).
     *
     * @param  Collection<int, Conversation>  $conversations
     */
    private function bulkMarkConversationsUnread(Collection $conversations): void
    {
        $conversationIds = $conversations->pluck('id');

        if ($conversationIds->isEmpty()) {
            return;
        }

        Conversation::query()
            ->whereIn('id', $conversationIds)
            ->update(['manual_unread' => true]);
    }

    /** @param  array<string, mixed>  $extra */
    private function validateListFilters(Request $request, array $extra = []): void
    {
        $request->validate([
            ...$extra,
            'awaiting_human' => 'sometimes|boolean',
            'view' => ['sometimes', Rule::in(['inbox', 'unread', 'waiting', 'archived', 'review'])],
            'channel_ids' => ['sometimes', 'string', 'max:2000', 'regex:/^\d+(,\d+)*$/', function (string $attribute, mixed $value, \Closure $fail) {
                if (substr_count((string) $value, ',') >= 200) {
                    $fail('channel_ids admite hasta 200 canales.');
                }
            }],
            'groups_only' => 'sometimes|boolean',
            'stages' => 'sometimes|string|max:1000',
            'ads' => 'sometimes|string|max:2000',
            'term' => 'sometimes|nullable|string|max:100',
            'exclude_term' => 'sometimes|nullable|string|max:100',
        ]);
    }

    /**
     * Chats visibles para el usuario con los filtros de la bandeja aplicados
     * (todos salvo `search`, la búsqueda en mensajes), compartido por index y
     * counts. `$except` deja afuera filtros para contar sus opciones.
     *
     * @param  string|list<string>|null  $except
     */
    private function filteredConversations(Request $request, string|array|null $except = null): Builder
    {
        $except = (array) $except;
        $user = $request->user();
        $query = Conversation::query()->visibleTo($user);

        $filterByUserId = $request->query('user_id');
        if ($filterByUserId && $user->can('conversations.view_any')) {
            $query->where(fn ($inner) => $inner
                ->whereHas('users', fn ($users) => $users->where('users.id', $filterByUserId))
                ->orWhereHas('channel', fn ($channel) => $channel->where('user_id', $filterByUserId)));
        }

        if ($request->filled('contact_id')) {
            $query->where('contact_id', $request->query('contact_id'));
        }

        if ($request->filled('channel_ids') && ! in_array('channels', $except, true)) {
            $channelIds = array_values(array_unique(array_map('intval', explode(',', (string) $request->query('channel_ids')))));
            $query->whereIn('conversations.channel_id', $channelIds);
        }

        if ($request->boolean('groups_only')) {
            $query->where('conversations.kind', 'group');
        }

        if ($request->filled('tags')) {
            $query->withTagSlugs($this->parseTagSlugs((string) $request->query('tags')));
        }

        if ($request->filled('branch_id') && ($user->isTenantOwner() || $user->can('branches.view_all'))) {
            $query->where('conversations.branch_id', (int) $request->query('branch_id'));
        }

        // Derivadas que todavía esperan a una persona: la primera respuesta humana las cierra.
        if ($request->boolean('awaiting_human')) {
            $query->whereHas('humanHandoffs', fn ($handoffs) => $handoffs->whereIn('status', ['pending', 'acknowledged']));
        }

        $term = trim((string) $request->query('term', ''));
        if ($term !== '') {
            $query->where(fn (Builder $inner) => $this->matchTerm($inner, $term));
        }

        // La búsqueda en mensajes deja afuera lo que ya encontró `term`: así cada chat aparece una sola vez.
        $excludedTerm = trim((string) $request->query('exclude_term', ''));
        if ($excludedTerm !== '') {
            $query->whereNot(fn (Builder $inner) => $this->matchTerm($inner, $excludedTerm));
        }

        if ($request->filled('ads') && ! in_array('ads', $except, true)) {
            $this->applyAdFilter($query, (string) $request->query('ads'));
        }

        if ($request->filled('view') && ! in_array('view', $except, true)) {
            $this->applyViewFilter($query, (string) $request->query('view'));
        }

        if (! in_array('stages', $except, true)) {
            $this->applyStageFilter($query, $request);
        }

        return $query;
    }

    /**
     * Búsqueda de la bandeja: nombre o teléfono del contacto, asunto del grupo,
     * nombre del canal o último mensaje. Un texto con forma de teléfono también
     * compara sólo dígitos ("11 5555" encuentra "+541155550000").
     */
    private function matchTerm(Builder $query, string $term): void
    {
        $like = $query->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $pattern = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
        $digits = preg_replace('/\D/', '', $term);
        $isPhone = $digits !== '' && preg_match('/^[\d\s()+-]+$/', $term) === 1;
        $matches = fn (string $column) => "{$column} {$like} ? escape '\\'";

        // COALESCE: con NULL la comparación da NULL y `exclude_term` dejaría afuera chats sin último mensaje.
        $query->whereRaw($matches("COALESCE(conversations.last_message_content, '')"), [$pattern])
            ->orWhereHas('contact', fn (Builder $contact) => $contact
                ->where(fn (Builder $fields) => $fields
                    ->whereRaw($matches('name'), [$pattern])
                    ->orWhereRaw($matches('phone'), [$pattern])
                    ->when($isPhone, fn (Builder $phone) => $phone->orWhereRaw(
                        "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, '+', ''), ' ', ''), '-', ''), '(', ''), ')', '') LIKE ?",
                        ['%'.$digits.'%'],
                    ))))
            ->orWhereHas('whatsappGroup', fn (Builder $group) => $group->whereRaw($matches('subject'), [$pattern]))
            ->orWhereHas('channel', fn (Builder $channel) => $channel->whereRaw($matches('name'), [$pattern]));
    }

    /** `ads=any,<ad_id>`: el chat vino de algún anuncio, o de alguno de esos. */
    private function applyAdFilter(Builder $query, string $ads): void
    {
        $tokens = array_values(array_filter(array_map('trim', explode(',', $ads))));
        if ($tokens === []) {
            return;
        }

        $query->whereHas('adReferrals', fn ($referrals) => in_array('any', $tokens, true)
            ? $referrals
            : $referrals->whereIn('ad_id', $tokens));
    }

    /** Vistas de la bandeja; "Por revisar" muestra mails, no chats. */
    private function applyViewFilter(Builder $query, string $view): void
    {
        if ($view === 'review') {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($view === 'archived') {
            $query->whereNotNull('conversations.archived_at');

            return;
        }

        $query->whereNull('conversations.archived_at');

        if ($view === 'unread') {
            $query->where(fn ($inner) => $inner
                ->where('conversations.manual_unread', true)
                ->orWhereHas('messages', fn ($messages) => $messages
                    ->where('direction', MessageDirection::INBOUND)
                    ->whereNull('mail_parent_message_id')
                    ->whereNull('read_at')
                    ->whereNull('deleted_at')));
        } elseif ($view === 'waiting') {
            $query->whereHas('humanHandoffs', fn ($handoffs) => $handoffs->whereIn('status', ['pending', 'acknowledged']));
        }
    }

    /**
     * `stages=<id>,<id>,none`: el chat tiene alguna oportunidad listada en esas
     * etapas o, con `none`, ninguna con etapa. Ids ajenos no matchean nada.
     */
    private function applyStageFilter(Builder $query, Request $request): void
    {
        $tokens = array_values(array_filter(array_map('trim', explode(',', (string) $request->query('stages', '')))));
        if ($tokens === []) {
            return;
        }

        $user = $request->user();
        $includeNone = in_array('none', $tokens, true);
        $stageIds = array_values(array_map('intval', array_filter($tokens, 'ctype_digit')));

        $query->where(function (Builder $inner) use ($stageIds, $includeNone, $user) {
            $inner->whereRaw('1 = 0');
            if ($stageIds !== []) {
                $inner->orWhereHas('opportunities', fn ($opportunities) => $opportunities->listedFor($user)
                    ->whereIn('pipeline_stage_id', $stageIds));
            }
            if ($includeNone) {
                $inner->orWhereDoesntHave('opportunities', fn ($opportunities) => $this->stagedOpportunities($opportunities, $user));
            }
        });
    }

    /** Las oportunidades que ubican al chat en una etapa. */
    private function stagedOpportunities(Builder $opportunities, User $user): Builder
    {
        return $opportunities->listedFor($user)->whereNotNull('pipeline_stage_id');
    }

    private function parseTagSlugs(string $tags): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $tags))));
    }
}

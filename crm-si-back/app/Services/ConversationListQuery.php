<?php

namespace App\Services;

use App\Enums\MessageDirection;
use App\Models\ContactPriority;
use App\Models\Conversation;
use App\Models\User;
use App\Support\ReportPeriod;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

/**
 * Chats visibles para un usuario con los filtros de la bandeja. Lo comparten
 * la lista, sus conteos y las acciones en lote sobre "todos los que coinciden",
 * así las tres ven el mismo conjunto.
 */
class ConversationListQuery
{
    /**
     * Reglas de los filtros. `$prefix` las anida (p. ej. `matching.` en el cuerpo de una acción en lote).
     *
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = ''): array
    {
        $rules = [
            'awaiting_human' => 'sometimes|boolean',
            'view' => ['sometimes', Rule::in(['inbox', 'unread', 'waiting', 'priority', 'delayed', 'archived', 'review'])],
            'channel_ids' => ['sometimes', 'string', 'max:2000', 'regex:/^\d+(,\d+)*$/', function (string $attribute, mixed $value, \Closure $fail) {
                if (substr_count((string) $value, ',') >= 200) {
                    $fail('channel_ids admite hasta 200 canales.');
                }
            }],
            'groups_only' => 'sometimes|boolean',
            'tags' => 'sometimes|nullable|string',
            'stages' => 'sometimes|string|max:1000',
            'ads' => 'sometimes|string|max:2000',
            'priorities' => 'sometimes|string|max:1000',
            'term' => 'sometimes|nullable|string|max:100',
            'exclude_term' => 'sometimes|nullable|string|max:100',
            // Selector de Períodos sobre el último mensaje del chat (V5.28).
            ...ReportPeriod::listRules(),
        ];

        return collect($rules)->mapWithKeys(fn ($rule, string $key) => [$prefix.$key => $rule])->all();
    }

    /** Claves de filtro que entiende `build`. */
    public static function filterKeys(): array
    {
        return array_keys(self::rules());
    }

    /**
     * Todos los filtros salvo `search` (la búsqueda en mensajes). `$except`
     * deja afuera filtros para contar sus opciones.
     *
     * @param  array<string, mixed>  $params  Los filtros como llegan en la URL.
     * @param  string|list<string>|null  $except
     */
    public function build(User $user, array $params, string|array|null $except = null): Builder
    {
        $except = (array) $except;
        $query = Conversation::query()->visibleTo($user);

        $filterByUserId = $params['user_id'] ?? null;
        if ($filterByUserId && $user->can('conversations.view_any')) {
            $query->where(fn ($inner) => $inner
                ->whereHas('users', fn ($users) => $users->where('users.id', $filterByUserId))
                ->orWhereHas('channel', fn ($channel) => $channel->where('user_id', $filterByUserId)));
        }

        if ($this->filled($params, 'contact_id')) {
            $query->where('contact_id', $params['contact_id']);
        }

        if ($this->filled($params, 'channel_ids') && ! in_array('channels', $except, true)) {
            $channelIds = array_values(array_unique(array_map('intval', explode(',', (string) $params['channel_ids']))));
            $query->whereIn('conversations.channel_id', $channelIds);
        }

        if ($this->boolean($params, 'groups_only')) {
            $query->where('conversations.kind', 'group');
        }

        if ($this->filled($params, 'tags')) {
            $query->withTagSlugs($this->splitTokens((string) $params['tags']));
        }

        if ($this->filled($params, 'branch_id') && ($user->isTenantOwner() || $user->can('branches.view_all'))) {
            $query->where('conversations.branch_id', (int) $params['branch_id']);
        }

        // Derivadas que todavía esperan a una persona: la primera respuesta humana las cierra.
        if ($this->boolean($params, 'awaiting_human')) {
            $query->whereHas('humanHandoffs', fn ($handoffs) => $handoffs->whereIn('status', ['pending', 'acknowledged']));
        }

        $term = trim((string) ($params['term'] ?? ''));
        if ($term !== '') {
            $query->where(fn (Builder $inner) => $this->matchTerm($inner, $term));
        }

        // La búsqueda en mensajes deja afuera lo que ya encontró `term`: así cada chat aparece una sola vez.
        $excludedTerm = trim((string) ($params['exclude_term'] ?? ''));
        if ($excludedTerm !== '') {
            $query->whereNot(fn (Builder $inner) => $this->matchTerm($inner, $excludedTerm));
        }

        // Fecha del último mensaje, con el mismo COALESCE que ordena la bandeja
        // (un chat sin mensajes cuenta desde que se creó). En la zona del tenant.
        if (! in_array('periodo', $except, true)) {
            ReportPeriod::applyRange($query, 'COALESCE(conversations.last_message_at, conversations.created_at)', ReportPeriod::listRange(
                isset($params['periodo']) ? (string) $params['periodo'] : null,
                $user->tenant,
                isset($params['desde']) ? (string) $params['desde'] : null,
                isset($params['hasta']) ? (string) $params['hasta'] : null,
            ));
        }

        if ($this->filled($params, 'priorities') && ! in_array('priorities', $except, true)) {
            $this->applyPriorityFilter($query, (string) $params['priorities'], $user);
        }

        if ($this->filled($params, 'ads') && ! in_array('ads', $except, true)) {
            $this->applyAdFilter($query, (string) $params['ads']);
        }

        if ($this->filled($params, 'view') && ! in_array('view', $except, true)) {
            $this->applyViewFilter($query, (string) $params['view'], $user);
        }

        if (! in_array('stages', $except, true)) {
            $this->applyStageFilter($query, (string) ($params['stages'] ?? ''), $user);
        }

        return $query;
    }

    /**
     * Vistas de la bandeja; "Por revisar" muestra mails, no chats.
     * Prioritarios y Demorados son filtros: el chat sigue en la bandeja.
     * Demorados necesita al usuario (minutos de demora de su workspace).
     */
    public function applyViewFilter(Builder $query, string $view, ?User $user = null): void
    {
        if ($view === 'priority') {
            app(ConversationReplyState::class)->applyPriorityFilter($query);

            return;
        }

        if ($view === 'delayed') {
            if ($user === null) {
                $query->whereRaw('1 = 0');

                return;
            }
            app(ConversationReplyState::class)->applyDelayedFilter($query, $user->tenant->chatDelayMinutes());

            return;
        }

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

    /** Las oportunidades que ubican al chat en una etapa. */
    public function stagedOpportunities(Builder $opportunities, User $user): Builder
    {
        return $opportunities->listedFor($user)->whereNotNull('pipeline_stage_id');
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

    /**
     * `priorities=<id>,<id>`: prioridad del cliente del chat. Un contacto sin
     * prioridad cuenta como «Baja», así que elegir Baja también trae a esos.
     * Los grupos no tienen contacto: no entran.
     */
    private function applyPriorityFilter(Builder $query, string $priorities, User $user): void
    {
        $ids = array_values(array_map('intval', array_filter($this->splitTokens($priorities), 'ctype_digit')));
        if ($ids === []) {
            return;
        }

        $includesLow = ContactPriority::query()
            ->where('tenant_id', $user->tenant_id)
            ->whereIn('id', $ids)
            ->where('system_key', 'baja')
            ->exists();

        $query->whereHas('contact', fn (Builder $contact) => $contact->where(fn (Builder $inner) => $inner
            ->whereIn('priority_id', $ids)
            ->when($includesLow, fn (Builder $low) => $low->orWhereNull('priority_id'))));
    }

    /** `ads=any,<ad_id>`: el chat vino de algún anuncio, o de alguno de esos. */
    private function applyAdFilter(Builder $query, string $ads): void
    {
        $tokens = $this->splitTokens($ads);
        if ($tokens === []) {
            return;
        }

        $query->whereHas('adReferrals', fn ($referrals) => in_array('any', $tokens, true)
            ? $referrals
            : $referrals->whereIn('ad_id', $tokens));
    }

    /**
     * `stages=<id>,<id>,none`: el chat tiene alguna oportunidad listada en esas
     * etapas o, con `none`, ninguna con etapa. Ids ajenos no matchean nada.
     */
    private function applyStageFilter(Builder $query, string $stages, User $user): void
    {
        $tokens = $this->splitTokens($stages);
        if ($tokens === []) {
            return;
        }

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

    /** @return list<string> */
    private function splitTokens(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    /** @param  array<string, mixed>  $params */
    private function filled(array $params, string $key): bool
    {
        $value = $params[$key] ?? null;

        return $value !== null && (! is_string($value) || trim($value) !== '');
    }

    /** @param  array<string, mixed>  $params */
    private function boolean(array $params, string $key): bool
    {
        return filter_var($params[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
    }
}

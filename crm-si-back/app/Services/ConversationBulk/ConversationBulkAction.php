<?php

namespace App\Services\ConversationBulk;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Una acción en lote sobre chats. Se aplica por tramos, en el request o en un
 * job que puede cortarse y seguir: lo que deba sumarse entre tramos va en `$state`.
 */
interface ConversationBulkAction
{
    /** Clave del contador de éxitos en la respuesta (`updated`, `deleted`, `queued`). */
    public function successKey(): string;

    /**
     * Reglas de los parámetros propios de la acción (sin el objetivo).
     *
     * @return array<string, mixed>
     */
    public function rules(User $user): array;

    /**
     * Chequeos sobre el conjunto antes de tocar nada. Devuelve el motivo para
     * rechazarlo (422) o null; puede abortar con otro status.
     *
     * @param  array<string, mixed>  $params
     */
    public function precheck(User $user, ConversationBulkTarget $target, Builder $conversations, int $count, array $params): ?string;

    /** Relaciones que `apply` necesita cargadas. */
    public function prepare(Builder $conversations): void;

    /**
     * Aplica a un tramo y devuelve a cuántos chats; los demás cuentan como fallidos.
     *
     * @param  Collection<int, \App\Models\Conversation>  $conversations
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $state
     */
    public function apply(User $user, Collection $conversations, array $params, array &$state): int;

    /**
     * Campos propios de la respuesta, además de éxitos y fallidos.
     *
     * @param  array<string, mixed>  $params
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public function summarize(array $params, array $state): array;
}

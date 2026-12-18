<?php

namespace App\Services\ConversationBulk;

use App\Models\Conversation;
use App\Models\User;
use App\Services\ConversationListQuery;
use Illuminate\Database\Eloquent\Builder;

/**
 * Sobre qué chats corre una acción en lote: los tildados (`ids`) o todos los
 * que coinciden con los filtros de la bandeja (`matching`), menos los
 * destildados (`excluded_ids`). El segundo se resuelve al ejecutar, pero sólo
 * entre los chats que ya existían al pedirla (`untilId`): uno que llega
 * después no se elimina ni recibe una difusión que nadie confirmó para él.
 */
final class ConversationBulkTarget
{
    /** Tildando a mano no se pasa de las páginas cargadas. */
    public const MAX_IDS = 5000;

    /**
     * @param  list<int>|null  $ids
     * @param  array<string, mixed>|null  $matching
     * @param  list<int>  $excludedIds
     */
    private function __construct(
        public readonly ?array $ids,
        public readonly ?array $matching,
        public readonly array $excludedIds,
        public readonly ?int $untilId,
    ) {}

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        $matching = ConversationListQuery::rules('matching.');
        // La vista es parte de lo que se eligió: sin ella "todos" incluiría los archivados.
        $matching['matching.view'][0] = 'required_with:matching';

        return [
            'ids' => ['required_without:matching', 'prohibits:matching', 'array', 'min:1', 'max:'.self::MAX_IDS],
            'ids.*' => ['integer'],
            'matching' => ['required_without:ids', 'array'],
            ...$matching,
            'excluded_ids' => ['sometimes', 'array', 'prohibits:ids', 'max:'.self::MAX_IDS],
            'excluded_ids.*' => ['integer'],
        ];
    }

    /** @param  array<string, mixed>  $validated */
    public static function fromValidated(array $validated): self
    {
        if (isset($validated['ids'])) {
            return new self(array_map('intval', $validated['ids']), null, [], null);
        }

        return new self(
            null,
            array_intersect_key($validated['matching'], array_flip(ConversationListQuery::filterKeys())),
            array_map('intval', $validated['excluded_ids'] ?? []),
            (int) Conversation::query()->max('id'),
        );
    }

    /** @param  array{ids: list<int>|null, matching: array<string, mixed>|null, excluded_ids: list<int>, until_id: int|null}  $data */
    public static function fromArray(array $data): self
    {
        return new self($data['ids'], $data['matching'], $data['excluded_ids'], $data['until_id']);
    }

    /** @return array{ids: list<int>|null, matching: array<string, mixed>|null, excluded_ids: list<int>, until_id: int|null} */
    public function toArray(): array
    {
        return [
            'ids' => $this->ids,
            'matching' => $this->matching,
            'excluded_ids' => $this->excludedIds,
            'until_id' => $this->untilId,
        ];
    }

    public function isMatching(): bool
    {
        return $this->matching !== null;
    }

    /**
     * Los tildados se buscan tal cual (los ajenos no aparecen y cuentan como
     * fallidos); "todos" son los que el usuario ve con esos filtros. El
     * workspace va explícito: en el job no hay pedido y el TenantScope depende
     * de quién esté autenticado.
     */
    public function query(User $user, ConversationListQuery $listQuery): Builder
    {
        if ($this->ids !== null) {
            return Conversation::query()
                ->where('conversations.tenant_id', $user->tenant_id)
                ->whereIn('conversations.id', $this->ids);
        }

        return $listQuery->build($user, $this->matching)
            ->where('conversations.tenant_id', $user->tenant_id)
            ->where('conversations.id', '<=', $this->untilId)
            ->when($this->excludedIds !== [], fn (Builder $query) => $query->whereNotIn('conversations.id', $this->excludedIds));
    }
}

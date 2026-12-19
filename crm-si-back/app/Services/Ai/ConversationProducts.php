<?php

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;

/**
 * Productos que el agente usó en una conversación (fichas, cotizaciones,
 * formularios de compra), los más recientes primero, por 24 h. Van al
 * catálogo del prompt: la búsqueda por palabras sigue los últimos mensajes
 * del cliente y, cuando la charla pasaba a direcciones o códigos postales,
 * el producto del que se venía hablando salía del prompt y el agente no
 * podía cotizarlo ni venderlo (no inventa IDs).
 */
class ConversationProducts
{
    private const MAX = 12;

    /** @param  list<int>  $productIds  en orden de relevancia */
    public function remember(int $conversationId, array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        $ids = array_values(array_unique([...$productIds, ...$this->recall($conversationId)]));
        Cache::put($this->key($conversationId), array_slice($ids, 0, self::MAX), now()->addDay());
    }

    /** @return list<int> */
    public function recall(int $conversationId): array
    {
        $ids = Cache::get($this->key($conversationId));

        return is_array($ids) ? $ids : [];
    }

    private function key(int $conversationId): string
    {
        return "ai:conversation-products:{$conversationId}";
    }
}

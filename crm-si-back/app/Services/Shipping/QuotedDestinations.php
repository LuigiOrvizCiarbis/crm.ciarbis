<?php

namespace App\Services\Shipping;

use Illuminate\Support\Facades\Cache;

/**
 * Último destino cotizado por el agente en una conversación (24 h), para
 * precargarlo en el formulario de compra. No se guarda en el contacto: es lo
 * que el cliente dijo en la charla, no un dato confirmado.
 */
class QuotedDestinations
{
    public function remember(int $conversationId, ShippingDestination $destination): void
    {
        Cache::put($this->key($conversationId), [
            'postal_code' => $destination->postalCode,
            'state' => $destination->state,
            'city' => $destination->city,
        ], now()->addDay());
    }

    /** @return ?array{postal_code: string, state: string, city: string} */
    public function recall(int $conversationId): ?array
    {
        $destination = Cache::get($this->key($conversationId));

        return is_array($destination) ? $destination : null;
    }

    /** El cliente cargó una dirección real en el formulario: reemplaza lo cotizado. */
    public function forget(int $conversationId): void
    {
        Cache::forget($this->key($conversationId));
    }

    private function key(int $conversationId): string
    {
        return "shipping-quote:destination:{$conversationId}";
    }
}

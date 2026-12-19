<?php

namespace App\Services\Shipping;

use App\Models\Conversation;
use App\Models\Product;
use App\Models\WooCommerceConfig;
use App\Services\Ai\ConversationProducts;
use App\Services\Commerce\WooCommerceCheckoutGateway;
use App\Services\WooCommerceCatalogWriter;

/**
 * Ofrece la cotización de envíos cuando el tenant tiene una tienda conectada,
 * con productos sincronizados y envíos configurados. Elige la implementación
 * según la plataforma de la tienda (hoy sólo WooCommerce).
 */
class ShippingQuoteToolsetFactory
{
    public function __construct(
        private readonly WooCommerceCheckoutGateway $gateway,
        private readonly QuotedDestinations $destinations,
        private readonly ConversationProducts $products,
    ) {}

    public function forConversation(Conversation $conversation, bool $offersHandoff): ?ShippingQuoteToolset
    {
        $quoter = $this->quoterFor($conversation->tenant_id);

        return $quoter === null ? null : new ShippingQuoteToolset($conversation, $quoter, $this->destinations, $this->products, $offersHandoff);
    }

    private function quoterFor(int $tenantId): ?ShippingQuoter
    {
        $config = WooCommerceConfig::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();

        if (! $config?->enabled || ! $config->hasCredentials()) {
            return null;
        }

        $synced = Product::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('source', WooCommerceCatalogWriter::SOURCE)
            ->where('is_active', true)
            ->exists();

        // Sin respuesta sobre los envíos (null) se ofrece igual: la
        // herramienta maneja la falla con el mensaje de respaldo.
        if (! $synced || $this->gateway->shippingAvailability($config) === false) {
            return null;
        }

        return new WooCommerceShippingQuoter($config, $this->gateway);
    }
}

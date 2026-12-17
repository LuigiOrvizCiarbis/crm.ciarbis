<?php

namespace App\Services\Shipping;

use App\Models\Product;
use App\Models\WooCommerceConfig;
use App\Services\Commerce\CheckoutException;
use App\Services\Commerce\WooCommerceCheckoutGateway;
use App\Services\WooCommerceCatalogWriter;
use Illuminate\Support\Str;

/**
 * Cotiza con la Store API de WooCommerce, en un carrito nuevo, igual que el
 * formulario de compra: las tarifas son las que calculan los métodos de envío
 * de la tienda. Sólo cotiza al país de la tienda.
 */
class WooCommerceShippingQuoter implements ShippingQuoter
{
    private ?string $country = null;

    /** @var ?list<array{id: string, title: string}> */
    private ?array $states = null;

    public function __construct(
        private readonly WooCommerceConfig $config,
        private readonly WooCommerceCheckoutGateway $gateway,
    ) {}

    public function states(): array
    {
        if ($this->states === null) {
            try {
                $this->states = $this->gateway->states($this->config, $this->country());
            } catch (CheckoutException) {
                $this->states = [];
            }
        }

        return $this->states;
    }

    public function supports(Product $product): bool
    {
        return $product->source === WooCommerceCatalogWriter::SOURCE && is_numeric($product->external_id);
    }

    public function destination(string $postalCode, string $province, string $city): ShippingDestination
    {
        $country = $this->country();
        $province = trim($province);
        $states = $this->states();

        if ($states === []) {
            $state = $province;
            $stateName = $province;
        } else {
            $wanted = $this->comparable($province);
            $match = collect($states)->first(fn (array $state) => $this->comparable($state['title']) === $wanted
                || $this->comparable($state['id']) === $wanted)
                ?? throw new ShippingQuoteException("No reconozco la provincia «{$province}».");
            $state = $match['id'];
            $stateName = $match['title'];
        }

        return new ShippingDestination(
            $country,
            ShippingDestination::normalizePostalCode($country, $postalCode),
            $state,
            $stateName,
            trim($city),
        );
    }

    public function quote(array $items, ShippingDestination $destination): array
    {
        $lines = array_map(fn (array $item) => [
            'product_id' => $item['product']->id,
            'variant_id' => $item['variant']?->id,
            'quantity' => $item['quantity'],
        ], $items);

        try {
            $quote = $this->gateway->quote($this->config, $this->gateway->cartLines($this->config->tenant_id, $lines), [
                'country' => $destination->country,
                'state' => $destination->state,
                'postcode' => $destination->postalCode,
                'city' => $destination->city,
                'address_1' => '',
            ], null);
        } catch (CheckoutException $e) {
            throw new ShippingQuoteException($e->getMessage(), previous: $e);
        }

        return [
            'currency' => (string) $quote['currency'],
            'minor' => (int) $quote['minor'],
            'rates' => array_map(fn (array $rate) => [
                'label' => (string) $rate['label'],
                'cost' => (float) $rate['cost'],
                'delivery_time' => (string) $rate['delivery_time'],
            ], $quote['rates']),
        ];
    }

    private function country(): string
    {
        return $this->country ??= $this->gateway->defaultCountry($this->config);
    }

    private function comparable(string $value): string
    {
        return Str::of($value)->ascii()->lower()->squish()->toString();
    }
}

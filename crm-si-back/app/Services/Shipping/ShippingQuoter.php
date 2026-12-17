<?php

namespace App\Services\Shipping;

use App\Models\Product;
use App\Models\ProductVariant;

/**
 * Cotización de envíos contra la tienda del tenant. Cada plataforma de tienda
 * (hoy WooCommerce) la implementa con sus propias APIs; la herramienta del
 * agente no conoce la plataforma.
 */
interface ShippingQuoter
{
    /**
     * Provincias del país de la tienda; vacío si la tienda no las define.
     *
     * @return list<array{id: string, title: string}>
     */
    public function states(): array;

    /** Si el producto viene de esta tienda y se puede cotizar con ella. */
    public function supports(Product $product): bool;

    /**
     * Arma el destino a partir de lo que dijo el cliente.
     *
     * @throws ShippingQuoteException si la provincia no es una de states()
     */
    public function destination(string $postalCode, string $province, string $city): ShippingDestination;

    /**
     * Tarifas para los productos en el destino, de la más barata a la más cara.
     *
     * @param  list<array{product: Product, variant: ?ProductVariant, quantity: int}>  $items
     * @return array{currency: string, minor: int, rates: list<array{label: string, cost: float, delivery_time: string}>}
     *
     * @throws ShippingQuoteException
     */
    public function quote(array $items, ShippingDestination $destination): array;
}

<?php

namespace App\Services\Shipping;

use App\Models\Conversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WhatsAppCheckout;
use App\Services\Ai\AiTool;
use App\Services\Ai\AiToolset;
use App\Services\Ai\ConversationProducts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Cotización de envíos para el agente, en cualquier canal: consulta la tienda
 * del tenant con los productos de la charla y el código postal y la provincia
 * del cliente. No conoce la plataforma de la tienda (ver ShippingQuoter).
 */
class ShippingQuoteToolset implements AiToolset
{
    public const QUOTE = 'cotizar_envio';

    private const MAX_RATES = 3;

    private const MAX_ITEMS = 10;

    /** Cotizaciones distintas (no cacheadas) por conversación y por hora. */
    private const MAX_QUOTES_PER_HOUR = 5;

    private const CACHE_MINUTES = 10;

    private const IN_STOCK = ['instock', 'onbackorder'];

    public function __construct(
        private readonly Conversation $conversation,
        private readonly ShippingQuoter $quoter,
        private readonly QuotedDestinations $destinations,
        private readonly ConversationProducts $products,
        private readonly bool $offersHandoff,
    ) {}

    public function definitions(): array
    {
        $states = array_column($this->quoter->states(), 'title');

        return [
            new AiTool(
                self::QUOTE,
                'Cotiza el costo y el plazo de envío de productos del catálogo a un código postal, con las tarifas reales de la tienda. '
                    .'Usala cuando el cliente pregunta cuánto sale o cuánto tarda el envío.',
                [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'minItems' => 1,
                            'maxItems' => self::MAX_ITEMS,
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer', 'description' => 'ID del producto del catálogo.'],
                                    'variant_id' => ['type' => 'integer', 'description' => 'ID de la variante (talle, color) si el cliente ya la eligió.'],
                                    'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 99],
                                ],
                                'required' => ['product_id', 'quantity'],
                            ],
                        ],
                        'postal_code' => ['type' => 'string', 'description' => 'Código postal del cliente.'],
                        'province' => $states === []
                            ? ['type' => 'string', 'description' => 'Provincia o estado del cliente.']
                            : ['type' => 'string', 'enum' => $states, 'description' => 'Provincia del cliente.'],
                        'city' => ['type' => 'string', 'description' => 'Ciudad o localidad, si el cliente la dijo.'],
                    ],
                    'required' => ['items', 'postal_code', 'province'],
                ],
                readOnly: true,
            ),
        ];
    }

    public function call(string $name, array $input): string
    {
        return $name === self::QUOTE ? $this->quote($input) : 'Herramienta desconocida.';
    }

    public function promptSection(): string
    {
        return "## Costos de envío\n"
            .'Si el cliente pregunta cuánto sale o cuánto tarda el envío, cotizalo con cotizar_envio usando los productos de la charla; '
            .'si no habló de ningún producto, preguntale cuál le interesa. Necesitás su código postal y su provincia: pedíselos si faltan. '
            .'No inventes costos ni plazos de envío. '
            .'Si también tenés enviar_formulario_compra, después de cotizar ofrecele mandarle el formulario para comprar.';
    }

    public function fallbackMessage(): ?string
    {
        return null;
    }

    public function deliveredReply(): ?string
    {
        return null;
    }

    private function quote(array $input): string
    {
        try {
            $destination = $this->quoter->destination(
                (string) ($input['postal_code'] ?? ''),
                (string) ($input['province'] ?? ''),
                (string) ($input['city'] ?? ''),
            );
        } catch (ShippingQuoteException $e) {
            return $e->getMessage().' Preguntale al cliente su provincia.';
        }

        if ($destination->postalCode === '') {
            return 'Falta el código postal: pedíselo al cliente.';
        }

        $resolved = $this->resolveItems((array) ($input['items'] ?? []));
        if (is_string($resolved)) {
            return $resolved;
        }
        $this->products->remember($this->conversation->id, array_map(fn (array $item) => $item['product']->id, $resolved));

        if (! collect($resolved)->contains(fn (array $item) => $item['product']->requires_shipping)) {
            return 'Esos productos no requieren envío.';
        }

        $cacheKey = $this->cacheKey($resolved, $destination);
        $quote = Cache::get($cacheKey);

        if (! is_array($quote)) {
            $limiterKey = "shipping-quote:conversation:{$this->conversation->id}";
            if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_QUOTES_PER_HOUR)) {
                return $this->unavailable('se alcanzó el límite de cotizaciones de esta conversación');
            }
            RateLimiter::hit($limiterKey, 3600);

            try {
                $quote = $this->quoter->quote($resolved, $destination);
            } catch (ShippingQuoteException $e) {
                return $this->unavailable($e->getMessage());
            } catch (Throwable $e) {
                Log::warning('ShippingQuoteToolset: error cotizando', [
                    'conversation_id' => $this->conversation->id,
                    'error' => $e->getMessage(),
                ]);

                return $this->unavailable('la tienda no respondió');
            }

            Cache::put($cacheKey, $quote, now()->addMinutes(self::CACHE_MINUTES));
        }

        $where = "CP {$destination->postalCode} ({$destination->stateName})";

        if ($quote['rates'] === []) {
            return "La tienda no tiene envíos a {$where}. Decíselo al cliente.";
        }

        $this->destinations->remember($this->conversation->id, $destination);

        $lines = array_map(function (array $rate) use ($quote) {
            $cost = $rate['cost'] > 0 ? WhatsAppCheckout::money($rate['cost'], $quote['minor']) : 'gratis';

            return "- {$rate['label']}: {$cost}".($rate['delivery_time'] !== '' ? " ({$rate['delivery_time']})" : '');
        }, array_slice($quote['rates'], 0, self::MAX_RATES));

        $assumed = array_values(array_filter(array_map(
            fn (array $item) => $item['assumed'] ? "«{$item['product']->name}» ({$this->variantLabel($item['variant'])})" : null,
            $resolved,
        )));

        return "Envío a {$where}:\n".implode("\n", $lines)
            .($assumed !== [] ? "\nCotizado con ".implode(', ', $assumed).': aclarale que puede variar levemente según la opción que elija.' : '')
            ."\nAclarale que es un costo estimado que se confirma al finalizar la compra.";
    }

    /**
     * Productos del tenant con la variante a cotizar: la elegida o, si no
     * eligió, la primera con stock (marcada como supuesta).
     *
     * @return list<array{product: Product, variant: ?ProductVariant, quantity: int, assumed: bool}>|string
     */
    private function resolveItems(array $items): array|string
    {
        $items = array_slice(array_values(array_filter($items, 'is_array')), 0, self::MAX_ITEMS);
        if ($items === []) {
            return 'Indicá qué productos cotizar.';
        }

        $products = Product::withoutGlobalScopes()
            ->where('tenant_id', $this->conversation->tenant_id)
            ->where('is_active', true)
            ->whereIn('id', array_map(fn (array $item) => (int) ($item['product_id'] ?? 0), $items))
            ->with(['variants' => fn ($query) => $query->withoutGlobalScopes()])
            ->get()
            ->keyBy('id');

        $resolved = [];
        foreach ($items as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $product = $products->get($productId);
            if ($product === null) {
                return "No encontré el producto {$productId} en el catálogo.";
            }
            if (! $this->quoter->supports($product)) {
                return "«{$product->name}» no es de la tienda online: no se puede cotizar su envío.";
            }

            $quantity = max(1, min(99, (int) ($item['quantity'] ?? 1)));
            $variant = null;
            $assumed = false;

            if ($product->variants->isNotEmpty()) {
                $variantId = isset($item['variant_id']) ? (int) $item['variant_id'] : null;
                $variant = $variantId !== null ? $product->variants->firstWhere('id', $variantId) : null;

                if ($variantId !== null && $variant === null) {
                    return "La variante {$variantId} no es de «{$product->name}».";
                }

                if ($variant === null) {
                    $variant = $product->variants->first(fn (ProductVariant $candidate) => in_array($candidate->stock_status, self::IN_STOCK, true));
                    if ($variant === null) {
                        return "«{$product->name}» no tiene variantes con stock.";
                    }
                    $assumed = true;
                }
            }

            $resolved[] = ['product' => $product, 'variant' => $variant, 'quantity' => $quantity, 'assumed' => $assumed];
        }

        return $resolved;
    }

    private function variantLabel(?ProductVariant $variant): string
    {
        $values = (array) ($variant?->attribute_values ?? []);

        return implode(', ', array_map(fn ($key, $value) => "{$key} {$value}", array_keys($values), $values));
    }

    /** @param  list<array{product: Product, variant: ?ProductVariant, quantity: int}>  $items */
    private function cacheKey(array $items, ShippingDestination $destination): string
    {
        $lines = array_map(fn (array $item) => $item['product']->id.':'.($item['variant']?->id ?? '').':'.$item['quantity'], $items);
        sort($lines);

        return 'shipping-quote:'.$this->conversation->tenant_id.':'.sha1(implode('|', $lines).'|'.$destination->postalCode.'|'.$destination->state);
    }

    /** Sin cotización: política de envíos del prompt, derivación o "se calcula al comprar". */
    private function unavailable(string $reason): string
    {
        $reason = rtrim($reason, '. ');

        return "No se pudo cotizar el envío: {$reason}. Si la información de la empresa de este prompt indica costos de envío, usala. "
            .($this->offersHandoff
                ? 'Si no, ofrecele al cliente que una persona del equipo le confirme el costo.'
                : 'Si no, decile que el costo exacto se calcula al finalizar la compra.');
    }
}

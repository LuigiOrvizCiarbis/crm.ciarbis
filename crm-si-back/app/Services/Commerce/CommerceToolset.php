<?php

namespace App\Services\Commerce;

use App\Models\Conversation;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\WhatsAppCheckout;
use App\Models\WooCommerceConfig;
use App\Services\Ai\AiTool;
use App\Services\Ai\AiToolset;
use App\Services\Ai\ConversationProducts;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\Observability\Langfuse\TraceReference;
use App\Services\WooCommerceCatalogWriter;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Herramientas de venta por WhatsApp: catálogo y fichas de productos,
 * formulario de compra y reenvío del link de pago. También le cuenta al
 * modelo el estado del pedido activo de la conversación.
 */
class CommerceToolset implements AiToolset
{
    public const SHOW_CATALOG = 'mostrar_catalogo';

    public const SHOW_PRODUCTS = 'mostrar_productos';

    public const SEND_CHECKOUT = 'enviar_formulario_compra';

    public const RESEND_PAYMENT_LINK = 'reenviar_link_pago';

    private const IN_STOCK = ['instock', 'onbackorder'];

    private const FALLBACKS = [
        self::SHOW_CATALOG => 'Te mandé el catálogo.',
        self::SHOW_PRODUCTS => 'Te mandé las opciones.',
        self::SEND_CHECKOUT => 'Te mandé el formulario para completar la compra.',
        self::RESEND_PAYMENT_LINK => 'Te reenvié el link de pago.',
    ];

    /**
     * Resultado para el modelo cuando las fichas no salen. No incluye el error de
     * Meta: el modelo lo leía como falta de stock y se lo decía al cliente.
     */
    private const CARDS_UNAVAILABLE = 'No se pudieron enviar las fichas por un problema técnico de WhatsApp; no tiene que ver con el stock ni con los precios. '
        .'No se lo menciones al cliente: contale los productos, talles y precios con los datos del catálogo y, cuando elija, usá enviar_formulario_compra.';

    private const CATALOG_UNAVAILABLE = 'No se pudo enviar el catálogo por un problema técnico de WhatsApp. '
        .'No se lo menciones al cliente: preguntale qué busca y mostrale esos productos con mostrar_productos.';

    private const MESSAGE_TOO_LONG = 'No se envió: el mensaje supera los '.WhatsAppProductMessageSender::BODY_MAX_LENGTH
        .' caracteres que permite WhatsApp. Acortalo y volvé a usar la herramienta.';

    private ?string $lastSuccess = null;

    /** Texto que salió con el catálogo o las fichas: con él no va otro mensaje. */
    private ?string $deliveredReply = null;

    public function __construct(
        private readonly Conversation $conversation,
        private readonly WooCommerceConfig $config,
        private readonly CatalogRetailerIds $retailerIds,
        private readonly WhatsAppProductMessageSender $products,
        private readonly WhatsAppCheckoutService $checkouts,
        private readonly WhatsAppCheckoutPaymentMessage $paymentMessage,
        private readonly ConversationProducts $conversationProducts,
    ) {}

    public function definitions(): array
    {
        return [
            new AiTool(
                self::SHOW_CATALOG,
                'Envía al cliente el catálogo completo de WhatsApp para que lo recorra y arme el carrito. '
                    .'Usala cuando pide ver el catálogo o todos los productos, o no sabe qué busca.',
                [
                    'type' => 'object',
                    'properties' => ['mensaje' => $this->messageParameter('el catálogo', WhatsAppProductMessageSender::CATALOG_BODY)],
                ],
            ),
            new AiTool(
                self::SHOW_PRODUCTS,
                'Envía al cliente fichas de productos del catálogo de WhatsApp para que vea fotos y talles y los agregue al carrito. '
                    .'Usala cuando el cliente pregunta por productos o quiere ver opciones.',
                [
                    'type' => 'object',
                    'properties' => [
                        'product_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'minItems' => 1,
                            'maxItems' => WhatsAppProductMessageSender::MAX_PRODUCTS,
                            'description' => 'ID de los productos del catálogo.',
                        ],
                        'variant_ids' => [
                            'type' => 'array',
                            'items' => ['type' => 'integer'],
                            'description' => 'ID de variantes (talles) puntuales: va una ficha por cada una. Si se omiten, va una sola ficha por producto.',
                        ],
                        'mensaje' => $this->messageParameter('las fichas', WhatsAppProductMessageSender::PRODUCTS_BODY),
                    ],
                    'required' => ['product_ids'],
                ],
            ),
            new AiTool(
                self::SEND_CHECKOUT,
                'Envía el formulario para completar la compra (envío y pago con Mercado Pago) con los productos y talles '
                    .'que el cliente ya eligió en la charla.',
                [
                    'type' => 'object',
                    'properties' => [
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'object',
                                'properties' => [
                                    'product_id' => ['type' => 'integer'],
                                    'variant_id' => ['type' => 'integer', 'description' => 'Obligatorio en productos con talles.'],
                                    'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 99],
                                ],
                                'required' => ['product_id', 'quantity'],
                            ],
                        ],
                    ],
                    'required' => ['items'],
                ],
            ),
            new AiTool(
                self::RESEND_PAYMENT_LINK,
                'Reenvía al cliente el botón de pago de Mercado Pago de su pedido pendiente. Usala si pide el link o dice que no lo encuentra.',
                ['type' => 'object', 'properties' => new \stdClass],
            ),
        ];
    }

    public function call(string $name, array $input): string
    {
        return match ($name) {
            self::SHOW_CATALOG => $this->showCatalog($input),
            self::SHOW_PRODUCTS => $this->showProducts($input),
            self::SEND_CHECKOUT => $this->sendCheckout($input),
            self::RESEND_PAYMENT_LINK => $this->resendPaymentLink(),
            default => 'Herramienta desconocida.',
        };
    }

    public function promptSection(): string
    {
        $section = "## Ventas por WhatsApp\n"
            .'Si pide ver el catálogo o no sabe qué busca, mandalo con mostrar_catalogo. '
            .'Para productos puntuales usá mostrar_productos; el cliente arma el carrito en WhatsApp y lo envía. '
            .'mostrar_catalogo y mostrar_productos mandan tu respuesta en el mismo mensaje que el catálogo o las fichas: '
            .'escribila en "mensaje"; después no sale otro texto. '
            // Las fichas ya muestran nombre y precio: repetirlos alarga el mensaje sin sumar nada.
            .'Que sea corta (qué le mandás y una pregunta para seguir) y sin repetir productos ni precios, que ya figuran en las fichas. '
            .'Si ya eligió productos y talles en la charla, usá enviar_formulario_compra. '
            .'La compra se cierra en este chat con ese formulario: aunque otras instrucciones digan que derives las compras a una persona, '
            .'no lo hagas por querer comprar; derivá sólo si el cliente lo pide o hay un problema que el formulario no resuelve. '
            .'Si quiere comprar pero no dijo el talle o la cantidad, preguntalo antes de mandar el formulario. '
            .'No pidas dirección ni datos de pago por chat. No inventes costos de envío: si no los cotizaste, se calculan en el formulario. '
            .'Usá los ID del catálogo.';

        $checkout = $this->activeCheckout();
        if ($checkout === null) {
            return $section;
        }

        return $section."\n\nPedido activo del cliente: ".$this->describe($checkout)."\n"
            .'Respondé sobre el pago y el envío con estos datos; nunca confirmes un pago que no figure como pagado. '
            .'Para reenviar el link usá reenviar_link_pago.';
    }

    public function fallbackMessage(): ?string
    {
        return $this->lastSuccess !== null && $this->deliveredReply === null ? self::FALLBACKS[$this->lastSuccess] : null;
    }

    public function deliveredReply(): ?string
    {
        return $this->deliveredReply;
    }

    /** @return array<string, mixed> */
    private function messageParameter(string $what, string $default): array
    {
        return [
            'type' => 'string',
            'maxLength' => WhatsAppProductMessageSender::BODY_MAX_LENGTH,
            'description' => "Tu respuesta al cliente: va en el mismo mensaje que {$what} y no se manda otro texto después. "
                ."Si la omitís se usa \"{$default}\".",
        ];
    }

    /** Texto del modelo para el catálogo o las fichas, o el fijo si no escribió uno. */
    private function body(array $input, string $default): string
    {
        $text = trim((string) ($input['mensaje'] ?? ''));

        return $text !== '' ? $text : $default;
    }

    /**
     * El texto del modelo sale con el catálogo o las fichas: el mensaje lleva
     * el trace de la respuesta, como uno de texto, para calificarlo en el chat.
     * Durante la generación la observación activa es la raíz del trace.
     */
    private function aiTrace(): ?TraceReference
    {
        return app(LangfuseTracer::class)->current()->reference();
    }

    private function showCatalog(array $input): string
    {
        $body = $this->body($input, WhatsAppProductMessageSender::CATALOG_BODY);
        if (mb_strlen($body) > WhatsAppProductMessageSender::BODY_MAX_LENGTH) {
            return self::MESSAGE_TOO_LONG;
        }

        try {
            $this->products->sendCatalog($this->conversation, $body, null, $this->aiTrace());
        } catch (Throwable $e) {
            $this->logFailure(self::SHOW_CATALOG, $e);

            return self::CATALOG_UNAVAILABLE;
        }

        $this->lastSuccess = self::SHOW_CATALOG;
        $this->deliveredReply = $body;

        return 'Catálogo enviado.';
    }

    private function showProducts(array $input): string
    {
        $body = $this->body($input, WhatsAppProductMessageSender::PRODUCTS_BODY);
        if (mb_strlen($body) > WhatsAppProductMessageSender::BODY_MAX_LENGTH) {
            return self::MESSAGE_TOO_LONG;
        }

        try {
            $productIds = array_slice(array_values(array_unique(array_map('intval', (array) ($input['product_ids'] ?? [])))), 0, WhatsAppProductMessageSender::MAX_PRODUCTS);
            $variantIds = array_map('intval', (array) ($input['variant_ids'] ?? []));

            $products = Product::withoutGlobalScopes()
                ->where('tenant_id', $this->conversation->tenant_id)
                ->where('source', WooCommerceCatalogWriter::SOURCE)
                ->where('is_active', true)
                ->whereIn('id', $productIds)
                ->with(['variants' => fn ($query) => $query->withoutGlobalScopes()->orderBy('id')])
                ->get()
                ->keyBy('id');
            // Aunque las fichas no salgan, el modelo le cuenta estos productos al cliente.
            $this->conversationProducts->remember($this->conversation->id, array_values(array_filter($productIds, fn (int $id) => $products->has($id))));

            // Fichas por producto en orden de preferencia: de cada grupo sale la primera que Meta acepte.
            $groups = [];
            $requested = [];
            foreach ($productIds as $productId) {
                $product = $products->get($productId);
                if ($product === null) {
                    continue;
                }
                $requested[] = $product->name;

                if ($product->variants->isEmpty()) {
                    $groups[] = $this->cards($product, [null]);

                    continue;
                }

                // Talles que pidió el modelo: una ficha por cada uno.
                $chosen = $product->variants->whereIn('id', $variantIds);
                if ($chosen->isNotEmpty()) {
                    foreach ($chosen as $variant) {
                        $groups[] = $this->cards($product, [$variant]);
                    }

                    continue;
                }

                // Sin talle elegido, una sola ficha: en el catálogo de Meta cada talle es un ítem
                // aparte y el producto salía repetido una vez por talle. Los otros talles con
                // stock quedan de reemplazo si Meta rechaza el primero.
                $groups[] = $this->cards($product, $product->variants
                    ->filter(fn (ProductVariant $variant) => in_array($variant->stock_status, self::IN_STOCK, true))
                    ->all());
            }

            $groups = array_values(array_filter($groups));
            if ($groups === []) {
                return 'No se pudo enviar: no encontré esos productos con stock en el catálogo.';
            }
            // retailer id → ficha: para decirle al modelo qué fichas llegaron de verdad.
            $cards = array_replace(...$groups);

            $message = $this->products->sendProducts($this->conversation, $body, $groups, null, $this->aiTrace());
        } catch (CatalogUnavailableException|CatalogItemsUnavailableException) {
            return self::CARDS_UNAVAILABLE;
        } catch (Throwable $e) {
            $this->logFailure(self::SHOW_PRODUCTS, $e);

            return self::CARDS_UNAVAILABLE;
        }

        $this->lastSuccess = self::SHOW_PRODUCTS;

        return $this->sentProductsSummary($requested, $cards, (array) ($message->interactive['retailer_ids'] ?? []), $products->count() < count($productIds), $body);
    }

    /**
     * Fichas del producto por retailer id; sin retailer id no hay ficha.
     *
     * @param  array<?ProductVariant>  $variants
     * @return array<int|string, array{name: string, variant: ?string, price: ?string, image_url: ?string}>
     */
    private function cards(Product $product, array $variants): array
    {
        $cards = [];
        foreach ($variants as $variant) {
            $retailerId = $this->retailerIds->forProduct($product, $variant, $this->config);
            if ($retailerId !== null) {
                $cards[$retailerId] = $this->card($product, $variant);
            }
        }

        return $cards;
    }

    /** @return array{name: string, variant: ?string, price: ?string, image_url: ?string} */
    private function card(Product $product, ?ProductVariant $variant): array
    {
        $attributes = (array) ($variant?->attribute_values ?? []);
        $label = implode(' · ', array_map(fn ($name, $value) => "{$name}: {$value}", array_keys($attributes), $attributes));

        return [
            'name' => $product->name,
            'variant' => $label !== '' ? $label : null,
            'price' => $variant?->price ?? $product->price,
            'image_url' => $variant?->image_url ?? ($product->custom_data['image_url'] ?? null),
        ];
    }

    /**
     * Qué fichas llegaron al cliente. El envío descarta productos sin stock o
     * no habilitados en WhatsApp: sin esto el modelo afirmaba haber mandado
     * fichas que nunca llegaron. Si faltó alguno, el modelo sigue para avisarlo.
     *
     * @param  list<string>  $requested  nombres de los productos pedidos que existen en el catálogo
     * @param  array<int|string, array{name: string}>  $cards  retailer id → ficha de lo que se intentó enviar
     * @param  list<string>  $sentIds  retailer ids que salieron
     * @param  string  $body  texto que acompañó a las fichas
     */
    private function sentProductsSummary(array $requested, array $cards, array $sentIds, bool $someNotFound, string $body): string
    {
        $sent = array_values(array_unique(array_map(fn ($id) => $cards[(string) $id]['name'] ?? null, $sentIds)));
        $sent = array_values(array_filter($sent, 'filled'));
        $skipped = array_values(array_diff(array_unique($requested), $sent));

        $summary = 'Productos enviados: '.implode(', ', $sent).'.';
        if ($skipped === [] && ! $someNotFound) {
            $this->deliveredReply = $body;

            return $summary;
        }

        return $summary.' No se enviaron (sin stock o no disponibles en WhatsApp)'.($skipped !== [] ? ': '.implode(', ', $skipped) : '').'. '
            .'Tu mensaje ya le llegó con las fichas: avisale sólo en una línea lo que no se pudo enviar.';
    }

    private function sendCheckout(array $input): string
    {
        $items = array_values(array_filter(array_map(fn ($item) => is_array($item) ? [
            'product_id' => (int) ($item['product_id'] ?? 0),
            'variant_id' => isset($item['variant_id']) ? (int) $item['variant_id'] : null,
            'quantity' => (int) ($item['quantity'] ?? 1),
        ] : null, (array) ($input['items'] ?? []))));

        try {
            $this->checkouts->open($this->conversation, $items, null);
        } catch (InvalidArgumentException $e) {
            return 'No se pudo enviar: '.$e->getMessage();
        } catch (Throwable $e) {
            $this->logFailure(self::SEND_CHECKOUT, $e);

            return 'No se pudo enviar el formulario.';
        }

        $this->lastSuccess = self::SEND_CHECKOUT;
        $this->conversationProducts->remember($this->conversation->id, array_column($items, 'product_id'));

        return 'Formulario de compra enviado.';
    }

    private function resendPaymentLink(): string
    {
        $checkout = $this->latestCheckout();

        if ($checkout === null
            || $checkout->status !== WhatsAppCheckout::AWAITING_PAYMENT
            || $checkout->payment_expires_at === null
            || $checkout->payment_expires_at->isPast()) {
            return 'No hay un pedido esperando pago.';
        }

        try {
            $this->paymentMessage->send($checkout, 'whatsapp_checkout_payment_resend');
        } catch (Throwable $e) {
            $this->logFailure(self::RESEND_PAYMENT_LINK, $e);

            return 'No se pudo reenviar el link.';
        }

        $this->lastSuccess = self::RESEND_PAYMENT_LINK;

        return 'Link reenviado.';
    }

    private function latestCheckout(): ?WhatsAppCheckout
    {
        return WhatsAppCheckout::withoutGlobalScopes()
            ->where('tenant_id', $this->conversation->tenant_id)
            ->where('conversation_id', $this->conversation->id)
            ->latest('id')
            ->first();
    }

    /** Último checkout en curso, o pagado en los últimos 30 días. */
    private function activeCheckout(): ?WhatsAppCheckout
    {
        return WhatsAppCheckout::withoutGlobalScopes()
            ->where('tenant_id', $this->conversation->tenant_id)
            ->where('conversation_id', $this->conversation->id)
            ->where(fn ($query) => $query
                ->whereIn('status', [WhatsAppCheckout::CART, WhatsAppCheckout::PLACING, WhatsAppCheckout::AWAITING_PAYMENT])
                ->orWhere(fn ($paid) => $paid->where('status', WhatsAppCheckout::PAID)->where('paid_at', '>=', now()->subDays(30))))
            ->latest('id')
            ->first();
    }

    private function describe(WhatsAppCheckout $checkout): string
    {
        $tz = $checkout->timezone();
        $items = implode(', ', array_map(
            fn (array $item) => "{$item['quantity']} × {$item['name']}".($item['variant_label'] !== null ? " ({$item['variant_label']})" : ''),
            $checkout->itemSummaries(),
        ));

        return match ($checkout->status) {
            WhatsAppCheckout::CART => "armó un carrito ({$items}) y todavía no completó el formulario de compra.",
            WhatsAppCheckout::PLACING => 'confirmó el pedido y se está generando el link de pago.',
            WhatsAppCheckout::AWAITING_PAYMENT => "#{$checkout->external_order_number}, esperando pago, total "
                .($checkout->quote['currency'] ?? '').' '.WhatsAppCheckout::money((float) $checkout->total, $checkout->minorUnit())
                .', vence '.$checkout->payment_expires_at?->copy()->setTimezone($tz)->format('d/m H:i')
                .", link: {$checkout->payment_url}. Productos: {$items}.",
            default => "#{$checkout->external_order_number}, pagado el ".$checkout->paid_at?->copy()->setTimezone($tz)->format('d/m')
                .($checkout->shipped_notified_at !== null ? ', despachado, seguimiento '.($checkout->tracking_number ?? 'sin número') : '')
                .'.',
        };
    }

    private function logFailure(string $tool, Throwable $e): void
    {
        Log::warning('CommerceToolset: error ejecutando herramienta', [
            'tool' => $tool,
            'conversation_id' => $this->conversation->id,
            'error' => $e->getMessage(),
        ]);
    }
}

<?php

namespace App\Services\Ai;

use App\Models\Product;
use App\Models\ProductField;
use App\Models\Scopes\TenantScope;
use App\Services\AiReplyService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Busca productos del tenant sin cargar el catálogo completo en memoria ni
 * depender de un proveedor externo de embeddings.
 */
class CatalogProductSearch
{
    public function __construct(private readonly PostgresCatalogCandidates $postgresCandidates) {}

    // Incluye saludos y muletillas que nunca nombran un producto ("buenas",
    // "gracias", "dale") y las del texto automático de los anuncios ("Quiero
    // más información", "Can I get more info on this?"). "che" no: el match
    // de términos cortos por palabra ya evita "estuche", y "Remera Che
    // Guevara" tiene que poder encontrarse. "sobre" tampoco (puede ser un
    // producto): terms() solo saca "sobre esto".
    private const STOP_WORDS = [
        'a', 'al', 'algo', 'buenas', 'can', 'con', 'conseguir', 'cuanto', 'cuesta', 'dale', 'de', 'del', 'el',
        'en', 'es', 'esta', 'este', 'esto', 'get', 'gracias', 'gustaria', 'hay', 'hello', 'hola', 'info',
        'informacion', 'la', 'las', 'lo', 'los', 'mas', 'me', 'more', 'ok', 'on', 'para', 'por', 'precio',
        'producto', 'productos', 'que', 'quiero', 'saludo', 'saludos', 'se', 'su', 'sus', 'tenes', 'this',
        'tienen', 'un', 'una', 'y',
    ];

    /** Hasta este largo un término no puede ser parte de otra palabra: "gol" no matchea "golosina". */
    private const SHORT_TERM_MAX_CHARS = 3;

    /**
     * Palabras de un pedido sobre lo que ya se habló ("¿me pasás fotos?",
     * "¿está en el catálogo?"), ya normalizadas como las deja terms(). Un
     * mensaje hecho sólo de estas sigue buscando lo del mensaje anterior.
     */
    private const REQUEST_WORDS = [
        'alguna', 'alguno', 'algun', 'catalogo', 'color', 'colore', 'disponible', 'enviar', 'enviame',
        'enviarme', 'foto', 'imagen', 'imagene', 'link', 'mandame', 'mandar', 'mandarme', 'mostrame',
        'mostrar', 'mostrarme', 'pasame', 'pasar', 'pasarme', 'pode', 'podria', 'stock', 'ver',
    ];

    /**
     * query es el último texto del cliente tal como se buscó (sin notas
     * internas ni avisos de imagen, audio o archivo); terms, los términos que
     * se buscaron, incluidos los del mensaje anterior en un seguimiento.
     *
     * Si el cliente no nombró nada buscable (p. ej. el "Quiero más
     * información" de un anuncio), se busca por $adText, el anuncio por el que
     * entró: from_ad lo indica en el resultado.
     *
     * @param  array<int, array{role: string, content: string|array<int, array<string, mixed>>}>  $messages
     * @return array{products: list<Product>, matches: int, active: int, fields: array<string, string>, catalog_question: bool, broad: bool, query: string, terms: list<string>, from_ad: bool}
     */
    public function search(int $tenantId, array $messages, int $limit, string $adText = ''): array
    {
        $customerTexts = $this->customerTexts($messages);
        $latest = $customerTexts[0] ?? '';
        $latestTerms = $this->terms($latest);
        $productTerms = array_values(array_diff($latestTerms, self::REQUEST_WORDS));
        $normalizedLatest = $this->normalize($latest);
        $catalogQuestion = (bool) preg_match('/\b(catalogo|productos?|articulos?|precios?|venden|tenes|tienen|busco|comprar|marca|cuanto cuesta)\b/u', $normalizedLatest);
        $requestOnly = $latestTerms !== [] && $productTerms === [];
        $isFollowUp = (bool) preg_match('/\b(ese|esa|esos|esas|el de|la de|y el|y la|mismo|misma|tambien)\b/u', $normalizedLatest)
            || (count($latestTerms) <= 2 && (bool) preg_match('/\b\d+\b|\b(kg|gr|ml|litro|talle)\b/u', $normalizedLatest))
            || ($latestTerms === [] && $catalogQuestion)
            || $requestOnly;
        // Un pedido de fotos o del catálogo no nombra productos: sus palabras no se buscan.
        if ($requestOnly) {
            $latestTerms = [];
        }
        $previousTerms = $isFollowUp ? $this->terms($customerTexts[1] ?? '') : [];
        $terms = array_values(array_unique([...$latestTerms, ...$previousTerms]));

        $fromAd = $terms === [] && trim($adText) !== '';
        if ($fromAd) {
            $terms = $this->terms($adText);
        }

        if ($terms === []) {
            return [
                'products' => [],
                'matches' => 0,
                'active' => Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('is_active', true)->count(),
                'fields' => [],
                'catalog_question' => $catalogQuestion,
                'broad' => true,
                'query' => $latest,
                'terms' => [],
                'from_ad' => false,
            ];
        }

        $fields = ProductField::withoutGlobalScope(TenantScope::class)
            ->where('tenant_id', $tenantId)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get(['key', 'label'])
            ->pluck('label', 'key')
            ->all();

        $postgres = DB::getDriverName() === 'pgsql';
        $products = $postgres
            ? $this->postgresCandidates->find($tenantId, $terms, array_keys($fields))
            : Product::withoutGlobalScopes()
                ->where('tenant_id', $tenantId)
                ->where('is_active', true)
                ->select(['id', 'name', 'price', 'description', 'custom_data'])
                ->orderBy('id')
                ->cursor();

        // Un candidato de PostgreSQL sin coincidencia literal se conserva por
        // flexiones o errores de tipeo, pero no si todos los términos son
        // cortos: ahí son ruido de trigramas ("che" ≈ "estuche", "gol" ≈ "golosinas").
        $keepUnscored = $postgres && array_filter($terms, fn (string $term) => mb_strlen($term) > self::SHORT_TERM_MAX_CHARS) !== [];

        $best = [];
        $matches = 0;
        foreach ($products as $product) {
            $score = $this->score($product, $terms, $latestTerms, array_keys($fields));
            if ($score === 0) {
                if (! $keepUnscored) {
                    continue;
                }
                $score = 1;
            }

            $matches++;
            $best[] = ['product' => $product, 'score' => $score];
            usort($best, static fn (array $a, array $b): int => $b['score'] <=> $a['score']
                ?: strcmp($a['product']->name, $b['product']->name)
                ?: $a['product']->id <=> $b['product']->id);
            if (count($best) > $limit) {
                array_pop($best);
            }
        }

        return [
            'products' => array_map(static fn (array $row): Product => $row['product'], $best),
            'matches' => $matches,
            'active' => Product::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('is_active', true)->count(),
            'fields' => $fields,
            'catalog_question' => $catalogQuestion,
            'broad' => false,
            'query' => $latest,
            'terms' => $terms,
            'from_ad' => $fromAd,
        ];
    }

    /** @param list<string> $terms
     * @param  list<string>  $latestTerms
     * @param  list<string>  $fieldKeys
     */
    private function score(Product $product, array $terms, array $latestTerms, array $fieldKeys): int
    {
        $name = $this->normalize($product->name);
        $description = $this->normalize((string) $product->description);
        $custom = [];
        foreach ($fieldKeys as $key) {
            $value = ($product->custom_data ?? [])[$key] ?? null;
            if (is_scalar($value)) {
                $custom[$key] = $this->normalize((string) $value);
            } elseif (is_array($value)) {
                $custom[$key] = $this->normalize(implode(' ', array_filter($value, 'is_scalar')));
            }
        }

        $score = 0;
        foreach ($terms as $term) {
            $weight = in_array($term, $latestTerms, true) ? 2 : 1;
            foreach ($custom as $key => $value) {
                if ($value === '' || ! $this->contains($value, $term)) {
                    continue;
                }
                $isCode = in_array($key, ['codigo', 'code', 'sku'], true);
                $score += $weight * ($isCode ? ($value === $term ? 200 : 60) : 15);
            }

            if ($this->contains($name, $term)) {
                $score += $weight * ($name === $term ? 100 : 30);
            } elseif ($this->contains($description, $term)) {
                $score += $weight * 5;
            }
        }

        if ($latestTerms !== [] && $this->contains($name, implode(' ', $latestTerms))) {
            $score += 100;
        }

        return $score;
    }

    /**
     * @param  array<int, array{role: string, content: string|array<int, array<string, mixed>>}>  $messages
     * @return list<string>
     */
    private function customerTexts(array $messages): array
    {
        $texts = [];
        foreach (array_reverse($messages) as $message) {
            if ($message['role'] !== 'user') {
                continue;
            }
            $content = $message['content'];
            $text = is_string($content) ? $content : implode(' ', array_map(
                static fn (array $block): string => $block['type'] === 'text' ? (string) ($block['text'] ?? '') : '',
                $content,
            ));
            $text = trim(str_replace([AiReplyService::HISTORY_OVERRIDE_NOTE, AiReplyService::AUDIO_UNHEARD, AiReplyService::AUDIO_TRANSCRIPT_PREFIX], '', $text));
            // Avisos de imagen, archivo, video o contacto: no son parte de la consulta.
            $text = trim(preg_replace('/^\[El cliente (envió|compartió) [^\]]*\]\s*/u', '', $text));
            if ($text === '') {
                // Un aviso sin texto o un audio sin transcribir no deben
                // reutilizar como consulta el mensaje anterior del cliente.
                break;
            }
            $texts[] = $text;
            if (count($texts) === 2) {
                break;
            }
        }

        return $texts;
    }

    /** @return list<string> */
    private function terms(string $text): array
    {
        $normalized = preg_replace('/\bsobre (esto|esta|este|eso)\b/u', ' ', $this->normalize($text));
        preg_match_all('/\b[a-z0-9]+[-_][a-z0-9_-]+\b/', $normalized, $codes);
        preg_match_all('/[\p{L}\p{N}]+/u', $normalized, $matches);
        $terms = $codes[0];
        foreach ($matches[0] as $word) {
            if (mb_strlen($word) < 2 || in_array($word, self::STOP_WORDS, true)) {
                continue;
            }
            $term = mb_strlen($word) > 4 ? preg_replace('/s$/', '', $word) : $word;
            $terms[] = $term;
        }

        return array_values(array_unique($terms));
    }

    private function normalize(string $value): string
    {
        return mb_strtolower(Str::ascii($value));
    }

    /**
     * Coincidencia por subcadena. Un término corto no puede continuar una
     * corrida de su mismo tipo: letras junto a letras o dígitos junto a
     * dígitos. Así "kg" y "3" encuentran "3kg" y "xl" encuentra "2xl", pero
     * "che" no matchea "estuche", "3" no matchea "13kg" ni "xl" matchea "xxl".
     * Admite el plural (terms() solo lo quita en palabras de más de 4 letras):
     * "set", "pan" y "gel" encuentran "sets", "panes" y "geles".
     */
    private function contains(string $haystack, string $term): bool
    {
        if (mb_strlen($term) > self::SHORT_TERM_MAX_CHARS) {
            return str_contains($haystack, $term);
        }

        $before = preg_match('/^\p{N}/u', $term) ? '(?<!\p{N})' : '(?<!\p{L})';
        $after = preg_match('/\p{N}$/u', $term) ? '(?!\p{N})' : '(?:e?s)?(?!\p{L})';

        return (bool) preg_match('/'.$before.preg_quote($term, '/').$after.'/u', $haystack);
    }
}

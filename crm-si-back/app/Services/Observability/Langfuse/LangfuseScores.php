<?php

namespace App\Services\Observability\Langfuse;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Lee scores de Langfuse (API pública v3).
 *
 * Solo por trace id: el proyecto de Langfuse es compartido entre tenants, y
 * pedir únicamente las trazas que el llamador ya sabe que son suyas evita
 * que los datos de otro tenant lleguen siquiera a la respuesta.
 */
final class LangfuseScores
{
    /** ~3,3 KB de query string: lejos del tope de URL de cualquier proxy. */
    private const TRACES_PER_REQUEST = 100;

    private const PAGE_SIZE = 100;

    public function isConfigured(): bool
    {
        return config('langfuse.enabled')
            && filled(config('langfuse.public_key'))
            && filled(config('langfuse.secret_key'));
    }

    /**
     * Scores de esas trazas en el entorno actual, agrupados por trace id. Un
     * score de una traza que no se pidió se descarta.
     *
     * @param  list<string>  $traceIds
     * @param  list<string>  $names
     * @return array<string, list<array{name: string, value: bool|int|float|string, comment: ?string}>>
     *
     * @throws RequestException|ConnectionException
     */
    public function forTraces(array $traceIds, array $names): array
    {
        if (! $this->isConfigured() || $traceIds === []) {
            return [];
        }

        $requested = array_flip($traceIds);
        $byTrace = [];

        foreach (array_chunk(array_values(array_unique($traceIds)), self::TRACES_PER_REQUEST) as $chunk) {
            $cursor = null;
            do {
                $response = Http::withBasicAuth((string) config('langfuse.public_key'), (string) config('langfuse.secret_key'))
                    ->timeout((float) config('langfuse.timeout'))
                    ->acceptJson()
                    ->get(config('langfuse.host').'/api/public/v3/scores', array_filter([
                        'traceId' => implode(',', $chunk),
                        'name' => implode(',', $names),
                        'environment' => config('langfuse.environment'),
                        'fields' => 'details,subject',
                        'limit' => self::PAGE_SIZE,
                        'cursor' => $cursor,
                    ], fn ($value) => $value !== null))
                    ->throw();

                foreach ((array) $response->json('data', []) as $score) {
                    $subject = (array) ($score['subject'] ?? []);
                    $traceId = ($subject['kind'] ?? null) === 'trace' ? ($subject['id'] ?? null) : ($subject['traceId'] ?? null);
                    if (! is_string($traceId) || ! isset($requested[$traceId])) {
                        continue;
                    }
                    $byTrace[$traceId][] = [
                        'name' => (string) ($score['name'] ?? ''),
                        'value' => $score['value'] ?? null,
                        'comment' => isset($score['comment']) ? (string) $score['comment'] : null,
                    ];
                }

                $cursor = $response->json('meta.cursor');
            } while (is_string($cursor) && $cursor !== '');
        }

        return $byTrace;
    }
}

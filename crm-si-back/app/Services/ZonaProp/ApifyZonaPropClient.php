<?php

namespace App\Services\ZonaProp;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Corre el actor de Apify que lee los avisos de ZonaProp y devuelve su dataset.
 * La corrida es asíncrona (tarda minutos): se inicia, se consulta su estado y
 * al terminar se lee el dataset por páginas.
 */
class ApifyZonaPropClient
{
    private const BASE_URL = 'https://api.apify.com/v2';

    // Tope de la corrida en Apify (s). El actor lee ~30 avisos por página.
    public const RUN_TIMEOUT_SECONDS = 1800;

    public const STATUS_SUCCEEDED = 'SUCCEEDED';

    /** Estados en los que la corrida sigue avanzando. */
    public const PENDING_STATUSES = ['READY', 'RUNNING'];

    public static function available(): bool
    {
        return filled(config('services.apify.token'));
    }

    public static function maxResults(): int
    {
        return max(1, (int) config('services.apify.zonaprop_max_results'));
    }

    /**
     * Inicia la corrida del actor sobre el listado del perfil. Devuelve su id.
     *
     * No es idempotente: si la conexión se corta, Apify pudo haber creado la
     * corrida igual y un reintento lanzaría otra (y se pagarían las dos). Por
     * eso un error de conexión acá no se reintenta: la persona vuelve a
     * intentar a mano. La corrida huérfana, si existió, la corta el timeout de
     * Apify (RUN_TIMEOUT_SECONDS) y el tope de avisos.
     *
     * @throws ZonaPropSyncException
     */
    public function startRun(string $profileUrl): string
    {
        $actor = (string) config('services.apify.zonaprop_actor');
        try {
            $response = $this->send(fn (PendingRequest $http) => $http->post(
                '/acts/'.rawurlencode($actor).'/runs?timeout='.self::RUN_TIMEOUT_SECONDS,
                [
                    // El input del actor declara startUrls como lista de strings (editor stringList).
                    'startUrls' => [$profileUrl],
                    'maxResults' => self::maxResults(),
                ],
            ));
        } catch (ConnectionException $exception) {
            Log::warning('Se cortó la conexión al iniciar la corrida de Apify', ['error' => $exception->getMessage()]);

            throw new ZonaPropSyncException(ZonaPropSyncException::UNREACHABLE);
        }

        $runId = $response->json('data.id');
        if (! is_string($runId) || $runId === '') {
            throw new ZonaPropSyncException(ZonaPropSyncException::UNREACHABLE, retryable: true);
        }

        return $runId;
    }

    /**
     * Estado de la corrida en Apify (READY, RUNNING, SUCCEEDED, FAILED, ABORTED, TIMED-OUT…).
     *
     * @throws ZonaPropSyncException
     */
    public function runStatus(string $runId): string
    {
        return (string) $this->send(fn (PendingRequest $http) => $http->get('/actor-runs/'.rawurlencode($runId)))
            ->json('data.status');
    }

    /**
     * Una página del dataset de la corrida y el total de items del dataset.
     *
     * Sin clean=true: con él Apify saltea items vacíos y una página intermedia
     * puede volver más corta que $limit, que se confundiría con la última. El
     * fin se decide con el total (X-Apify-Pagination-Total); las filas sin
     * listingId las descarta el sync.
     *
     * @return array{items: list<array<string, mixed>>, total: int}
     *
     * @throws ZonaPropSyncException
     */
    public function datasetItems(string $runId, int $offset, int $limit): array
    {
        $response = $this->send(fn (PendingRequest $http) => $http->get('/actor-runs/'.rawurlencode($runId).'/dataset/items', [
            'format' => 'json',
            'offset' => $offset,
            'limit' => $limit,
        ]));

        $total = $response->header('X-Apify-Pagination-Total');
        if (! is_numeric($total)) {
            throw new ZonaPropSyncException(ZonaPropSyncException::UNREACHABLE, retryable: true);
        }

        $items = $response->json();

        return [
            'items' => is_array($items) ? array_values(array_filter($items, 'is_array')) : [],
            'total' => (int) $total,
        ];
    }

    /**
     * Corta una corrida que ya no se va a usar (se paga por aviso leído).
     * Best effort: si falla, Apify la corta igual al llegar al timeout.
     */
    public function abortRun(string $runId): void
    {
        try {
            $this->http()->post('/actor-runs/'.rawurlencode($runId).'/abort');
        } catch (\Throwable $exception) {
            Log::warning('No se pudo abortar la corrida de Apify', ['run_id' => $runId, 'error' => $exception->getMessage()]);
        }
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     *
     * @throws ZonaPropSyncException
     */
    private function send(callable $request): Response
    {
        if (! self::available()) {
            throw new ZonaPropSyncException(ZonaPropSyncException::UNAVAILABLE);
        }

        $response = $request($this->http());

        if ($response->successful()) {
            return $response;
        }

        Log::warning('Apify respondió con error', ['status' => $response->status(), 'body' => mb_substr($response->body(), 0, 500)]);

        // 401/403: token inválido; 402: sin saldo o límite de la cuenta;
        // 400/422: Apify rechazó el input (cambió el schema del actor). No se
        // arreglan reintentando y no son culpa del tenant.
        throw match (true) {
            in_array($response->status(), [400, 401, 402, 403, 422], true) => new ZonaPropSyncException(ZonaPropSyncException::UNAVAILABLE),
            // La corrida o su dataset ya no existen en Apify (retención vencida).
            $response->status() === 404 => new ZonaPropSyncException(ZonaPropSyncException::EXPIRED),
            default => new ZonaPropSyncException(ZonaPropSyncException::UNREACHABLE, retryable: true),
        };
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(self::BASE_URL)
            ->withToken((string) config('services.apify.token'))
            ->acceptJson()
            ->connectTimeout(10)
            ->timeout(60);
    }
}

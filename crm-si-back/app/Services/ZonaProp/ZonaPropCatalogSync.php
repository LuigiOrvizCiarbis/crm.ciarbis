<?php

namespace App\Services\ZonaProp;

use App\Jobs\SyncZonaPropCatalogJob;
use App\Models\ZonaPropConfig;
use App\Services\Notifications\DomainNotifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Orquesta el sync de los avisos de ZonaProp en cola, una corrida por tenant:
 *  1. inicia el actor de Apify sobre el perfil de la inmobiliaria;
 *  2. consulta su estado cada POLL_DELAY_SECONDS hasta que termina (cada
 *     consulta es el heartbeat de la corrida);
 *  3. según el modo:
 *     - search (inmobiliaria sin confirmar): arma la vista previa ("Encontramos
 *       X con N propiedades") y espera que la persona confirme. Al confirmar,
 *       sigue con el import sobre la misma lectura, sin volver a leer ZonaProp;
 *     - import: importa el dataset por páginas; la última desactiva los avisos
 *       que ya no están publicados y cierra la corrida.
 */
class ZonaPropCatalogSync
{
    public const POLL_DELAY_SECONDS = 30;

    public const PAGE_SIZE = 200;

    // Cuánto espera una búsqueda la confirmación. Por debajo de la retención
    // del dataset en Apify, que es de donde se importa al confirmar.
    public const PREVIEW_TTL_DAYS = 3;

    private const PREVIEW_SAMPLES = 3;

    // Una corrida sin progreso por más de esto se considera muerta (worker caído)
    // y se puede volver a iniciar. Cubre los reintentos con backoff de un job.
    private const STALE_AFTER_MINUTES = 20;

    // Por encima del timeout de la corrida en Apify: si para entonces no
    // terminó, se da por perdida.
    private const MAX_RUN_MINUTES = 40;

    public function __construct(
        private ApifyZonaPropClient $apify,
        private ZonaPropCatalogWriter $writer,
        private DomainNotifier $notifier,
    ) {}

    /**
     * Inicia una corrida: búsqueda si la inmobiliaria no está confirmada,
     * actualización si lo está. Devuelve false si ya hay una en curso.
     */
    public function start(ZonaPropConfig $config, ?int $requestedBy = null): bool
    {
        $runId = (string) Str::uuid();
        $now = now();
        $previousApifyRun = $config->sync_status === ZonaPropConfig::SYNC_RUNNING ? $config->apify_run_id : null;

        $claimed = ZonaPropConfig::withoutGlobalScopes()
            ->whereKey($config->id)
            ->whereNotNull('profile_url')
            ->where(fn ($query) => $query
                ->whereNull('sync_status')
                ->orWhere('sync_status', '!=', ZonaPropConfig::SYNC_RUNNING)
                ->orWhere('sync_heartbeat_at', '<', $now->copy()->subMinutes(self::STALE_AFTER_MINUTES)))
            ->update([
                'sync_status' => ZonaPropConfig::SYNC_RUNNING,
                'sync_mode' => $config->isConfirmed() ? ZonaPropConfig::MODE_IMPORT : ZonaPropConfig::MODE_SEARCH,
                'sync_requested_by' => $requestedBy,
                'sync_run_id' => $runId,
                'apify_run_id' => null,
                'preview' => null,
                'preview_expires_at' => null,
                'sync_started_at' => $now,
                'sync_heartbeat_at' => $now,
                'sync_finished_at' => null,
                'sync_result' => json_encode(self::emptyResult()),
                'sync_error' => null,
                'updated_at' => $now,
            ]);

        if ($claimed === 0) {
            return false;
        }

        // Reemplaza una corrida trabada: la lectura de Apify que quedó colgada
        // se corta para no pagar avisos que nadie va a importar.
        if ($previousApifyRun !== null) {
            $this->apify->abortRun($previousApifyRun);
        }

        try {
            SyncZonaPropCatalogJob::dispatch($config->tenant_id, $runId);
        } catch (Throwable $exception) {
            // Sin job encolado la corrida quedaría "running" para siempre.
            $this->fail($config->tenant_id, $runId, ZonaPropSyncException::UNREACHABLE);

            throw $exception;
        }

        return true;
    }

    /**
     * "Sí, es mi inmobiliaria": confirma la búsqueda vigente e importa lo que
     * leyó, sin volver a leer ZonaProp. Devuelve false si no hay búsqueda
     * esperando confirmación (venció, ya se confirmó o cambió la dirección).
     */
    public function confirm(ZonaPropConfig $config): bool
    {
        if (! $config->awaitsConfirmation()) {
            return false;
        }

        $now = now();
        $confirmed = ZonaPropConfig::withoutGlobalScopes()
            ->whereKey($config->id)
            ->where('sync_run_id', $config->sync_run_id)
            ->where('sync_status', ZonaPropConfig::SYNC_AWAITING_CONFIRMATION)
            ->update([
                'confirmed_at' => $now,
                'publisher_name' => $config->preview['publisher_name'] ?? null,
                'sync_status' => ZonaPropConfig::SYNC_RUNNING,
                'sync_mode' => ZonaPropConfig::MODE_IMPORT,
                'preview' => null,
                'preview_expires_at' => null,
                'sync_heartbeat_at' => $now,
                'sync_finished_at' => null,
                'updated_at' => $now,
            ]);

        if ($confirmed === 0) {
            return false;
        }

        SyncZonaPropCatalogJob::dispatch($config->tenant_id, (string) $config->sync_run_id, 0);

        return true;
    }

    /**
     * "No, es otra": descarta la búsqueda y la dirección; la persona vuelve a
     * buscar desde cero. Los avisos ya importados no se tocan.
     */
    public function reject(ZonaPropConfig $config): void
    {
        $config->forceFill([
            'profile_url' => null,
            'confirmed_at' => null,
            'publisher_name' => null,
            'last_synced_at' => null,
            'last_completed_run_id' => null,
            'sync_status' => null,
            'sync_mode' => null,
            'preview' => null,
            'preview_expires_at' => null,
            'sync_result' => null,
            'sync_error' => null,
        ])->save();
    }

    /**
     * Corrida en curso que no avanza hace más de STALE_AFTER_MINUTES (worker
     * caído o job perdido): se puede volver a iniciar.
     */
    public function isStale(ZonaPropConfig $config): bool
    {
        return $config->sync_status === ZonaPropConfig::SYNC_RUNNING
            && ($config->sync_heartbeat_at === null || $config->sync_heartbeat_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)));
    }

    /**
     * Config de la corrida $runId si sigue en curso; null si terminó o la
     * reemplazó otra (el job se descarta).
     */
    public function activeRun(int $tenantId, string $runId): ?ZonaPropConfig
    {
        return ZonaPropConfig::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('sync_run_id', $runId)
            ->where('sync_status', ZonaPropConfig::SYNC_RUNNING)
            ->first();
    }

    /**
     * Fase de lectura: inicia el actor o consulta su estado. Mientras corre se
     * vuelve a consultar más tarde; al terminar bien sigue con la vista previa
     * (búsqueda) o con la importación (actualización).
     *
     * @throws ZonaPropSyncException
     */
    public function advance(ZonaPropConfig $config): void
    {
        if ($config->apify_run_id === null) {
            $profileUrl = ZonaPropConfig::canonicalProfileUrl($config->profile_url)
                ?? throw new ZonaPropSyncException(ZonaPropSyncException::NOT_FOUND);
            $apifyRunId = $this->apify->startRun($profileUrl);

            if ($this->updateRun($config, ['apify_run_id' => $apifyRunId])) {
                $this->dispatchPoll($config);
            } else {
                $this->apify->abortRun($apifyRunId);
            }

            return;
        }

        $status = $this->apify->runStatus($config->apify_run_id);

        if (in_array($status, ApifyZonaPropClient::PENDING_STATUSES, true)) {
            if ($config->sync_started_at?->lt(now()->subMinutes(self::MAX_RUN_MINUTES))) {
                // fail() corta la corrida en Apify.
                throw new ZonaPropSyncException(ZonaPropSyncException::UNREACHABLE);
            }

            if ($this->updateRun($config, [])) {
                $this->dispatchPoll($config);
            }

            return;
        }

        if ($status !== ApifyZonaPropClient::STATUS_SUCCEEDED) {
            throw new ZonaPropSyncException(ZonaPropSyncException::UNREACHABLE);
        }

        if ($config->sync_mode === ZonaPropConfig::MODE_SEARCH) {
            $this->preparePreview($config);

            return;
        }

        if ($this->updateRun($config, [])) {
            SyncZonaPropCatalogJob::dispatch($config->tenant_id, $config->sync_run_id, 0);
        }
    }

    /**
     * Importa una página del dataset y encola la siguiente, o cierra la
     * corrida si era la última. Un reintento rehace la página entera (la
     * escritura es idempotente).
     *
     * @throws ZonaPropSyncException
     */
    public function importPage(ZonaPropConfig $config, int $offset): void
    {
        $page = $this->apify->datasetItems((string) $config->apify_run_id, $offset, self::PAGE_SIZE);
        $listings = $this->listings($page['items']);
        $own = $this->ownListings($listings, $config);

        $result = $config->sync_result ?? self::emptyResult();
        $result['skipped'] += count($listings) - count($own);

        if ($own !== []) {
            $prepared = $this->writer->prepareFields($config->tenant_id, $own);
            $result['skipped_fields'] = array_values(array_unique([...$result['skipped_fields'], ...$prepared['skipped']]));

            foreach ($own as $row) {
                $status = $this->writer->upsertProduct($config->tenant_id, $row, $prepared['fields'], (string) $config->sync_run_id);
                if ($status !== ZonaPropCatalogWriter::UNCHANGED) {
                    $result[$status]++;
                }
                $result['total']++;
            }
        }

        if ($offset + self::PAGE_SIZE >= $page['total']) {
            $this->complete($config, $result, $page['total']);

            return;
        }

        if ($this->updateRun($config, ['sync_result' => $result])) {
            SyncZonaPropCatalogJob::dispatch($config->tenant_id, $config->sync_run_id, $offset + self::PAGE_SIZE);
        }
    }

    /**
     * Marca la corrida como fallida. Sin desactivar avisos: con un sync
     * incompleto no se sabe cuáles faltan de verdad. Corta la lectura en Apify
     * si sigue andando (se paga por aviso leído; abortar una terminada no hace
     * nada). Si era una búsqueda, se le avisa a quien la inició (puede haber
     * cerrado la pantalla).
     */
    public function fail(int $tenantId, string $runId, string $message): void
    {
        $message = Str::limit($message, 500);
        $failed = ZonaPropConfig::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('sync_run_id', $runId)
            ->where('sync_status', ZonaPropConfig::SYNC_RUNNING)
            ->update([
                'sync_status' => ZonaPropConfig::SYNC_FAILED,
                'sync_finished_at' => now(),
                'sync_error' => $message,
                'updated_at' => now(),
            ]);

        if ($failed === 0) {
            return;
        }

        $config = ZonaPropConfig::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('sync_run_id', $runId)->first();
        if ($config?->apify_run_id !== null) {
            $this->apify->abortRun($config->apify_run_id);
        }
        if ($config?->sync_mode === ZonaPropConfig::MODE_SEARCH) {
            $this->notifier->zonaPropFailed($config, $message);
        }
    }

    /**
     * @return array{created: int, updated: int, deactivated: int, skipped: int, total: int, truncated: bool, skipped_fields: list<string>}
     */
    public static function emptyResult(): array
    {
        return ['created' => 0, 'updated' => 0, 'deactivated' => 0, 'skipped' => 0, 'total' => 0, 'truncated' => false, 'skipped_fields' => []];
    }

    /**
     * Recorre la lectura terminada y arma lo que ve la persona para reconocer
     * su inmobiliaria: nombre, cantidad y algunas propiedades con foto.
     *
     * @throws ZonaPropSyncException
     */
    private function preparePreview(ZonaPropConfig $config): void
    {
        $total = 0;
        $publisherName = null;
        $samples = [];
        $samplesWithoutPhoto = [];

        for ($offset = 0; ; $offset += self::PAGE_SIZE) {
            $page = $this->apify->datasetItems((string) $config->apify_run_id, $offset, self::PAGE_SIZE);

            foreach ($this->ownListings($this->listings($page['items']), $config) as $row) {
                $total++;
                $publisherName ??= is_string($row['publisherName'] ?? null) && trim($row['publisherName']) !== '' ? trim($row['publisherName']) : null;
                // Primero las que tienen foto: es lo que la persona reconoce.
                if (filled($row['photos'][0] ?? null)) {
                    if (count($samples) < self::PREVIEW_SAMPLES) {
                        $samples[] = $this->writer->previewSample($row);
                    }
                } elseif (count($samplesWithoutPhoto) < self::PREVIEW_SAMPLES) {
                    $samplesWithoutPhoto[] = $this->writer->previewSample($row);
                }
            }

            if ($offset + self::PAGE_SIZE >= $page['total']) {
                break;
            }
        }

        if ($total === 0) {
            throw new ZonaPropSyncException(ZonaPropSyncException::NOT_FOUND);
        }

        $preview = [
            'publisher_name' => $publisherName ?? 'tu inmobiliaria',
            'total' => $total,
            'samples' => array_slice([...$samples, ...$samplesWithoutPhoto], 0, self::PREVIEW_SAMPLES),
        ];

        $updated = $this->updateRun($config, [
            'sync_status' => ZonaPropConfig::SYNC_AWAITING_CONFIRMATION,
            'sync_finished_at' => now(),
            'preview' => json_encode($preview),
            'preview_expires_at' => now()->addDays(self::PREVIEW_TTL_DAYS),
        ]);

        if ($updated) {
            $config->preview = $preview;
            $this->notifier->zonaPropFound($config);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function listings(array $rows): array
    {
        return array_values(array_filter($rows, fn (array $row): bool => filled($row['listingId'] ?? null)));
    }

    /**
     * Solo avisos del perfil configurado: si el actor devolviera otro listado
     * (URL que cambió, fallback a una búsqueda), no se importa.
     *
     * @param  list<array<string, mixed>>  $listings
     * @return list<array<string, mixed>>
     */
    private function ownListings(array $listings, ZonaPropConfig $config): array
    {
        $publisherId = ZonaPropConfig::publisherIdFromUrl($config->profile_url);

        return array_values(array_filter(
            $listings,
            fn (array $row): bool => $publisherId !== null
                && ZonaPropConfig::publisherIdFromUrl(is_string($row['publisherUrl'] ?? null) ? $row['publisherUrl'] : null) === $publisherId,
        ));
    }

    /**
     * Cierra la corrida y desactiva lo que no vino. Con la fila bloqueada: si
     * otra corrida la reemplazó, esta no desactiva avisos que la nueva ya
     * procesó. Una lectura vacía no se toma como "la inmobiliaria no tiene
     * avisos" (más probable: ZonaProp bloqueó la lectura o la URL cambió): falla
     * sin desactivar nada.
     *
     * @param  array<string, mixed>  $result
     * @param  int  $datasetTotal  Items del dataset (no los leídos de a página).
     *
     * @throws ZonaPropSyncException
     */
    private function complete(ZonaPropConfig $config, array $result, int $datasetTotal): void
    {
        if ($result['total'] === 0) {
            throw new ZonaPropSyncException(ZonaPropSyncException::NOT_FOUND);
        }

        // Al tope de avisos por corrida la lista quedó cortada: lo que falta
        // puede seguir publicado.
        $result['truncated'] = $datasetTotal >= ApifyZonaPropClient::maxResults();

        DB::transaction(function () use ($config, $result): void {
            $currentRun = ZonaPropConfig::withoutGlobalScopes()
                ->whereKey($config->id)
                ->where('sync_run_id', $config->sync_run_id)
                ->where('sync_status', ZonaPropConfig::SYNC_RUNNING)
                ->lockForUpdate()
                ->first(['id']);
            if (! $currentRun) {
                return;
            }

            $result['deactivated'] = $result['truncated']
                ? 0
                : $this->writer->deactivateMissing($config->tenant_id, (string) $config->sync_run_id, $config->last_completed_run_id);
            $this->updateRun($config, [
                'sync_status' => ZonaPropConfig::SYNC_COMPLETED,
                'sync_finished_at' => now(),
                'last_synced_at' => now(),
                'last_completed_run_id' => $config->sync_run_id,
                'sync_result' => $result,
            ]);
        });
    }

    private function dispatchPoll(ZonaPropConfig $config): void
    {
        SyncZonaPropCatalogJob::dispatch($config->tenant_id, (string) $config->sync_run_id)
            ->delay(now()->addSeconds(self::POLL_DELAY_SECONDS));
    }

    /**
     * Actualiza la config solo si la corrida sigue siendo la vigente (también
     * es el heartbeat). Devuelve false si otra corrida la reemplazó.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function updateRun(ZonaPropConfig $config, array $attributes): bool
    {
        if (array_key_exists('sync_result', $attributes)) {
            $attributes['sync_result'] = json_encode($attributes['sync_result']);
        }

        return ZonaPropConfig::withoutGlobalScopes()
            ->whereKey($config->id)
            ->where('sync_run_id', $config->sync_run_id)
            ->where('sync_status', ZonaPropConfig::SYNC_RUNNING)
            ->update([...$attributes, 'sync_heartbeat_at' => now(), 'updated_at' => now()]) > 0;
    }
}

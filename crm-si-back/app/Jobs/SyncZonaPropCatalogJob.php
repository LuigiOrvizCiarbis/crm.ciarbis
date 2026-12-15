<?php

namespace App\Jobs;

use App\Services\ZonaProp\ZonaPropCatalogSync;
use App\Services\ZonaProp\ZonaPropSyncException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Un paso del sync de ZonaProp dentro de una corrida: sin $offset inicia o
 * consulta la lectura en Apify; con $offset importa esa página del dataset.
 * Los errores transitorios se reintentan; al agotar los intentos la corrida
 * queda fallida.
 */
class SyncZonaPropCatalogJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    // Por debajo del --timeout=180 de los workers y del retry_after de la cola.
    public int $timeout = 170;

    public function __construct(public int $tenantId, public string $runId, public ?int $offset = null) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60];
    }

    public function handle(ZonaPropCatalogSync $sync): void
    {
        $config = $sync->activeRun($this->tenantId, $this->runId);
        if (! $config) {
            return;
        }

        try {
            $this->offset === null ? $sync->advance($config) : $sync->importPage($config, $this->offset);
        } catch (ZonaPropSyncException $exception) {
            if ($exception->retryable) {
                throw $exception;
            }
            $sync->fail($this->tenantId, $this->runId, $exception->getMessage());
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::warning('ZonaProp catalog sync failed', [
            'tenant_id' => $this->tenantId,
            'run_id' => $this->runId,
            'offset' => $this->offset,
            'exception' => $exception,
        ]);

        app(ZonaPropCatalogSync::class)->fail(
            $this->tenantId,
            $this->runId,
            match (true) {
                $exception instanceof ZonaPropSyncException => $exception->getMessage(),
                default => ZonaPropSyncException::UNREACHABLE,
            },
        );
    }
}

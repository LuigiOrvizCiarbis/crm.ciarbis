<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Envía un score a Langfuse.
 *
 * El id del score es determinístico: Langfuse actualiza un score cuando
 * llegan el mismo id y el mismo timestamp, así un reintento o un reenvío lo
 * sobrescribe en vez de duplicarlo.
 *
 * La API recibe una lista de scores y responde 202 si los aceptó todos o
 * 207 con los rechazados. Un 207 es un rechazo de validación: el job falla
 * sin reintentar, porque reenviar el mismo score no lo arregla.
 */
abstract class LangfuseScoreJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60];

    public function handle(): void
    {
        $publicKey = config('langfuse.public_key');
        $secretKey = config('langfuse.secret_key');

        if (! config('langfuse.enabled') || blank($publicKey) || blank($secretKey)) {
            return;
        }

        $response = Http::withBasicAuth($publicKey, $secretKey)
            ->timeout((float) config('langfuse.timeout'))
            ->acceptJson()
            ->post(config('langfuse.host').'/api/public/scores', [$this->payload()])
            ->throw();

        if ((int) $response->json('rejected', 0) > 0) {
            $this->fail(new RuntimeException('Langfuse rechazó el score: '.json_encode($response->json('errors'))));
        }
    }

    /**
     * El score con el formato de la API de Langfuse.
     *
     * @return array<string, mixed>
     */
    abstract protected function payload(): array;

    /**
     * Incluye el entorno: si staging y producción comparten proyecto de
     * Langfuse, los ids autoincrementales de cada uno no se pisan.
     */
    protected static function environmentScoreId(string $suffix): string
    {
        return 'crm-'.config('langfuse.environment').'-'.$suffix;
    }
}

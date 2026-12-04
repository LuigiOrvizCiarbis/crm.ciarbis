<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Deja en Langfuse el score que corresponde al estado actual: lo crea o, si
 * ya no corresponde (payload null), lo borra.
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

        $request = Http::withBasicAuth($publicKey, $secretKey)
            ->timeout((float) config('langfuse.timeout'))
            ->acceptJson();

        $payload = $this->payload();
        $payload === null ? $this->delete($request) : $this->send($request, $payload);
    }

    abstract public function scoreId(): string;

    /**
     * El score con el formato de la API de Langfuse, o null si no tiene que existir.
     *
     * @return array<string, mixed>|null
     */
    abstract protected function payload(): ?array;

    /**
     * Incluye el entorno: si staging y producción comparten proyecto de
     * Langfuse, los ids autoincrementales de cada uno no se pisan.
     */
    protected static function environmentScoreId(string $suffix): string
    {
        return 'crm-'.config('langfuse.environment').'-'.$suffix;
    }

    /** @param  array<string, mixed>  $payload */
    private function send(PendingRequest $request, array $payload): void
    {
        $response = $request->post(config('langfuse.host').'/api/public/scores', [$payload])->throw();

        if ((int) $response->json('rejected', 0) > 0) {
            $this->fail(new RuntimeException('Langfuse rechazó el score: '.json_encode($response->json('errors'))));
        }
    }

    /** Un 404 es que el score ya no existe (o nunca llegó a crearse): lo buscado. */
    private function delete(PendingRequest $request): void
    {
        $response = $request->delete(config('langfuse.host').'/api/public/scores/'.rawurlencode($this->scoreId()));

        if ($response->status() !== 404) {
            $response->throw();
        }
    }
}

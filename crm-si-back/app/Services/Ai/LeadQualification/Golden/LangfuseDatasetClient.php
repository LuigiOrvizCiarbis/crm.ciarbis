<?php

namespace App\Services\Ai\LeadQualification\Golden;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/** Lo mínimo de la API pública de datasets de Langfuse que usa el examen de referencia. */
class LangfuseDatasetClient
{
    private const PAGE_SIZE = 50;

    public function ensureConfigured(): void
    {
        if (blank(config('langfuse.public_key')) || blank(config('langfuse.secret_key'))) {
            throw new RuntimeException('Faltan LANGFUSE_PUBLIC_KEY / LANGFUSE_SECRET_KEY.');
        }
    }

    public function ensureDataset(string $name, string $description): void
    {
        $this->request()->post($this->url('/api/public/v2/datasets'), ['name' => $name, 'description' => $description])->throw();
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $expected
     * @param  array<string, mixed>  $metadata
     */
    public function upsertItem(string $dataset, string $id, array $input, array $expected, array $metadata): void
    {
        $this->request()->post($this->url('/api/public/dataset-items'), [
            'datasetName' => $dataset,
            'id' => $id,
            'input' => $input,
            'expectedOutput' => $expected,
            'metadata' => $metadata,
        ])->throw();
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function items(string $dataset): \Generator
    {
        for ($page = 1; ; $page++) {
            $response = $this->request()->get($this->url('/api/public/dataset-items'), [
                'datasetName' => $dataset,
                'page' => $page,
                'limit' => self::PAGE_SIZE,
            ])->throw();

            foreach ((array) $response->json('data', []) as $item) {
                yield $item;
            }

            if ($page >= (int) $response->json('meta.totalPages', 1)) {
                return;
            }
        }
    }

    /** @param  array<string, mixed>  $metadata */
    public function linkRunItem(string $run, string $itemId, string $traceId, ?string $observationId, array $metadata): void
    {
        $this->request()->post($this->url('/api/public/dataset-run-items'), array_filter([
            'runName' => $run,
            'datasetItemId' => $itemId,
            'traceId' => $traceId,
            'observationId' => $observationId,
            'metadata' => $metadata,
        ], fn ($value) => $value !== null))->throw();
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth((string) config('langfuse.public_key'), (string) config('langfuse.secret_key'))
            ->timeout((float) config('langfuse.timeout'))
            ->acceptJson();
    }

    private function url(string $path): string
    {
        return rtrim((string) config('langfuse.host'), '/').$path;
    }
}

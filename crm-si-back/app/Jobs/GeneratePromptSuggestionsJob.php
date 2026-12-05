<?php

namespace App\Jobs;

use App\Enums\PromptOptimizationStatus;
use App\Exceptions\PromptOptimizationException;
use App\Models\PromptOptimizationRun;
use App\Services\Ai\PromptOptimization\PromptOptimizationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Genera las sugerencias de "Optimizar prompt". Sin reintentos: cada intento
 * cobra al tenant una llamada al modelo; si falla, la corrida queda fallida
 * y el cliente puede volver a pedirla (las fallidas no cuentan para el límite).
 */
class GeneratePromptSuggestionsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public int $runId)
    {
        $this->onQueue('default');
    }

    public function handle(PromptOptimizationService $service): void
    {
        $run = $this->pendingRun();
        if ($run === null) {
            return;
        }

        try {
            $service->generate($run);
        } catch (PromptOptimizationException $e) {
            $service->markFailed($run, $e->getMessage());
        } catch (Throwable $e) {
            Log::warning('GeneratePromptSuggestionsJob: falló la generación', ['run_id' => $run->id, 'error' => $e->getMessage()]);
            $service->markFailed($run, 'No se pudieron generar las sugerencias. Probá de nuevo más tarde.');
        }
    }

    /** Timeout o worker caído: la corrida no puede quedar pendiente para siempre. */
    public function failed(?Throwable $exception): void
    {
        $run = $this->pendingRun();
        if ($run !== null) {
            app(PromptOptimizationService::class)->markFailed($run, 'La generación tardó demasiado. Probá de nuevo.');
        }
    }

    private function pendingRun(): ?PromptOptimizationRun
    {
        // Corre sin usuario autenticado: el scope de tenant no filtra nada.
        return PromptOptimizationRun::withoutGlobalScopes()
            ->whereKey($this->runId)
            ->where('status', PromptOptimizationStatus::Pending)
            ->first();
    }
}

<?php

namespace App\Console\Commands;

use App\Models\AiConfig;
use App\Services\Ai\BotPrompt;
use App\Services\Observability\Langfuse\LangfusePrompts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Sincroniza los prompts del bot con Langfuse (corre cada minuto):
 *
 * - Copia la versión publicada de cada regla común a synced_bot_prompts y a
 *   la caché, de donde la leen las respuestas.
 * - Publica en Langfuse los prompts de tenant guardados en el CRM que todavía
 *   no tienen versión allá. Un envío que falla se reintenta en la próxima
 *   corrida, así que también carga los prompts que ya existían.
 *
 * Con Langfuse apagado no hace nada: el bot usa los textos del código.
 */
class SyncLangfusePrompts extends Command
{
    // Tope por corrida: el primer deploy publica todos los tenants en pocos minutos sin pasarse del minuto.
    private const TENANT_PROMPTS_PER_RUN = 20;

    protected $signature = 'langfuse:sync-prompts';

    protected $description = 'Copia las reglas del bot desde Langfuse y publica allá los prompts de tenant nuevos';

    public function handle(LangfusePrompts $prompts): int
    {
        if (! $prompts->isConfigured()) {
            $this->info('Langfuse apagado: no hay nada que sincronizar.');

            return Command::SUCCESS;
        }

        foreach (BotPrompt::cases() as $prompt) {
            $this->attempt("regla {$prompt->value}", fn () => $prompts->sync($prompt));
        }

        foreach ($this->unpublishedTenantPrompts() as $config) {
            $this->attempt("prompt del tenant {$config->tenant_id}", fn () => $this->publish($prompts, $config));
        }

        return Command::SUCCESS;
    }

    /** @return iterable<AiConfig> */
    private function unpublishedTenantPrompts(): iterable
    {
        return AiConfig::withoutGlobalScopes()
            ->with('tenant')
            ->whereNotNull('system_prompt')
            ->where('system_prompt', '!=', '')
            ->whereNull('langfuse_prompt_version')
            ->orderBy('id')
            ->limit(self::TENANT_PROMPTS_PER_RUN)
            ->get();
    }

    private function publish(LangfusePrompts $prompts, AiConfig $config): void
    {
        $version = $prompts->publishTenantPrompt($config);

        // Solo si el texto sigue siendo el publicado: si el tenant lo cambió
        // mientras tanto, la versión no le corresponde y se publica el nuevo
        // en la próxima corrida.
        AiConfig::withoutGlobalScopes()
            ->whereKey($config->id)
            ->where('system_prompt', $config->system_prompt)
            ->update(['langfuse_prompt_version' => $version]);
    }

    /** Un error en un prompt no frena a los demás. */
    private function attempt(string $label, \Closure $sync): void
    {
        try {
            $sync();
        } catch (\Throwable $e) {
            Log::warning('SyncLangfusePrompts: no se pudo sincronizar '.$label, ['error' => $e->getMessage()]);
        }
    }
}

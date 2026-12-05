<?php

namespace App\Services\Ai\PromptOptimization;

use App\Ai\Agents\PromptOptimizer;
use App\Enums\PromptOptimizationStatus;
use App\Exceptions\AssistantException;
use App\Exceptions\PromptOptimizationException;
use App\Http\Controllers\Api\AiConfigController;
use App\Jobs\GeneratePromptSuggestionsJob;
use App\Models\AiConfig;
use App\Models\PromptOptimizationRun;
use App\Models\User;
use App\Services\Ai\Assistant\AssistantProviderResolver;
use App\Services\Ai\BotPrompt;
use App\Services\Observability\Langfuse\LangfusePrompts;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * "Optimizar prompt": junta la evidencia del tenant, le pide sugerencias al
 * optimizador y aplica las que el cliente acepta. Una vez por día por tenant;
 * las corridas que fallan no cuentan.
 */
final class PromptOptimizationService
{
    public const COOLDOWN_HOURS = 24;

    /** Una corrida pendiente más vieja que esto se cortó (worker caído, timeout). */
    private const STALE_PENDING_MINUTES = 15;

    private const KINDS = ['prompt', 'missing_info', 'global_rule'];

    public function __construct(
        private readonly PromptOptimizationEvidence $evidence,
        private readonly LangfusePrompts $prompts,
        private readonly AssistantProviderResolver $providers,
    ) {}

    /** El prompt que usa hoy el bot del tenant: el suyo, o el genérico si no escribió uno. */
    public function currentPrompt(?AiConfig $config): string
    {
        return filled($config?->system_prompt)
            ? (string) $config->system_prompt
            : $this->prompts->resolve(BotPrompt::DefaultSystemPrompt)->text;
    }

    /**
     * Si el botón está disponible y, si no, por qué.
     *
     * @return array{replies_with_signals: ?int, blocked_reason: ?string, next_available_at: ?string, latest_run: ?PromptOptimizationRun}
     */
    public function status(int $tenantId): array
    {
        $latest = $this->latestRun($tenantId);
        $nextAvailableAt = $this->nextAvailableAt($tenantId);

        try {
            $count = $this->evidence->countRepliesWithSignals($tenantId);
        } catch (RequestException|ConnectionException) {
            $count = null;
        }

        $blockedReason = match (true) {
            ! $this->hasApiKey($tenantId) => 'no_api_key',
            $latest?->status === PromptOptimizationStatus::Pending => 'running',
            $nextAvailableAt !== null => 'daily_limit',
            $count === null => 'signals_unavailable',
            $count < PromptOptimizationEvidence::MIN_REPLIES_WITH_SIGNALS => 'not_enough_signals',
            default => null,
        };

        return [
            'replies_with_signals' => $count,
            'blocked_reason' => $blockedReason,
            'next_available_at' => $nextAvailableAt?->toIso8601String(),
            'latest_run' => $latest,
        ];
    }

    /**
     * Encola una corrida. El lock evita dos corridas por un doble clic.
     *
     * @throws PromptOptimizationException
     */
    public function start(User $user): PromptOptimizationRun
    {
        $tenantId = (int) $user->tenant_id;
        $lock = Cache::lock('prompt-optimization:start:'.$tenantId, 10);
        if (! $lock->get()) {
            throw new PromptOptimizationException('Ya se están generando sugerencias.', 'running', 409);
        }

        try {
            $status = $this->status($tenantId);
            $error = match ($status['blocked_reason']) {
                'no_api_key' => ['Cargá una API key de IA para generar sugerencias.', 422],
                'running' => ['Ya se están generando sugerencias.', 409],
                'daily_limit' => ['Ya se generaron sugerencias hoy. Podés volver a pedirlas en 24 horas.', 429],
                'signals_unavailable' => ['No se pudieron leer las calificaciones de las respuestas. Probá de nuevo en unos minutos.', 503],
                'not_enough_signals' => ['Todavía no hay suficientes respuestas calificadas.', 422],
                default => null,
            };
            if ($error !== null) {
                throw new PromptOptimizationException($error[0], (string) $status['blocked_reason'], $error[1]);
            }

            $run = PromptOptimizationRun::query()->create([
                'tenant_id' => $tenantId,
                'requested_by' => $user->id,
                'status' => PromptOptimizationStatus::Pending,
                'base_prompt' => $this->currentPrompt(AiConfig::query()->where('tenant_id', $tenantId)->first()),
                'replies_with_signals' => (int) $status['replies_with_signals'],
            ]);
        } finally {
            $lock->release();
        }

        GeneratePromptSuggestionsJob::dispatch($run->id);

        return $run;
    }

    /**
     * Genera las sugerencias de una corrida pendiente (corre en el job).
     *
     * @throws PromptOptimizationException
     */
    public function generate(PromptOptimizationRun $run): void
    {
        $tenantId = (int) $run->tenant_id;
        $evidence = $this->evidence->repliesWithSignals($tenantId);
        if (count($evidence) < PromptOptimizationEvidence::MIN_REPLIES_WITH_SIGNALS) {
            throw new PromptOptimizationException('Todavía no hay suficientes respuestas calificadas.', 'not_enough_signals', 422);
        }

        try {
            $provider = $this->providers->resolveTenantBot($tenantId);
        } catch (AssistantException $e) {
            throw new PromptOptimizationException($e->getMessage(), $e->errorCode, $e->status);
        }

        $selected = $this->evidence->select($evidence);
        $agent = new PromptOptimizer(
            $tenantId,
            $run->tenant?->name,
            $provider->config,
            $provider->model,
            $this->prompts->resolve(BotPrompt::PromptOptimizer)->text,
        );
        $response = $agent->prompt($this->input($run, $selected));

        $byMessage = [];
        foreach ($selected as $item) {
            $byMessage[$item->messageId] = $item;
        }

        $run->update([
            'status' => PromptOptimizationStatus::Completed,
            'suggestions' => $this->validSuggestions((array) ($response['suggestions'] ?? []), $run->base_prompt, $byMessage),
            'replies_with_signals' => count($evidence),
            'completed_at' => now(),
        ]);
    }

    public function markFailed(PromptOptimizationRun $run, string $error): void
    {
        $run->update(['status' => PromptOptimizationStatus::Failed, 'error' => Str::limit($error, 480)]);
    }

    /**
     * Aplica las sugerencias aceptadas sobre el prompt actual y cierra la
     * corrida; las demás quedan descartadas. Con ninguna aceptada solo cierra.
     *
     * @param  list<string>  $acceptedIds
     *
     * @throws PromptOptimizationException
     */
    public function apply(PromptOptimizationRun $run, array $acceptedIds): string
    {
        return DB::transaction(function () use ($run, $acceptedIds): string {
            $run = PromptOptimizationRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($run->status !== PromptOptimizationStatus::Completed || $run->reviewed_at !== null) {
                throw new PromptOptimizationException('Estas sugerencias ya se revisaron.', 'already_reviewed', 409);
            }

            $config = AiConfig::query()->where('tenant_id', $run->tenant_id)->lockForUpdate()->first();
            $current = $this->currentPrompt($config);
            $suggestions = (array) $run->suggestions;
            $accepted = array_values(array_filter(
                $suggestions,
                fn (array $suggestion) => $suggestion['kind'] === 'prompt' && in_array($suggestion['id'], $acceptedIds, true),
            ));

            if ($accepted !== [] && $current !== $run->base_prompt) {
                throw new PromptOptimizationException(
                    'El prompt cambió desde que se generaron las sugerencias. Pedí sugerencias nuevas mañana o aplicá los cambios a mano.',
                    'prompt_changed',
                    409,
                );
            }

            $prompt = $current;
            foreach ($accepted as $suggestion) {
                $prompt = $this->applyEdit($prompt, $suggestion['find'], $suggestion['replace'])
                    ?? throw new PromptOptimizationException(
                        "La sugerencia \"{$suggestion['title']}\" choca con otra que también aceptaste. Aceptalas por separado.",
                        'conflict',
                        409,
                    );
            }
            if (mb_strlen($prompt) > AiConfigController::SYSTEM_PROMPT_MAX_LENGTH) {
                throw new PromptOptimizationException('Con esos cambios el prompt supera el largo máximo.', 'too_long', 422);
            }

            if ($accepted !== [] && $config !== null) {
                $config->system_prompt = $prompt;
                // La versión de Langfuse era del texto anterior: langfuse:sync-prompts publica el nuevo.
                $config->langfuse_prompt_version = null;
                $config->save();
            }

            $acceptedSet = array_column($accepted, 'id');
            $run->update([
                'suggestions' => array_map(fn (array $suggestion) => [
                    ...$suggestion,
                    'decision' => $suggestion['kind'] !== 'prompt' ? null : (in_array($suggestion['id'], $acceptedSet, true) ? 'accepted' : 'dismissed'),
                ], $suggestions),
                'reviewed_at' => now(),
            ]);

            return $prompt;
        });
    }

    /**
     * Las sugerencias que se pueden mostrar y aplicar: con evidencia que
     * realmente se le pasó y, si cambian el prompt, con un fragmento que
     * existe una sola vez. El resto se descarta en silencio.
     *
     * @param  array<int, mixed>  $raw
     * @param  array<int, ReplyEvidence>  $byMessage
     * @return list<array<string, mixed>>
     */
    private function validSuggestions(array $raw, string $basePrompt, array $byMessage): array
    {
        $valid = [];
        foreach (array_slice($raw, 0, PromptOptimizer::MAX_SUGGESTIONS) as $item) {
            if (! is_array($item) || ! in_array($item['kind'] ?? null, self::KINDS, true)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            $problem = trim((string) ($item['problem'] ?? ''));
            $evidence = collect((array) ($item['evidence_message_ids'] ?? []))
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->filter(fn (int $id) => isset($byMessage[$id]))
                ->map(fn (int $id) => ['message_id' => $id, 'conversation_id' => $byMessage[$id]->conversationId])
                ->values()
                ->all();
            if ($title === '' || $problem === '' || $evidence === []) {
                continue;
            }

            $find = $replace = '';
            if ($item['kind'] === 'prompt') {
                $find = (string) ($item['find'] ?? '');
                $replace = trim((string) ($item['replace'] ?? ''));
                $edited = $this->applyEdit($basePrompt, $find, $replace);
                if ($edited === null || $edited === $basePrompt || mb_strlen($edited) > AiConfigController::SYSTEM_PROMPT_MAX_LENGTH) {
                    continue;
                }
            }

            $valid[] = [
                'id' => 's'.(count($valid) + 1),
                'kind' => $item['kind'],
                'title' => Str::limit($title, 120),
                'problem' => Str::limit($problem, 1000),
                'find' => $find,
                'replace' => $replace,
                'evidence' => $evidence,
                'decision' => null,
            ];
        }

        return $valid;
    }

    /**
     * Reemplaza el fragmento si aparece exactamente una vez, o agrega al
     * final si no hay fragmento. Null si no se puede aplicar.
     */
    private function applyEdit(string $prompt, string $find, string $replace): ?string
    {
        if ($find === '') {
            return $replace === '' ? null : rtrim($prompt)."\n\n".$replace;
        }

        return substr_count($prompt, $find) === 1 ? Str::replaceFirst($find, $replace, $prompt) : null;
    }

    /**
     * @param  list<ReplyEvidence>  $selected
     */
    private function input(PromptOptimizationRun $run, array $selected): string
    {
        $locale = User::query()->find($run->requested_by)?->preferencesWithDefaults()['locale'] ?? 'es';
        $language = $locale === 'en' ? 'inglés' : 'español';

        $replies = collect($selected)->map(fn (ReplyEvidence $item) => implode("\n", [
            '<respuesta id="'.$item->messageId.'">',
            'Señales:',
            ...array_map(fn (string $signal) => '- '.$signal, $item->signals),
            'Conversación ("›››" marca la respuesta evaluada):',
            $this->evidence->transcript((int) $run->tenant_id, $item),
            '</respuesta>',
        ]))->implode("\n\n");

        return "Idioma para title y problem: {$language}.\n\n"
            ."<prompt_actual>\n{$run->base_prompt}\n</prompt_actual>\n\n"
            ."<respuestas_evaluadas>\n{$replies}\n</respuestas_evaluadas>";
    }

    private function latestRun(int $tenantId): ?PromptOptimizationRun
    {
        $latest = PromptOptimizationRun::query()->where('tenant_id', $tenantId)->latest('id')->first();

        if ($latest?->status === PromptOptimizationStatus::Pending
            && $latest->created_at->lt(now()->subMinutes(self::STALE_PENDING_MINUTES))) {
            $this->markFailed($latest, 'La generación se cortó. Probá de nuevo.');
        }

        return $latest;
    }

    /** Las corridas que fallaron no cuentan: el cliente puede reintentar enseguida. */
    private function nextAvailableAt(int $tenantId): ?Carbon
    {
        $last = PromptOptimizationRun::query()
            ->where('tenant_id', $tenantId)
            ->where('status', '!=', PromptOptimizationStatus::Failed)
            ->where('created_at', '>', now()->subHours(self::COOLDOWN_HOURS))
            ->latest('id')
            ->first();

        return $last?->created_at->copy()->addHours(self::COOLDOWN_HOURS);
    }

    private function hasApiKey(int $tenantId): bool
    {
        return filled(AiConfig::query()->where('tenant_id', $tenantId)->value('api_key'));
    }
}

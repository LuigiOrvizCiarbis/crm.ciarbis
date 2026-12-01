<?php

namespace App\Services\Observability\Langfuse;

use App\Models\AiConfig;
use App\Models\SyncedBotPrompt;
use App\Services\Ai\BotPrompt;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Prompts del bot en Langfuse (Prompt Management).
 *
 * - Reglas comunes (BotPrompt): se editan en Langfuse. El scheduler copia
 *   cada minuto la versión publicada a la tabla synced_bot_prompts (y a la
 *   caché, delante de la tabla). Las respuestas nunca esperan a Langfuse, y
 *   ni una caída de Langfuse ni el cache:clear del deploy cambian el bot:
 *   queda la última versión copiada o, si nunca hubo, el texto del código.
 * - Prompt de cada tenant: se sigue editando en el CRM y el bot lo lee de la
 *   base. Cada texto guardado se copia como versión nueva en Langfuse, para
 *   tener historial y comparar las respuestas por versión.
 */
final class LangfusePrompts
{
    private const CACHE_PREFIX = 'langfuse-prompt:';

    public function isConfigured(): bool
    {
        return config('langfuse.enabled')
            && filled(config('langfuse.public_key'))
            && filled(config('langfuse.secret_key'));
    }

    /**
     * Última versión copiada de Langfuse, o el texto del código si nunca se
     * copió. Con Langfuse apagado vale el código: apagarlo es la forma de
     * volver a los textos del repo, aunque haya versiones copiadas.
     */
    public function resolve(BotPrompt $prompt): PromptVersion
    {
        if (! $this->isConfigured()) {
            return new PromptVersion($prompt->value, $prompt->fallback());
        }

        $synced = Cache::get($this->cacheKey($prompt)) ?? $this->rememberStored($prompt);

        return is_array($synced)
            ? new PromptVersion($prompt->value, $synced['text'], $synced['version'])
            : new PromptVersion($prompt->value, $prompt->fallback());
    }

    /**
     * Lee de la tabla la última versión copiada y la vuelve a poner en la
     * caché. Sin fila no se cachea nada: el próximo sync la crea.
     *
     * @return array{text: string, version: int}|null
     */
    private function rememberStored(BotPrompt $prompt): ?array
    {
        $stored = SyncedBotPrompt::query()
            ->where('name', $prompt->value)
            ->where('label', $this->label())
            ->first();
        if ($stored === null) {
            return null;
        }

        $synced = ['text' => $stored->text, 'version' => $stored->version];
        Cache::forever($this->cacheKey($prompt), $synced);

        return $synced;
    }

    /**
     * Copia a la tabla y a la caché la versión con la etiqueta configurada.
     * Un prompt que no existe (o perdió la etiqueta) se crea con el texto del código.
     *
     * @throws RequestException
     */
    public function sync(BotPrompt $prompt): PromptVersion
    {
        $response = $this->request()->get($this->baseUrl().'/'.rawurlencode($prompt->value), ['label' => $this->label()]);
        $data = $response->status() === 404
            ? $this->create($prompt->value, $prompt->fallback(), [], 'Texto inicial, tomado del código')
            : $response->throw()->json();

        $synced = ['text' => (string) $data['prompt'], 'version' => (int) $data['version']];
        SyncedBotPrompt::query()->updateOrCreate(['name' => $prompt->value, 'label' => $this->label()], $synced);
        Cache::forever($this->cacheKey($prompt), $synced);

        return new PromptVersion($prompt->value, $synced['text'], $synced['version']);
    }

    /**
     * Crea en Langfuse la versión del prompt del tenant y devuelve su número.
     *
     * @throws RequestException
     */
    public function publishTenantPrompt(AiConfig $config): int
    {
        $tenantName = (string) $config->tenant?->name;
        $tags = $tenantName !== '' ? ['tenant:'.$tenantName] : [];

        return (int) $this->create(self::tenantPromptName($config->tenant_id), (string) $config->system_prompt, $tags, 'Guardado desde el CRM')['version'];
    }

    /**
     * Incluye el entorno, como los ids de los scores: si staging y producción
     * comparten proyecto de Langfuse, el tenant 41 de uno no pisa al del otro.
     */
    public static function tenantPromptName(int $tenantId): string
    {
        return 'whatsapp-bot/'.config('langfuse.environment').'/tenant-'.$tenantId;
    }

    /**
     * @param  list<string>  $tags
     * @return array<string, mixed>
     *
     * @throws RequestException
     */
    private function create(string $name, string $text, array $tags, string $commitMessage): array
    {
        return $this->request()->post($this->baseUrl(), [
            'name' => $name,
            'type' => 'text',
            'prompt' => $text,
            'labels' => [$this->label()],
            'tags' => $tags,
            'commitMessage' => $commitMessage,
        ])->throw()->json();
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth((string) config('langfuse.public_key'), (string) config('langfuse.secret_key'))
            ->timeout((float) config('langfuse.timeout'))
            ->acceptJson();
    }

    private function baseUrl(): string
    {
        return config('langfuse.host').'/api/public/v2/prompts';
    }

    private function label(): string
    {
        return (string) config('langfuse.prompt_label');
    }

    private function cacheKey(BotPrompt $prompt): string
    {
        return self::CACHE_PREFIX.$this->label().':'.$prompt->value;
    }
}

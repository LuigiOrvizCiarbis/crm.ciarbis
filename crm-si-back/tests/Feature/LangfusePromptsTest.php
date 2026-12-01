<?php

namespace Tests\Feature;

use App\Enums\AiProvider;
use App\Models\AiConfig;
use App\Models\Tenant;
use App\Services\Ai\BotPrompt;
use App\Services\AiReplyService;
use App\Services\Observability\Langfuse\LangfusePrompts;
use App\Services\Observability\Langfuse\PromptVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LangfusePromptsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'langfuse.enabled' => true,
            'langfuse.public_key' => 'pk-lf-test',
            'langfuse.secret_key' => 'sk-lf-test',
            'langfuse.environment' => 'testing',
        ]);
    }

    public function test_sync_uses_the_published_rule_and_creates_missing_ones_from_the_code(): void
    {
        $this->fakeLangfuse([BotPrompt::HandoffRule->value => ['Derivá con la herramienta.', 4]]);

        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        $prompts = app(LangfusePrompts::class);
        $this->assertEquals(new PromptVersion(BotPrompt::HandoffRule->value, 'Derivá con la herramienta.', 4), $prompts->resolve(BotPrompt::HandoffRule));
        // Las que no existían en Langfuse se crean con el texto del código y quedan publicadas.
        $this->assertEquals(new PromptVersion(BotPrompt::HistoryOverrideRule->value, AiReplyService::HISTORY_OVERRIDE_RULE, 1), $prompts->resolve(BotPrompt::HistoryOverrideRule));
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['name'] === BotPrompt::DefaultSystemPrompt->value
            && $request['prompt'] === AiReplyService::DEFAULT_SYSTEM_PROMPT
            && $request['labels'] === ['production']);
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && str_ends_with($request->url(), '/api/public/v2/prompts/whatsapp-bot%2Fhandoff-rule?label=production'));
    }

    public function test_a_failed_sync_keeps_the_last_synced_rule(): void
    {
        $down = false;
        Http::fake(function () use (&$down) {
            return $down
                ? Http::response(['message' => 'unavailable'], 503)
                : Http::response($this->prompt(BotPrompt::HandoffRule->value, 'Derivá con la herramienta.', 4));
        });
        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        $down = true;
        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        $this->assertSame(4, app(LangfusePrompts::class)->resolve(BotPrompt::HandoffRule)->version);
    }

    /** El deploy corre cache:clear: el bot sigue con la versión editada en Langfuse, no vuelve al texto del código. */
    public function test_the_synced_rule_survives_a_cache_flush(): void
    {
        $this->fakeLangfuse([BotPrompt::HandoffRule->value => ['Derivá con la herramienta.', 4]]);
        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        Cache::flush();

        $this->assertEquals(new PromptVersion(BotPrompt::HandoffRule->value, 'Derivá con la herramienta.', 4), app(LangfusePrompts::class)->resolve(BotPrompt::HandoffRule));
    }

    public function test_disabling_langfuse_goes_back_to_the_code_text_even_after_a_sync(): void
    {
        $this->fakeLangfuse([BotPrompt::HandoffRule->value => ['Derivá con la herramienta.', 4]]);
        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        config(['langfuse.enabled' => false]);

        $this->assertEquals(new PromptVersion(BotPrompt::HandoffRule->value, AiReplyService::HANDOFF_RULE), app(LangfusePrompts::class)->resolve(BotPrompt::HandoffRule));
    }

    public function test_sync_publishes_unpublished_tenant_prompts_and_records_the_version(): void
    {
        $tenant = Tenant::create(['name' => 'Taquito']);
        $config = AiConfig::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'provider' => AiProvider::CLAUDE,
            'enabled' => true,
            'system_prompt' => 'Sos el asistente de {{tenant_name}}.',
        ]);
        $withoutPrompt = AiConfig::withoutGlobalScopes()->create([
            'tenant_id' => Tenant::create(['name' => 'Sin prompt'])->id,
            'provider' => AiProvider::CLAUDE,
            'enabled' => true,
        ]);
        $this->fakeLangfuse([], tenantVersion: 3);

        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        $this->assertSame(3, $config->fresh()->langfuse_prompt_version);
        $this->assertNull($withoutPrompt->fresh()->langfuse_prompt_version);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['name'] === "whatsapp-bot/testing/tenant-{$tenant->id}"
            && $request['prompt'] === 'Sos el asistente de {{tenant_name}}.'
            && $request['tags'] === ['tenant:Taquito']);
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST'
            && $request['name'] === "whatsapp-bot/testing/tenant-{$withoutPrompt->tenant_id}");
    }

    public function test_disabled_langfuse_sends_nothing(): void
    {
        config(['langfuse.enabled' => false]);
        Http::fake();

        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame(AiReplyService::HANDOFF_RULE, app(LangfusePrompts::class)->resolve(BotPrompt::HandoffRule)->text);
    }

    /**
     * Langfuse falso: las reglas de $published responden con su texto y
     * versión; el resto da 404. Cada POST crea la versión 1 (o $tenantVersion
     * para los prompts de tenant).
     *
     * @param  array<string, array{0: string, 1: int}>  $published
     */
    private function fakeLangfuse(array $published, int $tenantVersion = 1): void
    {
        Http::fake(function (Request $request) use ($published, $tenantVersion) {
            if ($request->method() === 'POST') {
                $version = str_contains($request['name'], '/tenant-') ? $tenantVersion : 1;

                return Http::response($this->prompt($request['name'], $request['prompt'], $version), 201);
            }

            foreach ($published as $name => [$text, $version]) {
                if (str_contains($request->url(), rawurlencode($name))) {
                    return Http::response($this->prompt($name, $text, $version));
                }
            }

            return Http::response(['message' => 'Prompt not found'], 404);
        });
    }

    /** @return array<string, mixed> */
    private function prompt(string $name, string $text, int $version): array
    {
        return ['name' => $name, 'type' => 'text', 'prompt' => $text, 'version' => $version, 'labels' => ['production'], 'tags' => [], 'config' => []];
    }
}

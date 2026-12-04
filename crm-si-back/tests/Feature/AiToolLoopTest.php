<?php

namespace Tests\Feature;

use App\Enums\AiProvider as AiProviderEnum;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\AiConfig;
use App\Models\Message;
use App\Models\Task;
use App\Services\Ai\AiProvider;
use App\Services\Ai\AiTool;
use App\Services\Ai\AiToolset;
use App\Services\Ai\BotPrompt;
use App\Services\Ai\Providers\AnthropicProvider;
use App\Services\Ai\Providers\OpenAiProvider;
use App\Services\Ai\ToolLoopDeadline;
use App\Services\AiReplyService;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\Observability\Langfuse\ObservationType;
use App\Services\Observability\Langfuse\TraceContext;
use ArrayObject;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use OpenTelemetry\SDK\Trace\SpanDataInterface;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use Psr\Http\Message\RequestInterface;
use Tests\Feature\Concerns\AiSchedulingFixtures;
use Tests\TestCase;

/**
 * Loop de herramientas de los drivers de IA contra respuestas HTTP simuladas.
 */
class AiToolLoopTest extends TestCase
{
    use AiSchedulingFixtures, RefreshDatabase;

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    protected function tearDown(): void
    {
        AnthropicProvider::$testHttpClient = null;
        OpenAiProvider::$testHttpClient = null;
        $this->resetSchedulingFakes();

        parent::tearDown();
    }

    public function test_anthropic_runs_tool_and_returns_final_text(): void
    {
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'consultar', 'input' => []]], 'tool_use'),
            $this->anthropicMessage([['type' => 'text', 'text' => 'Tengo lunes 11:00 o 11:30.']]),
        ]);
        $toolset = $this->fakeToolset();

        $reply = (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'claude-test', $toolset);

        $this->assertSame('Tengo lunes 11:00 o 11:30.', $reply);
        $this->assertSame([['consultar', []]], $toolset->calls);

        $first = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertSame('consultar', $first['tools'][0]['name']);

        // La segunda ronda reenvía el tool_use (input como objeto JSON) y su resultado.
        $second = (string) $this->history[1]['request']->getBody();
        $this->assertStringContainsString('"input":{}', $second);
        $body = json_decode($second, true);
        $this->assertSame('tool_result', $body['messages'][2]['content'][0]['type']);
        $this->assertSame('toolu_1', $body['messages'][2]['content'][0]['tool_use_id']);
        $this->assertSame('resultado de consultar', $body['messages'][2]['content'][0]['content']);
    }

    /**
     * Con thinking (Claude 5+) la API rechaza con 400 la ronda siguiente si
     * el turno assistant no trae sus bloques thinking intactos y en orden.
     */
    public function test_anthropic_echoes_thinking_blocks_between_tool_rounds(): void
    {
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([
                ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig_1'],
                ['type' => 'redacted_thinking', 'data' => 'opaque'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'consultar', 'input' => []],
            ], 'tool_use'),
            $this->anthropicMessage([['type' => 'text', 'text' => 'Tengo lunes 11:00.']]),
        ]);

        $reply = (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'claude-opus-5-5', $this->fakeToolset());

        $this->assertSame('Tengo lunes 11:00.', $reply);
        $assistant = json_decode((string) $this->history[1]['request']->getBody(), true)['messages'][1]['content'];
        $this->assertSame([
            ['type' => 'thinking', 'thinking' => '', 'signature' => 'sig_1'],
            ['type' => 'redacted_thinking', 'data' => 'opaque'],
        ], array_slice($assistant, 0, 2));
        $this->assertSame('tool_use', $assistant[2]['type']);
    }

    /**
     * Sin tiempo para ejecutar herramientas, el texto que acompaña al
     * tool_use ("¡Listo, agendado!") no se envía: la reserva no ocurrió.
     */
    public function test_anthropic_cut_with_pending_tool_call_returns_null(): void
    {
        config()->set('services.ai.tool_loop_budget_seconds', 20);
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([
                ['type' => 'text', 'text' => '¡Listo, agendado!'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'agendar', 'input' => ['inicio' => '2026-07-20 11:00']],
            ], 'tool_use'),
        ]);
        $toolset = $this->fakeToolset();

        $reply = (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'El lunes 11']], 'system', 'claude-test', $toolset);

        $this->assertNull($reply);
        $this->assertSame([], $toolset->calls);
    }

    public function test_openai_runs_tool_and_returns_final_text(): void
    {
        $this->mockAi(OpenAiProvider::class, [
            $this->openAiCompletion(null, [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'consultar', 'arguments' => '{"desde":"2026-07-21"}']]]),
            $this->openAiCompletion('Tengo martes 9:00.'),
        ]);
        $toolset = $this->fakeToolset();

        $reply = (new OpenAiProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'gpt-test', $toolset);

        $this->assertSame('Tengo martes 9:00.', $reply);
        $this->assertSame([['consultar', ['desde' => '2026-07-21']]], $toolset->calls);

        $second = json_decode((string) $this->history[1]['request']->getBody(), true);
        $this->assertSame('call_1', $second['messages'][2]['tool_calls'][0]['id']);
        $this->assertSame(['role' => 'tool', 'tool_call_id' => 'call_1', 'content' => 'resultado de consultar'], $second['messages'][3]);
    }

    public function test_openai_cut_with_pending_tool_call_returns_null(): void
    {
        config()->set('services.ai.tool_loop_budget_seconds', 20);
        $this->mockAi(OpenAiProvider::class, [
            $this->openAiCompletion('¡Listo, agendado!', [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'agendar', 'arguments' => '{}']]]),
        ]);
        $toolset = $this->fakeToolset();

        $this->assertNull((new OpenAiProvider('sk-test'))->generate([['role' => 'user', 'content' => 'x']], 'system', 'gpt-test', $toolset));
        $this->assertSame([], $toolset->calls);
    }

    public function test_anthropic_stops_before_second_tool_when_first_consumes_budget(): void
    {
        $clock = (object) ['now' => 1000.0];
        $this->app->instance(ToolLoopDeadline::class, new ToolLoopDeadline(80, static fn (): float => $clock->now));
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([
                ['type' => 'text', 'text' => '¡Listo, agendado!'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'consultar', 'input' => []],
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'agendar', 'input' => ['inicio' => '2026-07-20 11:00']],
            ], 'tool_use'),
        ]);
        $toolset = $this->fakeToolset(static function () use ($clock): void {
            $clock->now += 60;
        });

        $reply = (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'El lunes 11']], 'system', 'claude-test', $toolset);

        $this->assertNull($reply);
        $this->assertSame([['consultar', []]], $toolset->calls);
        $this->assertCount(1, $this->history);
    }

    public function test_openai_stops_before_second_tool_when_first_consumes_budget(): void
    {
        $clock = (object) ['now' => 1000.0];
        $this->app->instance(ToolLoopDeadline::class, new ToolLoopDeadline(80, static fn (): float => $clock->now));
        $this->mockAi(OpenAiProvider::class, [
            $this->openAiCompletion('¡Listo, agendado!', [
                ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'consultar', 'arguments' => '{}']],
                ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => 'agendar', 'arguments' => '{"inicio":"2026-07-20 11:00"}']],
            ]),
        ]);
        $toolset = $this->fakeToolset(static function () use ($clock): void {
            $clock->now += 60;
        });

        $reply = (new OpenAiProvider('sk-test'))->generate([['role' => 'user', 'content' => 'El lunes 11']], 'system', 'gpt-test', $toolset);

        $this->assertNull($reply);
        $this->assertSame([['consultar', []]], $toolset->calls);
        $this->assertCount(1, $this->history);
    }

    /**
     * El borrador lo revisa una persona antes de enviarlo: sólo se ofrece
     * consultar horarios, y un intento de agendar no reserva nada.
     */
    public function test_draft_only_offers_read_only_tools(): void
    {
        Queue::fake();
        $this->freezeMonday();
        [$tenant, $owner] = $this->makeTenantWithOwner();
        $this->connectGoogle($owner);
        $this->makeSchedulingConfig($tenant, ['mode' => 'approval']);
        $conversation = $this->makeConversation($tenant, $owner, $owner->id);
        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::CONTACT,
            'direction' => MessageDirection::INBOUND,
            'message_type' => MessageType::Text,
            'content' => 'Quiero el lunes a las 11',
        ]);
        $aiConfig = AiConfig::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'provider' => AiProviderEnum::CLAUDE,
            'model' => 'claude-test',
            'enabled' => true,
        ]);
        $aiConfig->setEncryptedApiKey('sk-test');

        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'agendar_turno', 'input' => ['inicio' => '2026-07-20 11:00']]], 'tool_use'),
            $this->anthropicMessage([['type' => 'text', 'text' => 'Te puedo agendar el lunes a las 11, ¿te confirmo?']]),
        ]);

        $reply = app(AiReplyService::class)->respond($conversation, $aiConfig);

        $this->assertSame('Te puedo agendar el lunes a las 11, ¿te confirmo?', $reply);
        $this->assertSame(0, Task::withoutGlobalScopes()->count());

        $first = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertSame(['consultar_disponibilidad'], array_column($first['tools'], 'name'));
        $this->assertStringContainsString('BORRADOR', $first['system'][0]['text']);
        $this->assertStringEndsWith(AiReplyService::HISTORY_OVERRIDE_RULE, $first['system'][0]['text']);
        $second = json_decode((string) $this->history[1]['request']->getBody(), true);
        $this->assertSame('Herramienta no disponible en un borrador.', $second['messages'][2]['content'][0]['content']);
    }

    /**
     * Con herramientas, la derivación va dentro del mismo loop: no hay una
     * llamada previa solo para decidir. Si la respuesta final falla después
     * de reservar, igual sale el aviso fijo del turno.
     */
    public function test_decide_uses_a_single_tool_loop_and_falls_back_to_booking_notice(): void
    {
        Queue::fake();
        $this->freezeMonday();
        [$tenant, $owner] = $this->makeTenantWithOwner();
        $this->connectGoogle($owner);
        $this->makeSchedulingConfig($tenant, ['mode' => 'approval']);
        $conversation = $this->makeConversation($tenant, $owner, $owner->id);
        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::CONTACT,
            'direction' => MessageDirection::INBOUND,
            'message_type' => MessageType::Text,
            'content' => 'Quiero el lunes a las 11',
        ]);
        $aiConfig = AiConfig::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'provider' => AiProviderEnum::CLAUDE,
            'model' => 'claude-test',
            'enabled' => true,
        ]);
        $aiConfig->setEncryptedApiKey('sk-test');

        $this->mockGoogle([$this->googleEvents()]);
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'agendar_turno', 'input' => ['inicio' => '2026-07-20 11:00']]], 'tool_use'),
            new Response(500, ['Content-Type' => 'application/json'], '{"type":"error","error":{"type":"api_error","message":"boom"}}'),
        ]);

        $decision = app(AiReplyService::class)->decide($conversation, $aiConfig);

        $this->assertFalse($decision->requestsHandoff());
        $this->assertSame(
            'Registramos tu pedido de turno para el lunes 20 de julio a las 11:00 hs. Un asesor lo va a confirmar a la brevedad.',
            $decision->reply,
        );
        $this->assertCount(2, $this->history);
        $first = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertContains(AiProvider::HANDOFF_TOOL_NAME, array_column($first['tools'], 'name'));
        $this->assertStringContainsString(AiReplyService::HANDOFF_RULE, $first['system'][0]['text']);
    }

    /**
     * Las reglas comunes que se editaron en Langfuse llegan al modelo, y cada
     * generación queda vinculada a la versión del prompt del tenant.
     */
    public function test_rules_from_langfuse_reach_the_model_and_generations_link_the_tenant_prompt(): void
    {
        config(['langfuse.enabled' => true, 'langfuse.public_key' => 'pk-lf-test', 'langfuse.secret_key' => 'sk-lf-test', 'langfuse.environment' => 'testing']);
        Http::fake(fn (Request $request) => match (true) {
            str_contains($request->url(), 'api.anthropic.com') => Http::response(json_decode((string) $this->anthropicMessage([['type' => 'text', 'text' => 'Hola, ¿en qué te ayudo?']])->getBody(), true)),
            $request->method() === 'POST' => Http::response(['name' => $request['name'], 'prompt' => $request['prompt'], 'version' => 1], 201),
            str_contains($request->url(), rawurlencode(BotPrompt::HandoffRule->value)) => Http::response(['name' => BotPrompt::HandoffRule->value, 'prompt' => 'REGLA DE DERIVACIÓN EDITADA', 'version' => 5]),
            default => Http::response(['message' => 'Prompt not found'], 404),
        });
        $this->artisan('langfuse:sync-prompts')->assertSuccessful();

        $exporter = $this->useInMemoryTracer();
        [$tenant, $owner] = $this->makeTenantWithOwner();
        $conversation = $this->makeConversation($tenant, $owner, $owner->id);
        Message::create([
            'tenant_id' => $tenant->id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::CONTACT,
            'direction' => MessageDirection::INBOUND,
            'message_type' => MessageType::Text,
            'content' => 'Hola',
        ]);
        $aiConfig = AiConfig::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'provider' => AiProviderEnum::CLAUDE,
            'model' => 'claude-test',
            'enabled' => true,
            'system_prompt' => 'Sos el asistente de {{tenant_name}}.',
        ]);
        $aiConfig->forceFill(['langfuse_prompt_version' => 7])->save();
        $aiConfig->setEncryptedApiKey('sk-test');

        // Sin herramientas de agenda ni de venta, decide() es una sola llamada a la API.
        $this->withinTrace(fn () => app(AiReplyService::class)->decide($conversation, $aiConfig));

        $system = Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.anthropic.com'))->sole()[0]['system'][0]['text'];
        $this->assertStringContainsString('REGLA DE DERIVACIÓN EDITADA', $system);
        $this->assertStringNotContainsString(AiReplyService::HANDOFF_RULE, $system);
        $this->assertStringEndsWith(AiReplyService::HISTORY_OVERRIDE_RULE, $system);

        $spans = collect($exporter->getSpans())->keyBy(fn (SpanDataInterface $span) => $span->getName());
        $generation = $spans[LangfuseNames::GENERATE_REPLY]->getAttributes();
        $this->assertSame("whatsapp-bot/testing/tenant-{$tenant->id}", $generation->get('langfuse.observation.prompt.name'));
        $this->assertSame(7, $generation->get('langfuse.observation.prompt.version'));
        $this->assertSame(
            ['whatsapp-bot/handoff-rule' => 5, 'whatsapp-bot/location-rule' => 1, 'whatsapp-bot/history-override-rule' => 1],
            json_decode($spans['test-root']->getAttributes()->get('langfuse.observation.metadata.rule_prompt_versions'), true),
        );
    }

    public function test_anthropic_handoff_in_first_round_ends_the_loop(): void
    {
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => AiProvider::HANDOFF_TOOL_NAME, 'input' => $this->handoffInput()]], 'tool_use'),
        ]);
        $toolset = $this->fakeToolset();

        $decision = (new AnthropicProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'Quiero hablar con alguien']], 'system', 'claude-test', $toolset);

        $this->assertTrue($decision->requestsHandoff());
        $this->assertSame('Te paso con el equipo.', $decision->reply);
        $this->assertSame([], $toolset->calls);
        $this->assertCount(1, $this->history);
    }

    public function test_anthropic_handoff_after_a_tool_keeps_the_tool_result(): void
    {
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'consultar', 'input' => []]], 'tool_use'),
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_2', 'name' => AiProvider::HANDOFF_TOOL_NAME, 'input' => $this->handoffInput()]], 'tool_use'),
        ]);
        $toolset = $this->fakeToolset();

        $decision = (new AnthropicProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'claude-test', $toolset);

        $this->assertTrue($decision->requestsHandoff());
        $this->assertSame([['consultar', []]], $toolset->calls);
    }

    /** Las herramientas pueden tener efectos (agendar, cobrar): con derivación en la misma ronda no se ejecutan. */
    public function test_anthropic_handoff_wins_over_other_tools_in_the_same_round(): void
    {
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([
                ['type' => 'text', 'text' => 'Te agendo y te paso con alguien.'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'agendar', 'input' => ['inicio' => '2026-07-20 11:00']],
                ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => AiProvider::HANDOFF_TOOL_NAME, 'input' => $this->handoffInput()],
            ], 'tool_use'),
        ]);
        $toolset = $this->fakeToolset();

        $decision = (new AnthropicProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'El lunes 11']], 'system', 'claude-test', $toolset);

        $this->assertTrue($decision->requestsHandoff());
        $this->assertSame([], $toolset->calls);
    }

    public function test_anthropic_does_not_offer_handoff_when_disabled(): void
    {
        $this->mockAi(AnthropicProvider::class, [$this->anthropicMessage([['type' => 'text', 'text' => 'Hola']])]);

        $decision = (new AnthropicProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'Hola']], 'system', 'claude-test', $this->fakeToolset(), offerHandoff: false);

        $this->assertSame('Hola', $decision->reply);
        $tools = json_decode((string) $this->history[0]['request']->getBody(), true)['tools'];
        $this->assertNotContains(AiProvider::HANDOFF_TOOL_NAME, array_column($tools, 'name'));
    }

    public function test_openai_handoff_wins_over_other_tools_in_the_same_round(): void
    {
        $this->mockAi(OpenAiProvider::class, [
            $this->openAiCompletion(null, [
                ['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'agendar', 'arguments' => '{"inicio":"2026-07-20 11:00"}']],
                ['id' => 'call_2', 'type' => 'function', 'function' => ['name' => AiProvider::HANDOFF_TOOL_NAME, 'arguments' => json_encode($this->handoffInput())]],
            ]),
        ]);
        $toolset = $this->fakeToolset();

        $decision = (new OpenAiProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'El lunes 11']], 'system', 'gpt-test', $toolset);

        $this->assertTrue($decision->requestsHandoff());
        $this->assertSame('Te paso con el equipo.', $decision->reply);
        $this->assertSame([], $toolset->calls);
        $tools = json_decode((string) $this->history[0]['request']->getBody(), true)['tools'];
        $this->assertContains(AiProvider::HANDOFF_TOOL_NAME, array_column(array_column($tools, 'function'), 'name'));
    }

    public function test_openai_reply_after_a_tool_is_returned_as_text(): void
    {
        $this->mockAi(OpenAiProvider::class, [
            $this->openAiCompletion(null, [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'consultar', 'arguments' => '{}']]]),
            $this->openAiCompletion('Tengo martes 9:00.'),
        ]);
        $toolset = $this->fakeToolset();

        $decision = (new OpenAiProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'gpt-test', $toolset, offerHandoff: false);

        $this->assertFalse($decision->requestsHandoff());
        $this->assertSame('Tengo martes 9:00.', $decision->reply);
        $tools = json_decode((string) $this->history[0]['request']->getBody(), true)['tools'];
        $this->assertNotContains(AiProvider::HANDOFF_TOOL_NAME, array_column(array_column($tools, 'function'), 'name'));
    }

    /** El catálogo ya salió con el texto del modelo: no hay otra vuelta ni texto aparte. */
    public function test_anthropic_ends_the_loop_when_a_tool_delivers_the_reply(): void
    {
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'consultar', 'input' => []]], 'tool_use'),
        ]);
        $toolset = $this->fakeToolset();
        $toolset->delivers = true;

        $decision = (new AnthropicProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'Catálogo']], 'system', 'claude-test', $toolset);

        $this->assertSame('Te mandé el catálogo.', $decision->deliveredReply);
        $this->assertNull($decision->reply);
        $this->assertCount(1, $this->history);
    }

    public function test_openai_ends_the_loop_when_a_tool_delivers_the_reply(): void
    {
        $this->mockAi(OpenAiProvider::class, [
            $this->openAiCompletion(null, [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'consultar', 'arguments' => '{}']]]),
        ]);
        $toolset = $this->fakeToolset();
        $toolset->delivers = true;

        $decision = (new OpenAiProvider('sk-test'))->decideWithTools([['role' => 'user', 'content' => 'Catálogo']], 'system', 'gpt-test', $toolset);

        $this->assertSame('Te mandé el catálogo.', $decision->deliveredReply);
        $this->assertNull($decision->reply);
        $this->assertCount(1, $this->history);
    }

    /** @return array<string, string> */
    private function handoffInput(): array
    {
        return ['reason' => 'customer_requested_human', 'summary' => 'Pide hablar con alguien.', 'customer_locale' => 'es', 'customer_message' => 'Te paso con el equipo.'];
    }

    public function test_anthropic_tool_loop_traces_each_round_and_tool(): void
    {
        $exporter = $this->useInMemoryTracer();
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'consultar', 'input' => ['desde' => '2026-07-21']]], 'tool_use'),
            $this->anthropicMessage([['type' => 'text', 'text' => 'Tengo lunes 11:00.']]),
        ]);

        $this->withinTrace(fn () => (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'claude-test', $this->fakeToolset()));

        $this->assertToolLoopSpans($exporter);
    }

    public function test_openai_tool_loop_traces_each_round_and_tool(): void
    {
        $exporter = $this->useInMemoryTracer();
        $this->mockAi(OpenAiProvider::class, [
            $this->openAiCompletion(null, [['id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'consultar', 'arguments' => '{"desde":"2026-07-21"}']]]),
            $this->openAiCompletion('Tengo martes 9:00.'),
        ]);

        $this->withinTrace(fn () => (new OpenAiProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'gpt-test', $this->fakeToolset()));

        $this->assertToolLoopSpans($exporter);
    }

    public function test_failed_model_call_marks_generation_as_error(): void
    {
        $exporter = $this->useInMemoryTracer();
        $this->mockAi(AnthropicProvider::class, [
            new Response(500, ['Content-Type' => 'application/json'], json_encode(['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Internal error']])),
        ]);

        $reply = $this->withinTrace(fn () => (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Hola']], 'system', 'claude-test', $this->fakeToolset()));

        $this->assertNull($reply);
        $generation = collect($exporter->getSpans())->first(fn (SpanDataInterface $span) => $span->getName() === LangfuseNames::GENERATE_REPLY);
        $this->assertNotNull($generation);
        $this->assertSame('ERROR', $generation->getAttributes()->get('langfuse.observation.level'));
    }

    /**
     * Claude 5+ devuelve el thinking vacío salvo que se pida resumido: sin
     * eso no se ve en Langfuse por qué el modelo decidió algo. En Claude 4.x
     * no se pide, porque encendería thinking.
     */
    public function test_claude_5_asks_for_summarized_thinking_and_traces_it(): void
    {
        $exporter = $this->useInMemoryTracer();
        $this->mockAi(AnthropicProvider::class, [
            $this->anthropicMessage([
                ['type' => 'thinking', 'thinking' => 'Pide un turno: consulto la agenda.', 'signature' => 'sig_1'],
                ['type' => 'text', 'text' => 'Tengo lunes 11:00.'],
            ]),
            $this->anthropicMessage([['type' => 'text', 'text' => 'Hola']]),
        ]);

        $this->withinTrace(fn () => (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Quiero un turno']], 'system', 'claude-sonnet-5-5', $this->fakeToolset()));
        (new AnthropicProvider('sk-test'))->generate([['role' => 'user', 'content' => 'Hola']], 'system', 'claude-test', $this->fakeToolset());

        $this->assertSame(['type' => 'adaptive', 'display' => 'summarized'], json_decode((string) $this->history[0]['request']->getBody(), true)['thinking']);
        $this->assertArrayNotHasKey('thinking', json_decode((string) $this->history[1]['request']->getBody(), true));
        $generation = collect($exporter->getSpans())->first(fn (SpanDataInterface $span) => $span->getName() === LangfuseNames::GENERATE_REPLY);
        $this->assertSame(
            ['role' => 'assistant', 'content' => 'Tengo lunes 11:00.', 'thinking' => [['type' => 'thinking', 'content' => 'Pide un turno: consulto la agenda.']]],
            json_decode($generation->getAttributes()->get('langfuse.observation.output'), true),
        );
    }

    private function useInMemoryTracer(): InMemoryExporter
    {
        $exporter = new InMemoryExporter(new ArrayObject);
        $this->app->instance(LangfuseTracer::class, LangfuseTracer::withExporter($exporter, [
            'environment' => 'testing', 'release' => null, 'timeout' => 3, 'max_string_chars' => 50000,
        ]));

        return $exporter;
    }

    /** Corre $call dentro de un trace raíz y exporta lo grabado. */
    private function withinTrace(\Closure $call): mixed
    {
        $tracer = app(LangfuseTracer::class);
        $root = $tracer->startTrace('test-root', ObservationType::Agent, new TraceContext);
        $result = $tracer->within($root, $call);
        $root->end();
        $tracer->flush();

        return $result;
    }

    /**
     * Dos rondas `generate-reply` y la herramienta, todas colgadas del raíz.
     * La segunda ronda se ve como conversación: el pedido de herramienta del
     * asistente y su resultado, unidos por el id de la llamada.
     */
    private function assertToolLoopSpans(InMemoryExporter $exporter): void
    {
        $spans = collect($exporter->getSpans());
        $rootId = $spans->first(fn (SpanDataInterface $span) => $span->getName() === 'test-root')->getContext()->getSpanId();
        $generations = $spans->filter(fn (SpanDataInterface $span) => $span->getName() === LangfuseNames::GENERATE_REPLY)
            ->sortBy(fn (SpanDataInterface $span) => $span->getAttributes()->get('langfuse.observation.metadata.round'))->values();
        $tool = $spans->first(fn (SpanDataInterface $span) => $span->getName() === 'consultar');

        $this->assertSame(['0', '1'], $generations->map(fn (SpanDataInterface $span) => $span->getAttributes()->get('langfuse.observation.metadata.round'))->all());
        $this->assertNotNull($tool);
        $this->assertSame('tool', $tool->getAttributes()->get('langfuse.observation.type'));
        $this->assertSame('{"desde":"2026-07-21"}', $tool->getAttributes()->get('langfuse.observation.input'));
        $this->assertSame('"resultado de consultar"', $tool->getAttributes()->get('langfuse.observation.output'));
        $spans->reject(fn (SpanDataInterface $span) => $span->getName() === 'test-root')
            ->each(fn (SpanDataInterface $span) => $this->assertSame($rootId, $span->getParentSpanId()));

        $firstCall = json_decode($generations[0]->getAttributes()->get('langfuse.observation.output'), true)['tool_calls'][0];
        $this->assertSame(['name' => 'consultar', 'arguments' => '{"desde":"2026-07-21"}'], $firstCall['function']);
        $secondInput = json_decode($generations[1]->getAttributes()->get('langfuse.observation.input'), true)['messages'];
        $this->assertSame(['system', 'user', 'assistant', 'tool'], array_column($secondInput, 'role'));
        $this->assertSame(['role' => 'tool', 'tool_call_id' => $firstCall['id'], 'content' => 'resultado de consultar'], $secondInput[3]);
        $this->assertSame('assistant', json_decode($generations[1]->getAttributes()->get('langfuse.observation.output'), true)['role']);
    }

    /**
     * @param  class-string<AnthropicProvider|OpenAiProvider>  $provider
     * @param  list<Response>  $responses
     */
    private function mockAi(string $provider, array $responses): void
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($this->history));
        $provider::$testHttpClient = new GuzzleClient(['handler' => $stack]);
    }

    /**
     * @param  list<array<string, mixed>>  $content
     */
    private function anthropicMessage(array $content, string $stopReason = 'end_turn'): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'msg_'.uniqid(),
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-test',
            'content' => $content,
            'stop_reason' => $stopReason,
            'stop_sequence' => null,
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]));
    }

    /**
     * @param  list<array<string, mixed>>  $toolCalls
     */
    private function openAiCompletion(?string $content, array $toolCalls = []): Response
    {
        $message = ['role' => 'assistant', 'content' => $content];
        if ($toolCalls !== []) {
            $message['tool_calls'] = $toolCalls;
        }

        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => 'chatcmpl-'.uniqid(),
            'object' => 'chat.completion',
            'created' => 1,
            'model' => 'gpt-test',
            'choices' => [[
                'index' => 0,
                'message' => $message,
                'finish_reason' => $toolCalls === [] ? 'stop' : 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]));
    }

    private function fakeToolset(?\Closure $onCall = null): AiToolset
    {
        return new class($onCall) implements AiToolset
        {
            /** @var list<array{0: string, 1: array<string, mixed>}> */
            public array $calls = [];

            /** Simula una herramienta que manda la respuesta (p. ej. el catálogo). */
            public bool $delivers = false;

            public function __construct(private ?\Closure $onCall) {}

            public function definitions(): array
            {
                return [
                    new AiTool('consultar', 'Consulta horarios', ['type' => 'object', 'properties' => ['desde' => ['type' => 'string']]]),
                    new AiTool('agendar', 'Agenda', ['type' => 'object', 'properties' => ['inicio' => ['type' => 'string']]]),
                ];
            }

            public function call(string $name, array $input): string
            {
                $this->calls[] = [$name, $input];
                if ($this->onCall !== null) {
                    ($this->onCall)();
                }

                return "resultado de {$name}";
            }

            public function promptSection(): string
            {
                return '';
            }

            public function fallbackMessage(): ?string
            {
                return null;
            }

            public function deliveredReply(): ?string
            {
                return $this->delivers && $this->calls !== [] ? 'Te mandé el catálogo.' : null;
            }
        };
    }
}

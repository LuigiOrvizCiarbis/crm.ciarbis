<?php

namespace Tests\Feature;

use App\Services\Ai\Providers\OpenAiProvider;
use App\Services\Ai\StructuredOutputSpec;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tests\TestCase;

/** OpenAiProvider::extract() pide json_schema strict y devuelve el objeto con el uso real. */
class OpenAiStructuredExtractTest extends TestCase
{
    private const SCHEMA = [
        'type' => 'object',
        'additionalProperties' => false,
        'required' => ['decision'],
        'properties' => ['decision' => ['type' => 'string', 'enum' => ['move', 'stay']]],
    ];

    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    protected function tearDown(): void
    {
        OpenAiProvider::$testHttpClient = null;
        parent::tearDown();
    }

    public function test_requests_a_strict_json_schema_and_returns_the_parsed_object(): void
    {
        $this->respondWith(200, $this->completion('{"decision":"move"}'));

        $result = (new OpenAiProvider('sk-test'))->extract('conversación', [], self::SCHEMA, 'sos un analista', 'gpt-5-mini', StructuredOutputSpec::leadQualification());

        $this->assertTrue($result->ok);
        $this->assertSame(['decision' => 'move'], $result->data);
        $this->assertSame(900, $result->inputTokens);
        $this->assertSame(40, $result->outputTokens);

        $body = json_decode((string) $this->history[0]['request']->getBody(), true);
        $this->assertSame('json_schema', $body['response_format']['type']);
        $this->assertTrue($body['response_format']['json_schema']['strict']);
        $this->assertSame('registrar_calificacion', $body['response_format']['json_schema']['name']);
        $this->assertSame(self::SCHEMA, $body['response_format']['json_schema']['schema']);
        // El razonamiento oculto cuenta contra el tope: con effort medium se agotaba antes del JSON.
        $this->assertSame('low', $body['reasoning_effort']);
        $this->assertSame(2048, $body['max_completion_tokens']);
        $this->assertArrayNotHasKey('max_tokens', $body);
    }

    public function test_unreadable_output_and_auth_errors_are_explicit_failures(): void
    {
        $this->respondWith(200, $this->completion('no es json'));
        $invalid = (new OpenAiProvider('sk-test'))->extract('x', [], self::SCHEMA, 's', 'gpt-5-mini', StructuredOutputSpec::leadQualification());
        $this->assertSame('invalid_output', $invalid->errorCode);

        $this->respondWith(401, ['error' => ['message' => 'Incorrect API key provided', 'type' => 'invalid_request_error', 'code' => 'invalid_api_key']]);
        $unauthorized = (new OpenAiProvider('sk-bad'))->extract('x', [], self::SCHEMA, 's', 'gpt-5-mini', StructuredOutputSpec::leadQualification());
        $this->assertFalse($unauthorized->ok);
        $this->assertSame('invalid_key', $unauthorized->errorCode);
    }

    /** @param  array<string, mixed>  $body */
    private function respondWith(int $status, array $body): void
    {
        $stack = HandlerStack::create(new MockHandler([
            new Response($status, ['Content-Type' => 'application/json'], json_encode($body)),
        ]));
        $stack->push(Middleware::history($this->history));
        OpenAiProvider::$testHttpClient = new Client(['handler' => $stack]);
    }

    /** @return array<string, mixed> */
    private function completion(string $content): array
    {
        return [
            'id' => 'chatcmpl-1',
            'object' => 'chat.completion',
            'created' => 1,
            'model' => 'gpt-5-mini',
            'choices' => [[
                'index' => 0,
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 900, 'completion_tokens' => 40, 'total_tokens' => 940],
        ];
    }
}

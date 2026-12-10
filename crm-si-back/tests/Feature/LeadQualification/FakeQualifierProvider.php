<?php

namespace Tests\Feature\LeadQualification;

use App\Services\Ai\AiExtractionResult;
use App\Services\Ai\AiProvider;
use App\Services\Ai\AiReplyDecision;
use App\Services\Ai\AiToolset;
use App\Services\Ai\AiVerificationResult;
use App\Services\Ai\StructuredOutputSpec;

/** Proveedor de IA que contesta las decisiones que el test le encola, en orden. */
class FakeQualifierProvider implements AiProvider
{
    /** @var list<array<string, mixed>|AiExtractionResult> */
    private array $responses = [];

    /** @var list<array{text: string, schema: array<string, mixed>, spec: ?StructuredOutputSpec}> */
    public array $calls = [];

    /** @param  array<string, mixed>|AiExtractionResult  $response */
    public function willReturn(array|AiExtractionResult $response): self
    {
        $this->responses[] = $response;

        return $this;
    }

    public function extract(string $text, array $images, array $schema, string $systemPrompt, string $model, ?StructuredOutputSpec $spec = null): AiExtractionResult
    {
        $this->calls[] = ['text' => $text, 'schema' => $schema, 'spec' => $spec];
        $response = array_shift($this->responses) ?? ['decision' => 'stay', 'stage_id' => 0, 'reason' => 'sin cambios', 'evidence' => '', 'evidence_source' => 'none', 'fact_id' => '', 'confidence' => 'low'];

        return $response instanceof AiExtractionResult ? $response : AiExtractionResult::ok($response, 1200, 80);
    }

    public function generate(array $messages, string $systemPrompt, string $model, ?AiToolset $toolset = null): ?string
    {
        return null;
    }

    public function decide(array $messages, string $systemPrompt, string $model, bool $offerHandoff = true): AiReplyDecision
    {
        return AiReplyDecision::reply(null);
    }

    public function decideWithTools(array $messages, string $systemPrompt, string $model, AiToolset $toolset, bool $offerHandoff = true): AiReplyDecision
    {
        return AiReplyDecision::reply(null);
    }

    public function translate(string $content, string $systemPrompt, string $model): ?string
    {
        return null;
    }

    /** Lo que devuelve summarize(): los borradores de contexto y criterio. */
    public ?string $summary = null;

    /** @var list<array{content: string, system: string}> */
    public array $summarized = [];

    public function summarize(string $content, string $systemPrompt, string $model, int $maxTokens): ?string
    {
        $this->summarized[] = ['content' => $content, 'system' => $systemPrompt];

        return $this->summary;
    }

    public function listModels(): array
    {
        return [];
    }

    public function verify(string $systemPrompt, string $model): AiVerificationResult
    {
        return AiVerificationResult::ok();
    }
}

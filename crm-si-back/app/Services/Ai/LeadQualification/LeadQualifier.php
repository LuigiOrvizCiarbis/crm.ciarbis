<?php

namespace App\Services\Ai\LeadQualification;

use App\Services\Ai\AiProvider;
use App\Services\Ai\BotPrompt;
use App\Services\Ai\StructuredOutputSpec;
use App\Services\Observability\Langfuse\LangfusePrompts;
use App\Services\Observability\Langfuse\LangfuseTracer;

/**
 * El núcleo del agente: input → modelo → decisión validada. No toca la base,
 * así el mismo código corre en producción y en el examen de referencia.
 */
class LeadQualifier
{
    private const MAX_REASON_CHARS = 600;

    private const MAX_EVIDENCE_CHARS = 400;

    public function __construct(
        private LeadQualifierPrompt $prompt,
        private LangfusePrompts $prompts,
        private LangfuseTracer $tracer,
    ) {}

    public function decide(QualificationInput $input, AiProvider $provider, string $model): QualificationDecision
    {
        $system = $this->prompts->resolve(BotPrompt::LeadQualifierSystemPrompt);
        if ($system->version !== null) {
            $this->tracer->current()->linkPrompt($system->name, $system->version);
        }

        $result = $provider->extract(
            $this->prompt->userContent($input),
            [],
            $this->prompt->schema($input),
            $system->text,
            $model,
            StructuredOutputSpec::leadQualification(),
        );

        if (! $result->ok) {
            return QualificationDecision::failed((string) $result->errorCode, $result->errorMessage, $result->inputTokens, $result->outputTokens);
        }

        return $this->validate($result->data, $input, $result->inputTokens, $result->outputTokens);
    }

    /** @param  array<string, mixed>  $data */
    private function validate(array $data, QualificationInput $input, ?int $inputTokens, ?int $outputTokens): QualificationDecision
    {
        $decision = $data['decision'] ?? null;
        $confidence = $data['confidence'] ?? null;
        $stageId = filter_var($data['stage_id'] ?? null, FILTER_VALIDATE_INT);
        $source = $data['evidence_source'] ?? 'none';
        $reason = trim((string) ($data['reason'] ?? ''));

        $valid = in_array($decision, ['move', 'stay'], true)
            && in_array($confidence, [QualificationDecision::CONFIDENCE_LOW, QualificationDecision::CONFIDENCE_MEDIUM, QualificationDecision::CONFIDENCE_HIGH], true)
            && in_array($source, [QualificationDecision::SOURCE_CONTACT, QualificationDecision::SOURCE_SELLER, QualificationDecision::SOURCE_FACT, 'none'], true)
            && $reason !== ''
            && ($decision === 'stay' || ($stageId !== false && $input->stage($stageId) !== null));

        if (! $valid) {
            return QualificationDecision::failed('invalid_output', 'El modelo devolvió una etapa o un formato inválido.', $inputTokens, $outputTokens);
        }

        $move = $decision === 'move' && $stageId !== $input->currentStageId;
        $evidence = trim((string) ($data['evidence'] ?? ''));
        $factId = trim((string) ($data['fact_id'] ?? ''));

        return QualificationDecision::decided(
            move: $move,
            stageId: $move ? $stageId : $input->currentStageId,
            reason: mb_substr($reason, 0, self::MAX_REASON_CHARS),
            evidence: $evidence === '' ? null : mb_substr($evidence, 0, self::MAX_EVIDENCE_CHARS),
            evidenceSource: $source === 'none' ? null : $source,
            factId: $factId === '' ? null : $factId,
            confidence: $confidence,
            inputTokens: $inputTokens,
            outputTokens: $outputTokens,
        );
    }
}

<?php

namespace App\Services\Ai\LeadQualification;

/** Lo que respondió el modelo (ya validado), o por qué no hubo respuesta. */
final readonly class QualificationDecision
{
    public const CONFIDENCE_LOW = 'low';

    public const CONFIDENCE_MEDIUM = 'medium';

    public const CONFIDENCE_HIGH = 'high';

    public const SOURCE_CONTACT = 'contact';

    public const SOURCE_SELLER = 'seller';

    public const SOURCE_FACT = 'fact';

    private function __construct(
        public bool $ok,
        public bool $move,
        public ?int $stageId,
        public ?string $reason,
        public ?string $evidence,
        public ?string $evidenceSource,
        public ?string $factId,
        public ?string $confidence,
        public ?string $errorCode,
        public ?string $errorMessage,
        public ?int $inputTokens,
        public ?int $outputTokens,
    ) {}

    public static function decided(
        bool $move,
        int $stageId,
        string $reason,
        ?string $evidence,
        ?string $evidenceSource,
        ?string $factId,
        string $confidence,
        ?int $inputTokens = null,
        ?int $outputTokens = null,
    ): self {
        return new self(true, $move, $stageId, $reason, $evidence, $evidenceSource, $factId, $confidence, null, null, $inputTokens, $outputTokens);
    }

    public static function failed(string $errorCode, ?string $errorMessage = null, ?int $inputTokens = null, ?int $outputTokens = null): self
    {
        return new self(false, false, null, null, null, null, null, null, $errorCode, $errorMessage, $inputTokens, $outputTokens);
    }

    public function isHighConfidence(): bool
    {
        return $this->confidence === self::CONFIDENCE_HIGH;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            'ok' => $this->ok,
            'move' => $this->move,
            'stage_id' => $this->stageId,
            'reason' => $this->reason,
            'evidence' => $this->evidence,
            'evidence_source' => $this->evidenceSource,
            'fact_id' => $this->factId,
            'confidence' => $this->confidence,
            'error_code' => $this->errorCode,
        ], fn ($value) => $value !== null);
    }
}

<?php

namespace App\Services\Ai\LeadQualification;

use App\Models\LeadQualification;

final readonly class PolicyResult
{
    private function __construct(
        public string $outcome,
        public ?string $suggestReason,
    ) {}

    public static function of(string $outcome, ?string $suggestReason = null): self
    {
        return new self($outcome, $suggestReason);
    }

    public function moves(): bool
    {
        return $this->outcome === LeadQualification::OUTCOME_MOVED;
    }

    public function suggests(): bool
    {
        return $this->outcome === LeadQualification::OUTCOME_SUGGESTED;
    }
}

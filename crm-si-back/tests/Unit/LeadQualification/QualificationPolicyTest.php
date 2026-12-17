<?php

namespace Tests\Unit\LeadQualification;

use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Services\Ai\LeadQualification\Golden\GoldenGrade;
use App\Services\Ai\LeadQualification\PolicyContext;
use App\Services\Ai\LeadQualification\QualificationDecision;
use App\Services\Ai\LeadQualification\QualificationPolicy;
use App\Services\Ai\LeadQualification\QualificationStage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QualificationPolicyTest extends TestCase
{
    private const LEAD = 1;

    private const INTERESTED = 2;

    private const MEETING = 3;

    private const RESERVED = 4;

    private const NO_CRITERIA = 5;

    private const LOST = 6;

    /** @return array<string, array{0: int, 1: int, 2: string, 3: array<string, mixed>, 4: string, 5: ?string}> */
    public static function cases(): array
    {
        return [
            'adelante con evidencia → mueve' => [self::LEAD, self::INTERESTED, 'medium', [], LeadQualification::OUTCOME_MOVED, null],
            'quedarse → sin cambios' => [self::LEAD, self::LEAD, 'high', [], LeadQualification::OUTCOME_UNCHANGED, null],
            'confianza baja → no sugiere' => [self::LEAD, self::INTERESTED, 'low', [], LeadQualification::OUTCOME_LOW_CONFIDENCE, null],
            'destino bloqueado' => [self::MEETING, self::RESERVED, 'high', [], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_LOCKED],
            'origen bloqueado' => [self::RESERVED, self::MEETING, 'high', [], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_LOCKED],
            'destino sin criterio' => [self::LEAD, self::NO_CRITERIA, 'high', [], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_NO_CRITERIA],
            'análisis inicial' => [self::LEAD, self::INTERESTED, 'high', ['forceSuggest' => true], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_BACKFILL],
            'modo sugerir' => [self::LEAD, self::INTERESTED, 'high', ['mode' => Pipeline::QUALIFIER_SUGGEST], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_MODE_SUGGEST],
            'la movió una persona' => [self::LEAD, self::INTERESTED, 'high', ['stageSetBy' => Opportunity::STAGE_SET_BY_USER], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_HUMAN_OWNED],
            'aceptada antes no frena' => [self::LEAD, self::INTERESTED, 'high', ['stageSetBy' => Opportunity::STAGE_SET_BY_AI_ACCEPTED], LeadQualification::OUTCOME_MOVED, null],
            'dos en el embudo' => [self::LEAD, self::INTERESTED, 'high', ['multiple' => true], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_MULTIPLE_OPPORTUNITIES],
            'cita no verificada' => [self::LEAD, self::INTERESTED, 'high', ['verified' => false], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_UNVERIFIED_EVIDENCE],
            'atrás con media' => [self::MEETING, self::INTERESTED, 'medium', [], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_NEEDS_HIGH_CONFIDENCE],
            'atrás con alta' => [self::MEETING, self::INTERESTED, 'high', [], LeadQualification::OUTCOME_MOVED, null],
            'reactivar con media' => [self::LOST, self::INTERESTED, 'medium', [], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_NEEDS_HIGH_CONFIDENCE],
            'reactivar con alta' => [self::LOST, self::INTERESTED, 'high', [], LeadQualification::OUTCOME_MOVED, null],
            'deshacer lo propio reciente con media' => [self::INTERESTED, self::MEETING, 'medium', ['lastAiMoveHoursAgo' => 2], LeadQualification::OUTCOME_SUGGESTED, QualificationPolicy::REASON_RECENT_AI_MOVE],
            'movimiento propio viejo' => [self::INTERESTED, self::MEETING, 'medium', ['lastAiMoveHoursAgo' => 30], LeadQualification::OUTCOME_MOVED, null],
        ];
    }

    /** @param  array<string, mixed>  $context */
    #[DataProvider('cases')]
    public function test_resolves_each_rule(int $from, int $to, string $confidence, array $context, string $outcome, ?string $reason): void
    {
        $stages = $this->stages();
        $decision = QualificationDecision::decided($from !== $to, $to, 'motivo', 'cita', QualificationDecision::SOURCE_CONTACT, null, $confidence);

        $result = (new QualificationPolicy)->resolve($decision, $stages[$to], new PolicyContext(
            mode: $context['mode'] ?? Pipeline::QUALIFIER_AUTO,
            currentStage: $stages[$from],
            stageSetBy: $context['stageSetBy'] ?? null,
            lastAiMoveAt: isset($context['lastAiMoveHoursAgo']) ? now()->subHours($context['lastAiMoveHoursAgo']) : null,
            multipleInPipeline: $context['multiple'] ?? false,
            forceSuggest: $context['forceSuggest'] ?? false,
            evidenceVerified: $context['verified'] ?? true,
        ));

        $this->assertSame([$outcome, $reason], [$result->outcome, $result->suggestReason]);
    }

    public function test_golden_grade_flags_only_wrong_automatic_moves_as_grave(): void
    {
        $stages = $this->stages();
        $context = new PolicyContext(Pipeline::QUALIFIER_AUTO, $stages[self::LEAD], null, null, false, false, true);
        $policy = new QualificationPolicy;
        $toMeeting = QualificationDecision::decided(true, self::MEETING, 'motivo', 'cita', QualificationDecision::SOURCE_CONTACT, null, 'high');

        $wrongAndAutomatic = GoldenGrade::of($toMeeting, $policy->resolve($toMeeting, $stages[self::MEETING], $context), self::INTERESTED);
        $this->assertFalse($wrongAndAutomatic->correct);
        $this->assertTrue($wrongAndAutomatic->grave);

        $right = GoldenGrade::of($toMeeting, $policy->resolve($toMeeting, $stages[self::MEETING], $context), self::MEETING);
        $this->assertTrue($right->correct);
        $this->assertFalse($right->grave);

        $stay = QualificationDecision::decided(false, self::LEAD, 'motivo', null, null, null, 'high');
        $this->assertTrue(GoldenGrade::of($stay, $policy->resolve($stay, $stages[self::LEAD], $context), null)->correct);
    }

    /** @return array<int, QualificationStage> */
    private function stages(): array
    {
        return [
            self::LEAD => new QualificationStage(self::LEAD, 1, 'Lead', 'Contacto nuevo.', false, null),
            self::INTERESTED => new QualificationStage(self::INTERESTED, 2, 'Interesado', 'Preguntó precio.', false, null),
            self::MEETING => new QualificationStage(self::MEETING, 3, 'Reunión', 'Agendó.', false, null),
            self::RESERVED => new QualificationStage(self::RESERVED, 4, 'Reserva', 'Pagó seña.', true, null),
            self::NO_CRITERIA => new QualificationStage(self::NO_CRITERIA, 5, 'Partner', null, false, null),
            self::LOST => new QualificationStage(self::LOST, 6, 'Perdido', 'No le interesa.', false, 'lost'),
        ];
    }
}

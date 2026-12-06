<?php

namespace Tests\Unit\LeadQualification;

use App\Services\Ai\LeadQualification\EvidenceVerifier;
use App\Services\Ai\LeadQualification\Golden\TranscriptAnonymizer;
use App\Services\Ai\LeadQualification\QualificationDecision;
use App\Services\Ai\LeadQualification\QualificationInput;
use App\Services\Ai\LeadQualification\QualificationStage;
use App\Services\Ai\LeadQualification\TranscriptLine;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EvidenceVerifierTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string, 2: ?string, 3: bool}> */
    public static function quotes(): array
    {
        return [
            'cita exacta del cliente' => ['contact', 'Dale, el martes a las 10 me queda bien', null, true],
            'sin tildes ni puntuación' => ['contact', 'dale el martes a las 10', null, true],
            'atribuida al vendedor pero la dijo el cliente' => ['seller', 'el martes a las 10', null, false],
            'solo la dijo el bot' => ['contact', 'te agendé la reunión', null, false],
            'inventada' => ['contact', 'quiero comprar ya mismo', null, false],
            'demasiado corta' => ['contact', 'ok', null, false],
            'hecho existente' => ['fact', '', 'F1', true],
            'hecho inexistente' => ['fact', '', 'F9', false],
            'sin fuente' => ['none', 'dale', null, false],
        ];
    }

    #[DataProvider('quotes')]
    public function test_only_accepts_quotes_the_claimed_author_really_wrote(string $source, string $evidence, ?string $factId, bool $expected): void
    {
        $decision = QualificationDecision::decided(true, 2, 'motivo', $evidence, $source === 'none' ? null : $source, $factId, 'high');

        $this->assertSame($expected, (new EvidenceVerifier)->verify($decision, $this->input()));
    }

    public function test_anonymizer_removes_names_phones_emails_and_documents(): void
    {
        $line = new TranscriptLine(CarbonImmutable::now(), 'WhatsApp', TranscriptLine::AUTHOR_CONTACT, 'Soy Juana Pérez, mi cel es +54 9 11 5555-1234, mail juana@mail.com y DNI 30.123.456');
        $input = new QualificationInput([$line], [], [], 1, 'Ventas', null, 'Consulta Juana', null);

        $anonymized = (new TranscriptAnonymizer)->anonymize($input, 'Juana Pérez');

        $this->assertSame('Soy [cliente] [cliente], mi cel es [teléfono], mail [email] y DNI [documento]', $anonymized->lines[0]->text);
        $this->assertSame('Consulta [cliente]', $anonymized->opportunityTitle);
    }

    private function input(): QualificationInput
    {
        $at = CarbonImmutable::parse('2026-12-04 10:00');

        return new QualificationInput(
            lines: [
                new TranscriptLine($at, 'WhatsApp', TranscriptLine::AUTHOR_SELLER, '¿Te queda bien una reunión esta semana?'),
                new TranscriptLine($at, 'WhatsApp', TranscriptLine::AUTHOR_CONTACT, 'Dale, el martes a las 10 me queda bien!'),
                new TranscriptLine($at, 'WhatsApp', TranscriptLine::AUTHOR_BOT, 'Perfecto, te agendé la reunión.'),
            ],
            facts: ['F1' => 'Turno confirmado para el 08/12/2026 10:00'],
            stages: [new QualificationStage(1, 1, 'Lead', null, false, null), new QualificationStage(2, 2, 'Reunión', 'Agendó.', false, null)],
            currentStageId: 1,
            pipelineName: 'Ventas',
            pipelineContext: null,
            opportunityTitle: null,
            opportunityValue: null,
        );
    }
}

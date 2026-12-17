<?php

namespace App\Services\Ai\LeadQualification\Golden;

use App\Services\Ai\LeadQualification\QualificationInput;
use App\Services\Ai\LeadQualification\TranscriptLine;

/**
 * Saca los datos personales de un caso antes de que salga de la base: el
 * nombre del contacto, teléfonos, mails y documentos. Lo que importa para
 * calificar (qué pidió, qué se acordó) queda intacto.
 */
class TranscriptAnonymizer
{
    private const PATTERNS = [
        '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i' => '[email]',
        '/\b\d{2}-?\d{8}-?\d\b/' => '[cuit]',
        '/\b\d{1,2}\.?\d{3}\.?\d{3}\b/' => '[documento]',
        '/\+?\d[\d\s\-().]{7,}\d/' => '[teléfono]',
    ];

    /** Fragmentos del nombre más cortos no se reemplazan: "Ana" sí, "de" no. */
    private const MIN_NAME_PART = 3;

    public function anonymize(QualificationInput $input, ?string $contactName): QualificationInput
    {
        $names = $this->nameParts($contactName);

        return new QualificationInput(
            lines: array_map(fn (TranscriptLine $line) => new TranscriptLine($line->at, $line->channel, $line->author, $this->scrub($line->text, $names)), $input->lines),
            facts: array_map(fn (string $fact) => $this->scrub($fact, $names), $input->facts),
            stages: $input->stages,
            currentStageId: $input->currentStageId,
            pipelineName: $input->pipelineName,
            pipelineContext: $input->pipelineContext,
            opportunityTitle: $input->opportunityTitle !== null ? $this->scrub($input->opportunityTitle, $names) : null,
            opportunityValue: $input->opportunityValue,
        );
    }

    /** @param  list<string>  $names */
    public function scrub(string $text, array $names): string
    {
        $text = (string) preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);

        foreach ($names as $name) {
            $text = (string) preg_replace('/\b'.preg_quote($name, '/').'\b/iu', '[cliente]', $text);
        }

        return $text;
    }

    /** @return list<string> */
    private function nameParts(?string $name): array
    {
        return array_values(array_filter(
            preg_split('/\s+/u', trim((string) $name)) ?: [],
            fn (string $part) => mb_strlen($part) >= self::MIN_NAME_PART,
        ));
    }
}

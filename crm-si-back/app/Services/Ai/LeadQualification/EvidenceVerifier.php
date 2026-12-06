<?php

namespace App\Services\Ai\LeadQualification;

use Illuminate\Support\Str;

/**
 * Comprueba que la prueba que citó el modelo exista de verdad: la frase tiene
 * que estar en un mensaje de quien dice que la escribió (cliente o vendedor,
 * nunca el bot), o el hecho citado tiene que estar en la lista. Una cita que
 * no aparece es inventada y la decisión no puede ejecutarse sola.
 */
class EvidenceVerifier
{
    /** Una cita más corta ("si", "ok") aparece en cualquier charla: no prueba nada. */
    private const MIN_QUOTE_CHARS = 4;

    public function verify(QualificationDecision $decision, QualificationInput $input): bool
    {
        return match ($decision->evidenceSource) {
            QualificationDecision::SOURCE_FACT => $decision->factId !== null && array_key_exists($decision->factId, $input->facts),
            QualificationDecision::SOURCE_CONTACT => $this->quoted($decision->evidence, $input, TranscriptLine::AUTHOR_CONTACT),
            QualificationDecision::SOURCE_SELLER => $this->quoted($decision->evidence, $input, TranscriptLine::AUTHOR_SELLER),
            default => false,
        };
    }

    private function quoted(?string $evidence, QualificationInput $input, string $author): bool
    {
        $quote = self::normalize((string) $evidence);
        if (mb_strlen($quote) < self::MIN_QUOTE_CHARS) {
            return false;
        }

        foreach ($input->lines as $line) {
            if ($line->author === $author && str_contains(self::normalize($line->text), $quote)) {
                return true;
            }
        }

        return false;
    }

    /** Sin tildes, mayúsculas ni puntuación: el modelo a veces retoca signos al citar. */
    public static function normalize(string $text): string
    {
        $ascii = Str::lower(Str::ascii($text));

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9]+/', ' ', $ascii)));
    }
}

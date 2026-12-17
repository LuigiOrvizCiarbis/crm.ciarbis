<?php

namespace App\Services\Ai;

use App\Services\Observability\Langfuse\LangfuseNames;

/**
 * Cómo pedirle al proveedor una salida estructurada: nombre y descripción de
 * la herramienta que el modelo está obligado a llamar, nombre de la generación
 * en Langfuse y límites del request.
 *
 * El nombre de la herramienta tiene que ser estable: se usa para encontrar su
 * bloque en la respuesta.
 */
final readonly class StructuredOutputSpec
{
    /**
     * @param  int  $maxTokens  En modelos de razonamiento (gpt-5, o-series) incluye
     *                          los tokens ocultos de razonamiento, no solo el JSON.
     * @param  string|null  $reasoningEffort  Solo para modelos de razonamiento de
     *                                        OpenAI; null = no se manda.
     */
    public function __construct(
        public string $toolName,
        public string $toolDescription,
        public string $generationName,
        public int $maxTokens,
        public int $timeout,
        public ?string $reasoningEffort = null,
    ) {}

    public static function documentExtraction(): self
    {
        return new self(
            toolName: 'registrar_datos_del_documento',
            toolDescription: 'Registra los datos extraídos del documento.',
            generationName: LangfuseNames::EXTRACT_DOCUMENT_FIELDS,
            maxTokens: (int) config('services.ai.extraction.max_tokens', 8000),
            timeout: (int) config('services.ai.extraction.timeout', 120),
        );
    }

    public static function leadQualification(): self
    {
        return new self(
            toolName: 'registrar_calificacion',
            toolDescription: 'Registra en qué etapa del embudo debería estar la oportunidad y por qué.',
            generationName: LangfuseNames::QUALIFY_LEAD,
            maxTokens: (int) config('services.ai.qualifier.max_tokens', 2048),
            timeout: (int) config('services.ai.qualifier.timeout', 60),
            // Elegir una etapa no pide razonamiento largo; con el default (medium)
            // el razonamiento oculto podía agotar el tope antes de escribir el JSON.
            reasoningEffort: 'low',
        );
    }
}

<?php

namespace App\Services\Ai\PromptOptimization;

/**
 * Una respuesta de la IA con lo que el equipo hizo o dijo sobre ella.
 */
final readonly class ReplyEvidence
{
    /**
     * @param  list<string>  $signals  Descripciones en texto para el optimizador.
     * @param  bool  $negative  Alguna señal indica un problema.
     * @param  bool  $explicit  El operador lo dijo (👎 o motivo), no se infiere de lo que hizo.
     */
    public function __construct(
        public int $messageId,
        public int $conversationId,
        public array $signals,
        public bool $negative,
        public bool $explicit,
    ) {}
}

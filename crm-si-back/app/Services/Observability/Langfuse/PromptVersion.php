<?php

namespace App\Services\Observability\Langfuse;

/**
 * Texto de un prompt y la versión de Langfuse de la que salió. Sin versión
 * es el texto del código: no hay versión con la cual vincular la generación.
 */
final readonly class PromptVersion
{
    public function __construct(
        public string $name,
        public string $text,
        public ?int $version = null,
    ) {}
}

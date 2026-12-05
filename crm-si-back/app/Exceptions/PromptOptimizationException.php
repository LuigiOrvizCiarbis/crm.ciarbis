<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Error de "Optimizar prompt" que se le muestra al usuario tal cual, con un
 * código estable para que el front sepa qué ofrecer.
 */
class PromptOptimizationException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $errorCode,
        public readonly int $status,
    ) {
        parent::__construct($message);
    }
}

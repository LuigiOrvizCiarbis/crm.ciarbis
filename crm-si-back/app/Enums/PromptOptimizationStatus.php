<?php

namespace App\Enums;

enum PromptOptimizationStatus: string
{
    /** Encolada o generándose. */
    case Pending = 'pending';

    /** Sugerencias listas para revisar. */
    case Completed = 'completed';

    /** No se pudieron generar; no cuenta para el límite diario. */
    case Failed = 'failed';
}

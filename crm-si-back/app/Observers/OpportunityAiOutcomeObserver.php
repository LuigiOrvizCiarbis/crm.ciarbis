<?php

namespace App\Observers;

use App\Models\Opportunity;
use App\Services\Observability\Langfuse\AiQualitySignals;

/**
 * Lleva a Langfuse el resultado (ganada/perdida) de las oportunidades de
 * conversaciones que atendió la IA. Después del commit: un cierre que se
 * revierte no puede quedar como señal.
 */
class OpportunityAiOutcomeObserver
{
    public bool $afterCommit = true;

    public function __construct(private readonly AiQualitySignals $signals) {}

    public function created(Opportunity $opportunity): void
    {
        $this->signals->opportunityClosed($opportunity);
    }

    public function updated(Opportunity $opportunity): void
    {
        if ($opportunity->wasChanged('status')) {
            $this->signals->opportunityClosed($opportunity);
        }
    }
}

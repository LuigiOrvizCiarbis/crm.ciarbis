<?php

namespace App\Services\Ai\LeadQualification;

use App\Models\Contact;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;

/** Arma el input del modelo desde la base: lo usan el análisis real y el export del examen. */
class QualificationInputFactory
{
    public function __construct(
        private LeadTranscriptBuilder $transcripts,
        private SystemFactsCollector $facts,
    ) {}

    /** @return list<TranscriptLine> */
    public function transcript(Contact $contact): array
    {
        return $this->transcripts->build($contact);
    }

    /** @return list<QualificationStage> */
    public function stages(Pipeline $pipeline): array
    {
        return PipelineStage::withoutGlobalScopes()
            ->where('pipeline_id', $pipeline->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->map(fn (PipelineStage $stage) => QualificationStage::fromModel($stage))
            ->all();
    }

    /**
     * @param  list<TranscriptLine>  $lines
     * @param  list<QualificationStage>  $stages
     */
    public function make(Contact $contact, Opportunity $opportunity, array $lines, array $stages): QualificationInput
    {
        return new QualificationInput(
            lines: $lines,
            facts: $this->facts->collect($contact, $opportunity),
            stages: $stages,
            currentStageId: (int) $opportunity->pipeline_stage_id,
            pipelineName: (string) $opportunity->pipeline->name,
            pipelineContext: $opportunity->pipeline->ai_qualifier_context,
            opportunityTitle: $opportunity->title,
            opportunityValue: $opportunity->value !== null ? (float) $opportunity->value : null,
        );
    }
}

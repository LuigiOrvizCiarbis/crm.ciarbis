<?php

namespace App\Services\Ai\LeadQualification;

use App\Events\LeadQualificationUpdated;
use App\Models\AiConfig;
use App\Models\Contact;
use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use App\Services\Ai\AiProvider;
use App\Services\Ai\TenantAiProviderFactory;
use App\Services\Notifications\DomainNotifier;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfuseObservation;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\Observability\Langfuse\ObservationType;
use App\Services\Observability\Langfuse\TraceContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Un análisis del calificador sobre un contacto: decide la etapa de cada una
 * de sus oportunidades en embudos con la IA activa, y la mueve, la sugiere o
 * la deja, registrando siempre el motivo.
 */
class LeadQualificationService
{
    public function __construct(
        private TenantAiProviderFactory $providers,
        private QualificationInputFactory $inputs,
        private LeadQualifier $qualifier,
        private EvidenceVerifier $verifier,
        private QualificationPolicy $policy,
        private DomainNotifier $notifier,
        private LangfuseTracer $tracer,
    ) {}

    /** @return list<LeadQualification> Las decisiones registradas. */
    public function run(Contact $contact, bool $forceSuggest = false): array
    {
        $opportunities = $this->candidates($contact);
        if ($opportunities->isEmpty()) {
            return [];
        }

        $config = AiConfig::withoutGlobalScopes()->where('tenant_id', $contact->tenant_id)->first();
        $provider = $config?->enabled ? $this->providers->make($config) : null;
        if ($provider === null) {
            return [];
        }

        $root = $this->tracer->startTrace(LangfuseNames::LEAD_QUALIFICATION, ObservationType::Agent, new TraceContext(
            sessionId: 'contact-'.$contact->id,
            userId: 'contact-'.$contact->id,
            metadata: ['contact_id' => $contact->id, 'opportunity_ids' => $opportunities->pluck('id')->implode(','), 'force_suggest' => $forceSuggest],
            tags: ['lead-qualifier'],
            tenantId: $contact->tenant_id,
            tenantName: $contact->tenant?->name,
        ));

        try {
            $recorded = $this->tracer->within($root, fn () => $this->qualifyAll($contact, $opportunities, $provider, self::modelFor($config), $forceSuggest, $root));
            $root->output(array_map(fn (LeadQualification $q) => ['opportunity_id' => $q->opportunity_id, 'outcome' => $q->outcome, 'to_stage_id' => $q->to_stage_id], $recorded));

            return $recorded;
        } catch (\Throwable $e) {
            $root->fail($e);

            throw $e;
        } finally {
            $root->end();
        }
    }

    public static function modelFor(AiConfig $config): string
    {
        return (string) config('services.ai.qualifier_models.'.$config->provider->value);
    }

    /**
     * Las abiertas en embudos con la IA activa, más las perdidas recientes de
     * embudos donde el contacto no tiene una abierta (un lead que vuelve: en el
     * predeterminado el sistema ya le abre una nueva y esa es la que se mueve).
     *
     * @return Collection<int, Opportunity>
     */
    private function candidates(Contact $contact): Collection
    {
        $opportunities = Opportunity::withoutGlobalScopes()
            ->with(['pipeline', 'pipelineStage'])
            ->where('tenant_id', $contact->tenant_id)
            ->where('contact_id', $contact->id)
            ->whereNotNull('pipeline_stage_id')
            ->whereHas('pipeline', fn ($query) => $query->withoutGlobalScopes()->whereNotNull('ai_qualifier_mode'))
            ->where(fn ($query) => $query->where('status', 'open')->orWhere(fn ($lost) => $lost
                ->where('status', PipelineStage::OUTCOME_LOST)
                ->where('closed_at', '>=', now()->subDays((int) config('services.ai.qualifier.max_days', 30)))))
            ->orderBy('id')
            ->get();

        $pipelinesWithOpen = $opportunities->where('status', 'open')->pluck('pipeline_id')->unique();

        return $opportunities
            ->reject(fn (Opportunity $opportunity) => $opportunity->status !== 'open' && $pipelinesWithOpen->contains($opportunity->pipeline_id))
            ->values();
    }

    /**
     * @param  Collection<int, Opportunity>  $opportunities
     * @return list<LeadQualification>
     */
    private function qualifyAll(Contact $contact, Collection $opportunities, AiProvider $provider, string $model, bool $forceSuggest, LangfuseObservation $root): array
    {
        $lines = $this->inputs->transcript($contact);
        $openPerPipeline = $opportunities->where('status', 'open')->countBy('pipeline_id');
        $stagesByPipeline = [];
        $recorded = [];

        foreach ($opportunities as $opportunity) {
            $stages = $stagesByPipeline[$opportunity->pipeline_id] ??= $this->inputs->stages($opportunity->pipeline);
            $input = $this->inputs->make($contact, $opportunity, $lines, $stages);

            $decision = $this->qualifier->decide($input, $provider, $model);
            $qualification = $this->record($opportunity, $input, $decision, $forceSuggest, ($openPerPipeline[$opportunity->pipeline_id] ?? 0) > 1, $root);
            if ($qualification !== null) {
                $recorded[] = $qualification;
            }
        }

        return $recorded;
    }

    /**
     * Aplica la decisión con la oportunidad bloqueada. Si alguien la movió
     * mientras el modelo pensaba, la decisión se descarta: se tomó sobre una
     * etapa que ya no es la actual.
     */
    private function record(Opportunity $opportunity, QualificationInput $input, QualificationDecision $decision, bool $forceSuggest, bool $multiple, LangfuseObservation $root): ?LeadQualification
    {
        $current = $input->currentStage();
        $target = $decision->ok ? $input->stage((int) $decision->stageId) : null;
        $result = $target && $current
            ? $this->policy->resolve($decision, $target, new PolicyContext(
                mode: (string) $opportunity->pipeline->ai_qualifier_mode,
                currentStage: $current,
                stageSetBy: $opportunity->stage_set_by,
                lastAiMoveAt: $opportunity->stage_set_by === Opportunity::STAGE_SET_BY_AI ? $opportunity->stage_set_at : null,
                multipleInPipeline: $multiple,
                forceSuggest: $forceSuggest,
                evidenceVerified: $this->verifier->verify($decision, $input),
            ))
            : PolicyResult::of(LeadQualification::OUTCOME_FAILED);

        $reference = $root->reference();

        $qualification = DB::transaction(function () use ($opportunity, $input, $decision, $result, $reference): ?LeadQualification {
            $locked = Opportunity::withoutGlobalScopes()->lockForUpdate()->find($opportunity->id);
            if (! $locked || (int) $locked->pipeline_stage_id !== $input->currentStageId) {
                return null;
            }

            LeadQualification::withoutGlobalScopes()->where('opportunity_id', $locked->id)->pending()
                ->update(['suggestion_status' => LeadQualification::SUGGESTION_EXPIRED]);

            $qualification = LeadQualification::create([
                'tenant_id' => $locked->tenant_id,
                'opportunity_id' => $locked->id,
                'pipeline_id' => $locked->pipeline_id,
                'from_stage_id' => $input->currentStageId,
                'to_stage_id' => $decision->ok ? $decision->stageId : null,
                'outcome' => $result->outcome,
                'suggestion_status' => $result->suggests() ? LeadQualification::SUGGESTION_PENDING : null,
                'suggest_reason' => $result->suggestReason,
                'reason' => $decision->reason,
                'evidence' => $decision->evidence,
                'evidence_source' => $decision->evidenceSource,
                'confidence' => $decision->confidence,
                'ai_trace_id' => $reference?->traceId,
                'ai_observation_id' => $reference?->observationId,
                'input_tokens' => $decision->inputTokens,
                'output_tokens' => $decision->outputTokens,
                'error_code' => $decision->errorCode,
            ]);

            if ($result->moves()) {
                $locked->moveToStage(PipelineStage::withoutGlobalScopes()->findOrFail($decision->stageId), setBy: Opportunity::STAGE_SET_BY_AI);
            }

            return $qualification;
        });

        $changed = $qualification !== null ? $this->changedOpportunity($qualification) : null;
        if ($changed !== null) {
            // El análisis inicial deja todo en la cola de revisión: avisar cada sugerencia sería una ráfaga de notificaciones.
            if (! $forceSuggest) {
                $this->notifyIfActionable($qualification, $input, $changed);
            }
            broadcast(new LeadQualificationUpdated($changed, $qualification->isPending() ? $qualification : null));
        }

        return $qualification;
    }

    /** La oportunidad que la IA movió o sobre la que sugirió; null si no cambió nada. Todo cambio va en tiempo real al Kanban y al chat. */
    private function changedOpportunity(LeadQualification $qualification): ?Opportunity
    {
        if (! in_array($qualification->outcome, [LeadQualification::OUTCOME_MOVED, LeadQualification::OUTCOME_SUGGESTED], true)) {
            return null;
        }

        return Opportunity::withoutGlobalScopes()->with(['contact', 'conversation'])->find($qualification->opportunity_id);
    }

    /** Avisa solo lo que pide una acción: sugerencias, y pasos hacia o desde una etapa de pérdida. */
    private function notifyIfActionable(LeadQualification $qualification, QualificationInput $input, Opportunity $opportunity): void
    {
        if ($qualification->outcome === LeadQualification::OUTCOME_SUGGESTED) {
            $this->notifier->leadStageSuggested($qualification, $opportunity);

            return;
        }

        $lostInvolved = $input->currentStage()?->isLost() || $input->stage((int) $qualification->to_stage_id)?->isLost();
        if ($lostInvolved) {
            $this->notifier->leadStageChanged($qualification, $opportunity);
        }
    }
}

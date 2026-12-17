<?php

namespace App\Console\Commands;

use App\Enums\AiProvider as AiProviderEnum;
use App\Models\LeadQualification;
use App\Models\Pipeline;
use App\Services\Ai\AiProviderFactory;
use App\Services\Ai\LeadQualification\EvidenceVerifier;
use App\Services\Ai\LeadQualification\Golden\GoldenGrade;
use App\Services\Ai\LeadQualification\Golden\LangfuseDatasetClient;
use App\Services\Ai\LeadQualification\LeadQualifier;
use App\Services\Ai\LeadQualification\PolicyContext;
use App\Services\Ai\LeadQualification\PolicyResult;
use App\Services\Ai\LeadQualification\QualificationDecision;
use App\Services\Ai\LeadQualification\QualificationInput;
use App\Services\Ai\LeadQualification\QualificationPolicy;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\Observability\Langfuse\ObservationType;
use App\Services\Observability\Langfuse\TraceContext;
use Illuminate\Console\Command;

/**
 * Le toma el examen al calificador: corre el prompt actual sobre los casos
 * etiquetados del dataset, deja cada respuesta como run en Langfuse y falla
 * si no llega al umbral. No toca la base: el input de cada caso está guardado.
 */
class EvaluateLeadQualifier extends Command
{
    private const MIN_ACCURACY = 0.8;

    protected $signature = 'lead-qualifier:eval
        {--dataset='.ImportLeadQualifierGolden::DEFAULT_DATASET.' : Dataset de Langfuse}
        {--run= : Nombre del run (por defecto, fecha y hora)}';

    protected $description = 'Corre el examen de referencia del calificador de leads y lo registra en Langfuse';

    public function handle(
        LangfuseDatasetClient $langfuse,
        LeadQualifier $qualifier,
        EvidenceVerifier $verifier,
        QualificationPolicy $policy,
        LangfuseTracer $tracer,
    ): int {
        $langfuse->ensureConfigured();
        $key = (string) config('services.ai.qualifier.eval_api_key');
        $providerType = AiProviderEnum::from((string) config('services.ai.qualifier.eval_provider', 'claude'));
        if ($key === '') {
            $this->error('Falta AI_QUALIFIER_EVAL_API_KEY.');

            return self::FAILURE;
        }

        $provider = AiProviderFactory::makeWithKey($providerType, $key);
        $model = (string) config('services.ai.qualifier_models.'.$providerType->value);
        $run = (string) ($this->option('run') ?: 'eval-'.now()->format('Ymd-His'));
        $total = $correct = $grave = 0;
        $rows = [];

        foreach ($langfuse->items((string) $this->option('dataset')) as $item) {
            $input = QualificationInput::fromArray((array) $item['input']);
            $expected = $item['expectedOutput']['stage_id'] ?? null;

            $root = $tracer->startTrace(LangfuseNames::LEAD_QUALIFICATION, ObservationType::Agent, new TraceContext(
                metadata: ['dataset_item_id' => $item['id'], 'run' => $run],
                tags: ['lead-qualifier', 'eval'],
            ));
            $decision = $tracer->within($root, fn () => $qualifier->decide($input, $provider, $model));
            $result = $this->autoPolicy($decision, $input, $policy, $verifier);
            $grade = GoldenGrade::of($decision, $result, $expected === null ? null : (int) $expected);
            $root->output([...$decision->toArray(), 'outcome' => $result->outcome, 'correct' => $grade->correct, 'grave' => $grade->grave])->end();

            if ($reference = $root->reference()) {
                $langfuse->linkRunItem($run, (string) $item['id'], $reference->traceId, $reference->observationId, ['correct' => $grade->correct, 'grave' => $grade->grave]);
            }

            $total++;
            $correct += (int) $grade->correct;
            $grave += (int) $grade->grave;
            $rows[] = [$item['id'], $expected ?? 'stay', $grade->predictedStageId ?? 'stay', $decision->confidence ?? $decision->errorCode, $result->outcome, $grade->correct ? 'sí' : 'no', $grade->grave ? 'GRAVE' : ''];
        }

        $tracer->flush();

        if ($total === 0) {
            $this->error('El dataset no tiene casos.');

            return self::FAILURE;
        }

        $this->table(['caso', 'esperada', 'IA', 'confianza', 'resultado', 'acierto', ''], $rows);
        $accuracy = $correct / $total;
        $this->info(sprintf('Run %s · acierto %d/%d (%.0f%%) · errores graves %d', $run, $correct, $total, $accuracy * 100, $grave));

        $passed = $accuracy >= self::MIN_ACCURACY && $grave === 0;
        $passed ? $this->info('APROBADO') : $this->error('NO APROBADO: hace falta ≥80% de acierto y 0 errores graves.');

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /** Lo que habría hecho la política en modo automático con un lead sin historia previa. */
    private function autoPolicy(QualificationDecision $decision, QualificationInput $input, QualificationPolicy $policy, EvidenceVerifier $verifier): PolicyResult
    {
        $current = $input->currentStage();
        $target = $decision->ok ? $input->stage((int) $decision->stageId) : null;
        if (! $current || ! $target) {
            return PolicyResult::of(LeadQualification::OUTCOME_FAILED);
        }

        return $policy->resolve($decision, $target, new PolicyContext(
            mode: Pipeline::QUALIFIER_AUTO,
            currentStage: $current,
            stageSetBy: null,
            lastAiMoveAt: null,
            multipleInPipeline: false,
            forceSuggest: false,
            evidenceVerified: $verifier->verify($decision, $input),
        ));
    }
}

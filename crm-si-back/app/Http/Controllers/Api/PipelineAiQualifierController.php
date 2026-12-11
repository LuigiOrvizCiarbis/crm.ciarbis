<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\QualifyLeadJob;
use App\Models\AiConfig;
use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Services\Ai\LeadQualification\LeadQualificationService;
use App\Services\Ai\LeadQualification\LeadQualifierEligibility;
use App\Services\Ai\LeadQualification\LeadQualifierStats;
use App\Services\Ai\LeadQualification\QualifierDraftWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Acierto del calificador en un embudo y el análisis inicial de los leads que
 * ya estaban cuando se activó.
 */
class PipelineAiQualifierController extends Controller
{
    /** Ventana de actividad de las oportunidades que entran al análisis inicial. */
    private const BACKFILL_ACTIVITY_DAYS = 30;

    /** Entre job y job: no saturar al proveedor ni el rate limit de la key del cliente. */
    private const BACKFILL_SPACING_SECONDS = 5;

    /** Análisis iniciales por workspace por hora: cada uno consume la key del cliente. */
    private const BACKFILL_MAX_PER_HOUR = 3;

    /** Margen del candado sobre el último job escalonado: espera en cola y su propio timeout. */
    private const BACKFILL_LOCK_MARGIN_SECONDS = 600;

    /** Tokens de un análisis cuando todavía no hay historial para promediar. */
    private const DEFAULT_TOKENS = ['input' => 4000, 'output' => 250];

    public function __construct(
        private LeadQualifierEligibility $eligibility,
        private LeadQualifierStats $stats,
    ) {}

    public function stats(Request $request, string $id): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $this->authorize('viewAny', Pipeline::class);

        return response()->json(['data' => [
            'available' => $this->eligibility->available((int) $pipeline->tenant_id),
            'has_ai_config' => $this->aiConfigForTenant((int) $pipeline->tenant_id) !== null,
            'mode' => $pipeline->ai_qualifier_mode,
            'auto_validated' => $pipeline->ai_qualifier_auto_validated,
            ...$this->stats->forPipeline($pipeline->id),
        ]]);
    }

    public function backfillEstimate(string $id): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $this->authorize('update', $pipeline);

        $opportunities = $this->backfillQuery($pipeline)->count();
        $config = $this->aiConfigForTenant((int) $pipeline->tenant_id);

        return response()->json(['data' => [
            'opportunities' => $opportunities,
            'contacts' => $this->backfillQuery($pipeline)->distinct()->count('contact_id'),
            'estimated_cost_usd' => $config ? $this->estimatedCost($config, $opportunities) : null,
            // Junto al costo: el cliente ve con qué modelo se gasta su key.
            'model' => $config ? LeadQualificationService::modelFor($config) : null,
            // Para que el front deshabilite el botón mientras corre uno.
            'running_until' => Cache::get(self::backfillLockKey($pipeline)),
        ]]);
    }

    public function backfill(Request $request, string $id): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $this->authorize('update', $pipeline);

        if (! $pipeline->qualifierEnabled() || ! $this->eligibility->canRun((int) $pipeline->tenant_id)) {
            return response()->json([
                'code' => 'qualifier_not_enabled',
                'message' => 'Activá la calificación con IA en este embudo y configurá una API key de IA.',
            ], 422);
        }

        $contactIds = $this->backfillQuery($pipeline)->distinct()->pluck('contact_id');
        $lockSeconds = $contactIds->count() * self::BACKFILL_SPACING_SECONDS + self::BACKFILL_LOCK_MARGIN_SECONDS;

        // Mientras corre uno, otro sobre el mismo embudo duplicaría cada análisis.
        if (! Cache::add(self::backfillLockKey($pipeline), now()->addSeconds($lockSeconds)->toIso8601String(), $lockSeconds)) {
            return response()->json([
                'code' => 'backfill_running',
                'message' => 'Ya hay un análisis inicial en curso en este embudo.',
                'running_until' => Cache::get(self::backfillLockKey($pipeline)),
            ], 409);
        }

        $throttleKey = 'lead-qualifier-backfill:'.$pipeline->tenant_id;
        if (RateLimiter::tooManyAttempts($throttleKey, self::BACKFILL_MAX_PER_HOUR)) {
            Cache::forget(self::backfillLockKey($pipeline));

            return response()->json([
                'code' => 'backfill_throttled',
                'message' => 'Llegaste al límite de análisis iniciales por hora. Probá más tarde.',
                'retry_after' => RateLimiter::availableIn($throttleKey),
            ], 429);
        }
        RateLimiter::hit($throttleKey, 3600);

        foreach ($contactIds->values() as $index => $contactId) {
            QualifyLeadJob::dispatch((int) $pipeline->tenant_id, (int) $contactId, forceSuggest: true)
                ->delay(now()->addSeconds($index * self::BACKFILL_SPACING_SECONDS));
        }

        return response()->json(['data' => ['queued_contacts' => $contactIds->count()]], 202);
    }

    /** Borrador del contexto del negocio a partir del prompt del asistente, la web y el catálogo. No lo guarda. */
    public function contextDraft(string $id, QualifierDraftWriter $writer): JsonResponse
    {
        $pipeline = Pipeline::findOrFail($id);
        $this->authorize('update', $pipeline);

        $config = $this->draftableConfig((int) $pipeline->tenant_id);
        if (! $config instanceof AiConfig) {
            return self::noAiConfig();
        }

        $sources = $writer->contextSources($config, $pipeline);
        if ($sources === '') {
            return response()->json([
                'code' => 'no_sources',
                'message' => 'No hay de dónde sacar el contexto: cargá el prompt del asistente, la web o el catálogo, o escribilo a mano.',
            ], 422);
        }

        return self::draftResponse('context', $writer->draftContext($config, $sources));
    }

    /** Borrador del criterio de una etapa, teniendo en cuenta el resto del embudo. No lo guarda. */
    public function criteriaDraft(string $id, QualifierDraftWriter $writer): JsonResponse
    {
        $stage = PipelineStage::findOrFail($id);
        $this->authorize('update', $stage);

        $config = $this->draftableConfig((int) $stage->tenant_id);

        return $config instanceof AiConfig
            ? self::draftResponse('criteria', $writer->draftCriteria($stage, $config))
            : self::noAiConfig();
    }

    private function draftableConfig(int $tenantId): ?AiConfig
    {
        return $this->eligibility->available($tenantId) ? $this->aiConfigForTenant($tenantId) : null;
    }

    private static function noAiConfig(): JsonResponse
    {
        return response()->json([
            'code' => 'no_ai_config',
            'message' => 'Configurá una API key de IA para generar el texto.',
        ], 422);
    }

    private static function draftResponse(string $field, ?string $draft): JsonResponse
    {
        return $draft === null
            ? response()->json(['code' => 'draft_failed', 'message' => 'La IA no pudo generar el texto. Probá de nuevo.'], 502)
            : response()->json(['data' => [$field => $draft]]);
    }

    private static function backfillLockKey(Pipeline $pipeline): string
    {
        return 'lead-qualifier:backfill:'.$pipeline->id;
    }

    private function backfillQuery(Pipeline $pipeline): Builder
    {
        return Opportunity::query()
            ->where('pipeline_id', $pipeline->id)
            ->where('status', 'open')
            ->whereNotNull('pipeline_stage_id')
            ->where(fn (Builder $query) => $query
                ->where('last_activity_at', '>=', now()->subDays(self::BACKFILL_ACTIVITY_DAYS))
                ->orWhere(fn (Builder $created) => $created->whereNull('last_activity_at')->where('created_at', '>=', now()->subDays(self::BACKFILL_ACTIVITY_DAYS))));
    }

    private function aiConfigForTenant(int $tenantId): ?AiConfig
    {
        $config = AiConfig::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();

        return $config && $config->enabled && $config->getDecryptedApiKey() ? $config : null;
    }

    /** Promedio de tokens de los análisis previos del tenant × precio del modelo económico. */
    private function estimatedCost(AiConfig $config, int $analyses): ?float
    {
        $prices = config('services.ai.qualifier.prices.'.LeadQualificationService::modelFor($config));
        if (! is_array($prices)) {
            return null;
        }

        $averages = LeadQualification::withoutGlobalScopes()
            ->where('tenant_id', $config->tenant_id)
            ->whereNotNull('input_tokens')
            ->selectRaw('AVG(input_tokens) AS input, AVG(output_tokens) AS output')
            ->first();

        $input = (float) ($averages?->input ?: self::DEFAULT_TOKENS['input']);
        $output = (float) ($averages?->output ?: self::DEFAULT_TOKENS['output']);

        return round($analyses * ($input * $prices[0] + $output * $prices[1]) / 1_000_000, 2);
    }
}

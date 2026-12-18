<?php

namespace App\Services\ConversationBulk\Actions;

use App\Models\PipelineStage;
use App\Models\User;
use App\Services\ConversationBulk\ConversationBulkTarget;
use App\Services\ConversationStageService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class StageAction extends BaseBulkAction
{
    /** Motivos que se devuelven: alcanzan para explicar, sin cargar miles en la respuesta. */
    private const MAX_FAILURES = 50;

    private ?PipelineStage $stage = null;

    public function __construct(private ConversationStageService $stages) {}

    public function rules(User $user): array
    {
        return [
            'pipeline_stage_id' => [
                'required',
                'integer',
                Rule::exists('pipeline_stages', 'id')->where(fn ($query) => $query->where('tenant_id', $user->tenant_id)),
            ],
            // Monto de la venta al pasar a Ganado; se carga sólo donde falta.
            'value' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
        ];
    }

    public function precheck(User $user, ConversationBulkTarget $target, Builder $conversations, int $count, array $params): ?string
    {
        if (isset($params['value']) && ! $user->can('opportunities.update')) {
            abort(403, 'No tenés permiso para cargar el valor de la oportunidad.');
        }

        if (! $this->stage($params)->pipeline?->is_default) {
            return 'La etapa del chat tiene que ser del pipeline predeterminado.';
        }

        return null;
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        $value = isset($params['value']) ? (float) $params['value'] : null;
        $result = $this->stages->bulkApply($user, $conversations->pluck('id')->all(), $this->stage($params), $value);

        $failures = $state['failures'] ?? [];
        $state['failures'] = array_slice([...$failures, ...$result['failures']], 0, self::MAX_FAILURES);

        return $result['updated'];
    }

    public function summarize(array $params, array $state): array
    {
        return ['failures' => $state['failures'] ?? []];
    }

    /** @param  array<string, mixed>  $params */
    private function stage(array $params): PipelineStage
    {
        return $this->stage ??= PipelineStage::findOrFail($params['pipeline_stage_id']);
    }
}

<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una entrada del historial de etapas: alta (from_stage_id null) o cambio de etapa,
 * con quién lo hizo. Nunca se edita: cada movimiento suma una fila nueva.
 */
class OpportunityStageChange extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'opportunity_id',
        'contact_id',
        'pipeline_id',
        'from_stage_id',
        'to_stage_id',
        'user_id',
        'source',
        'created_at',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function fromStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'from_stage_id')->withoutGlobalScopes();
    }

    public function toStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'to_stage_id')->withoutGlobalScopes();
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class)->withoutGlobalScopes();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withoutGlobalScopes();
    }
}

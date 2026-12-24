<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Historial de etapas de una oportunidad: una fila por alta con etapa y por
 * cada cambio de etapa (ver Opportunity::booted).
 *
 * Esquema de Lucas (2026_12_18_000000). El historial del contacto
 * (ContactTimelineController) lo lee con las relaciones de abajo.
 */
class OpportunityStageChange extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'opportunity_id',
        'pipeline_id',
        'conversation_id',
        'from_stage_id',
        'to_stage_id',
        'assigned_to',
        'changed_by',
        'set_by',
    ];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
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

    /** Usuario que hizo el cambio (null en jobs/IA/sistema). */
    public function changedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by')->withoutGlobalScopes();
    }
}

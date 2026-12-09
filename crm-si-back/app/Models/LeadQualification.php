<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una decisión del calificador de IA sobre una oportunidad: la movió, sugirió
 * moverla o la dejó donde estaba, siempre con el motivo y la cita que lo prueba.
 */
class LeadQualification extends Model
{
    use BelongsToTenant;

    public const OUTCOME_MOVED = 'moved';

    public const OUTCOME_SUGGESTED = 'suggested';

    public const OUTCOME_UNCHANGED = 'unchanged';

    public const OUTCOME_LOW_CONFIDENCE = 'low_confidence';

    public const OUTCOME_FAILED = 'failed';

    public const SUGGESTION_PENDING = 'pending';

    public const SUGGESTION_ACCEPTED = 'accepted';

    public const SUGGESTION_REJECTED = 'rejected';

    public const SUGGESTION_EXPIRED = 'expired';

    /** Una sugerencia que nadie revisó en este plazo deja de valer. */
    public const SUGGESTION_TTL_DAYS = 7;

    /** Un movimiento de la IA que una persona revierte dentro de este plazo cuenta como error. */
    public const CORRECTION_WINDOW_HOURS = 48;

    protected $fillable = [
        'tenant_id',
        'opportunity_id',
        'pipeline_id',
        'from_stage_id',
        'to_stage_id',
        'outcome',
        'suggestion_status',
        'suggest_reason',
        'reason',
        'evidence',
        'evidence_source',
        'confidence',
        'reviewed_by',
        'reviewed_at',
        'corrected_at',
        'ai_trace_id',
        'ai_observation_id',
        'input_tokens',
        'output_tokens',
        'error_code',
    ];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'corrected_at' => 'datetime',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
        ];
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function fromStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'from_stage_id');
    }

    public function toStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'to_stage_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('suggestion_status', self::SUGGESTION_PENDING);
    }

    public function isPending(): bool
    {
        return $this->suggestion_status === self::SUGGESTION_PENDING;
    }

    /** Lo que ven el chat y el Kanban de una sugerencia pendiente: la misma forma que la relación serializada. */
    public function suggestionPayload(): array
    {
        return [
            'id' => $this->id,
            'opportunity_id' => $this->opportunity_id,
            'to_stage_id' => $this->to_stage_id,
            // `outcome`: aceptar hacia Ganado pide el monto de la venta, como mover a mano.
            'to_stage' => $this->toStage ? ['id' => $this->toStage->id, 'name' => $this->toStage->name, 'outcome' => $this->toStage->outcome] : null,
            'reason' => $this->reason,
            'evidence' => $this->evidence,
            'evidence_source' => $this->evidence_source,
            'confidence' => $this->confidence,
            'suggest_reason' => $this->suggest_reason,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

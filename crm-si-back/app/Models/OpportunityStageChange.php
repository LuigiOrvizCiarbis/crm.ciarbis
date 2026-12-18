<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Historial de etapas de una oportunidad: una fila por alta con etapa y por
 * cada cambio de etapa (ver Opportunity::booted).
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
}

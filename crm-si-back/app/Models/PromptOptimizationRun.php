<?php

namespace App\Models;

use App\Enums\PromptOptimizationStatus;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Un pedido de "Optimizar prompt" de un tenant y sus sugerencias.
 *
 * @property PromptOptimizationStatus $status
 * @property string $base_prompt Prompt sobre el que se generaron las sugerencias.
 * @property int $replies_with_signals
 * @property ?list<array{id: string, kind: string, title: string, problem: string, find: string, replace: string, evidence: list<array{message_id: int, conversation_id: int}>, decision: ?string}> $suggestions
 * @property ?string $error
 * @property ?Carbon $completed_at
 * @property ?Carbon $reviewed_at
 */
class PromptOptimizationRun extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'requested_by',
        'status',
        'base_prompt',
        'replies_with_signals',
        'suggestions',
        'error',
        'completed_at',
        'reviewed_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => PromptOptimizationStatus::class,
            'suggestions' => 'array',
            'replies_with_signals' => 'integer',
            'completed_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }
}

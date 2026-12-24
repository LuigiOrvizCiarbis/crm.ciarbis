<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lo que un vendedor hizo con un contacto: una llamada, una reunión presencial o
 * una videollamada (Meet, Zoom...). Con fecha, duración, resultado y comentario.
 * Las notas siguen aparte, como texto libre; las tareas son lo agendado a futuro.
 */
class Activity extends Model
{
    use BelongsToTenant;

    public const TYPE_CALL = 'call';

    public const TYPE_MEETING = 'meeting';

    public const TYPE_VIDEOCALL = 'videocall';

    public const TYPES = [self::TYPE_CALL, self::TYPE_MEETING, self::TYPE_VIDEOCALL];

    /**
     * Resultados válidos por tipo, en el orden en que se ofrecen. Son códigos
     * estables para Métricas; las etiquetas las pone el front.
     */
    public const OUTCOMES = [
        self::TYPE_CALL => ['answered', 'no_answer', 'busy', 'call_back', 'wrong_number'],
        self::TYPE_MEETING => ['held', 'rescheduled', 'no_show', 'cancelled'],
        self::TYPE_VIDEOCALL => ['held', 'rescheduled', 'no_show', 'cancelled', 'technical_issue'],
    ];

    protected $fillable = [
        'tenant_id',
        'contact_id',
        'conversation_id',
        'opportunity_id',
        'created_by',
        'type',
        'occurred_at',
        'duration_minutes',
        'outcome',
        'comment',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'duration_minutes' => 'integer',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function opportunity(): BelongsTo
    {
        return $this->belongsTo(Opportunity::class);
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Las mismas reglas que las notas: se ve si se ve el contacto, el chat o la oportunidad. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(function (Builder $query) use ($user) {
            $query->whereHas(
                'contact',
                fn (Builder $contactQuery) => $contactQuery->visibleTo($user),
            )->orWhereHas(
                'conversation',
                fn (Builder $conversationQuery) => $conversationQuery->visibleTo($user),
            )->orWhereHas(
                'opportunity',
                fn (Builder $opportunityQuery) => $opportunityQuery->visibleTo($user),
            );
        });
    }
}

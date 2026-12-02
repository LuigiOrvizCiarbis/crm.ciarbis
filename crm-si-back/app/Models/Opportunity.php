<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasBranch;
use App\Models\Concerns\HasTags;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Opportunity extends Model
{
    use BelongsToTenant;
    use HasBranch;
    use HasTags;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'pipeline_id',
        'contact_id',
        'conversation_id',
        'pipeline_stage_id',
        'assigned_to',
        'title',
        'status',
        'source_type',
        'value',
        'notes',
        'last_activity_at',
        'closed_at',
    ];

    protected static function booted(): void
    {
        // La etapa manda, con una sola consulta a la etapa: la oportunidad vive en
        // el pipeline de su etapa, y una etapa con resultado (Ganado/Perdido) la
        // cierra. Salir de esa etapa la reabre solo si fue ella la que la cerró
        // (una archivada o cerrada a mano conserva su estado). Va antes del sello
        // de cierre para que este vea el estado ya derivado.
        static::saving(function (Opportunity $opportunity): void {
            $stageChanged = $opportunity->isDirty('pipeline_stage_id');
            $stage = null;
            if ($opportunity->pipeline_stage_id && ($stageChanged || ! $opportunity->pipeline_id)) {
                $stage = PipelineStage::withoutGlobalScopes()
                    ->whereKey($opportunity->pipeline_stage_id)
                    ->first(['pipeline_id', 'outcome']);
                if ($stage?->pipeline_id) {
                    $opportunity->pipeline_id = $stage->pipeline_id;
                }
            }

            if (! $stageChanged) {
                return;
            }

            // Moverla de etapa es actividad del negocio; al crearla, la actividad es su alta.
            if (! $opportunity->isDirty('last_activity_at')) {
                $opportunity->last_activity_at = $opportunity->exists ? now() : ($opportunity->created_at ?? now());
            }

            if ($stage?->outcome !== null) {
                $opportunity->status = $stage->outcome;
            } elseif (! $opportunity->isDirty('status')
                && in_array($opportunity->status, [PipelineStage::OUTCOME_WON, PipelineStage::OUTCOME_LOST], true)
                && $opportunity->status === PipelineStage::outcomeOf($opportunity->getOriginal('pipeline_stage_id'))) {
                $opportunity->status = 'open';
            }
        });

        // Sin etapa que lo defina, el pipeline predeterminado. creating (no
        // saving): corre después de que BelongsToTenant asigna tenant_id.
        $defaultPipeline = function (Opportunity $opportunity): void {
            if (! $opportunity->pipeline_id && $opportunity->tenant_id) {
                $opportunity->pipeline_id = Pipeline::defaultFor($opportunity->tenant_id)->id;
            }
        };
        static::creating($defaultPipeline);
        static::updating($defaultPipeline);

        // Sella el cierre al pasar a ganada/perdida; reabrir lo limpia y
        // archivar conserva el cierre previo (si lo hubo).
        static::saving(function (Opportunity $opportunity): void {
            if (! $opportunity->isDirty('status') || $opportunity->isDirty('closed_at')) {
                return;
            }

            if (in_array($opportunity->status, ['won', 'lost'], true)) {
                $opportunity->closed_at = now();
            } elseif ($opportunity->status === 'open') {
                $opportunity->closed_at = null;
            }
        });

        // La etapa del chat refleja la de su oportunidad en el pipeline
        // predeterminado (con varias, la última movida). Se actualiza vía
        // Eloquent para que dispare conversation.stage_changed.
        static::saved(function (Opportunity $opportunity): void {
            if (! $opportunity->conversation_id || ! $opportunity->pipeline_stage_id) {
                return;
            }
            if (! $opportunity->wasRecentlyCreated && ! $opportunity->wasChanged(['pipeline_stage_id', 'pipeline_id', 'conversation_id'])) {
                return;
            }
            if (! Pipeline::withoutGlobalScopes()->whereKey($opportunity->pipeline_id)->value('is_default')) {
                return;
            }

            $conversation = Conversation::withoutGlobalScopes()->find($opportunity->conversation_id);
            if ($conversation && (int) $conversation->pipeline_stage_id !== (int) $opportunity->pipeline_stage_id) {
                $conversation->update(['pipeline_stage_id' => $opportunity->pipeline_stage_id]);
            }
        });

        // Las etiquetas son polimórficas: la base no las borra en cascada.
        static::deleting(function (Opportunity $opportunity): void {
            $opportunity->tags()->detach();
        });

        // Si la etapa del chat venía de esta oportunidad, pasa a la de otra del
        // pipeline predeterminado (la última movida) o queda sin etapa.
        static::deleted(function (Opportunity $opportunity): void {
            if (! $opportunity->conversation_id || ! $opportunity->pipeline_stage_id) {
                return;
            }
            if (! Pipeline::withoutGlobalScopes()->whereKey($opportunity->pipeline_id)->value('is_default')) {
                return;
            }

            $conversation = Conversation::withoutGlobalScopes()->find($opportunity->conversation_id);
            if (! $conversation || (int) $conversation->pipeline_stage_id !== (int) $opportunity->pipeline_stage_id) {
                return;
            }

            $nextStageId = static::withoutGlobalScopes()
                ->where('conversation_id', $conversation->id)
                ->where('pipeline_id', $opportunity->pipeline_id)
                ->whereNotNull('pipeline_stage_id')
                ->latest('updated_at')
                ->value('pipeline_stage_id');

            $conversation->update(['pipeline_stage_id' => $nextStageId]);
        });
    }

    /**
     * Oportunidades que mandan sobre la etapa del chat: las del pipeline predeterminado.
     */
    public function scopeInDefaultPipeline(Builder $query): Builder
    {
        return $query->whereHas('pipeline', fn (Builder $pipeline) => $pipeline->where('is_default', true));
    }

    protected function casts(): array
    {
        return [
            'value' => 'decimal:2',
            'last_activity_at' => 'datetime',
            'closed_at' => 'datetime',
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

    public function pipelineStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'pipeline_stage_id');
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /** Venta informada a Meta (Conversions API); existe solo si el chat vino de un anuncio. */
    public function metaPurchaseEvent(): HasOne
    {
        return $this->hasOne(MetaConversionEvent::class)->where('event_name', MetaConversionEvent::PURCHASE);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('opportunities.view_any')) {
            return $query;
        }

        if (! $user->can('opportunities.view_assigned')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where('assigned_to', $user->id);
    }

    /** Las que el listado de contactos muestra: visibles para el usuario y no archivadas. */
    public function scopeListedFor(Builder $query, User $user): Builder
    {
        return $query->visibleTo($user)->where('status', '!=', 'archived');
    }

    /** La que representa al contacto o al chat primero: la abierta movida más recientemente; si no hay, la última. */
    public function scopePrimaryFirst(Builder $query): Builder
    {
        return $query->orderByRaw("CASE WHEN status = 'open' THEN 0 ELSE 1 END")
            ->orderByDesc('updated_at')
            ->orderByDesc('id');
    }

    /** Mueve a la etapa; el monto de la venta se carga sólo si todavía no tiene uno. */
    public function moveToStage(PipelineStage $stage, ?float $saleValue = null): void
    {
        $attributes = ['pipeline_stage_id' => $stage->id];
        if ($saleValue !== null && ! ((float) $this->value > 0)) {
            $attributes['value'] = $saleValue;
        }

        $this->update($attributes);
    }
}

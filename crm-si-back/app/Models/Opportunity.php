<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasBranch;
use App\Models\Concerns\HasTags;
use App\Services\Ai\LeadQualification\LeadQualificationReview;
use App\Services\ContactTypeService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Auth;

class Opportunity extends Model
{
    use BelongsToTenant;
    use HasBranch;
    use HasTags;

    public const STAGE_SET_BY_USER = 'user';

    public const STAGE_SET_BY_AI = 'ai';

    public const STAGE_SET_BY_AI_ACCEPTED = 'ai_accepted';

    public const STAGE_SET_BY_SYSTEM = 'system';

    /** Monedas del valor estimado; sin conversión entre ellas. */
    public const CURRENCIES = ['ARS', 'USD'];

    public const DEFAULT_CURRENCY = 'ARS';

    protected $attributes = ['currency' => self::DEFAULT_CURRENCY];

    /** Origen explícito del próximo cambio de etapa (ver moveToStage); no se persiste. */
    private ?string $nextStageSetBy = null;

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
        'currency',
        'product_id',
        'product_name',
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

            // Quién decidió la etapa: el calificador de IA solo pisa lo que no
            // movió una persona. Al crearla no hay decisión de nadie todavía.
            if ($opportunity->exists) {
                $opportunity->stage_set_by = $opportunity->nextStageSetBy
                    ?? (Auth::check() ? self::STAGE_SET_BY_USER : self::STAGE_SET_BY_SYSTEM);
                $opportunity->stage_set_at = now();
            }
            $opportunity->nextStageSetBy = null;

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

        // Si la venta convierte en cliente se decide al ganarla (o al moverla
        // de embudo ya ganada), con la opción del embudo en ese momento.
        // Después de $defaultPipeline: necesita el pipeline_id ya resuelto.
        $snapshotConversion = function (Opportunity $opportunity): void {
            if ($opportunity->status !== 'won') {
                $opportunity->converts_customer = false;

                return;
            }
            if ($opportunity->exists && ! $opportunity->isDirty(['status', 'pipeline_id'])) {
                return;
            }
            $opportunity->converts_customer = (bool) Pipeline::withoutGlobalScopes()
                ->whereKey($opportunity->pipeline_id)
                ->value('converts_to_customer');
        };
        static::creating($snapshotConversion);
        static::updating($snapshotConversion);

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

        // Historial de etapas. created/updated (no saved + wasRecentlyCreated:
        // ese flag sigue en true en los saves siguientes de la misma instancia).
        // En updated getOriginal() todavía tiene la etapa anterior.
        static::created(function (Opportunity $opportunity): void {
            if ($opportunity->pipeline_stage_id !== null) {
                self::recordStageChange($opportunity, null, null);
            }
        });
        static::updated(function (Opportunity $opportunity): void {
            if ($opportunity->wasChanged('pipeline_stage_id')) {
                $from = $opportunity->getOriginal('pipeline_stage_id');
                self::recordStageChange($opportunity, $from !== null ? (int) $from : null, $opportunity->stage_set_by);
            }
        });

        // La etapa del chat refleja la de su oportunidad en el pipeline
        // predeterminado (con varias, la última movida). Se actualiza vía
        // Eloquent para que dispare conversation.stage_changed.
        static::saved(function (Opportunity $opportunity): void {
            // wasChanged solo es true en updates: un alta no tiene etapa anterior.
            if ($opportunity->wasChanged('pipeline_stage_id')) {
                app(LeadQualificationReview::class)->stageChanged($opportunity);
            }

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

        // Ganar (o dejar de tener ganada) una oportunidad recalcula el tipo del
        // contacto. Corre en saved: getOriginal todavía tiene los valores previos
        // (vacíos en un alta; wasRecentlyCreated no sirve, queda true en la instancia).
        static::saved(function (Opportunity $opportunity): void {
            $created = $opportunity->getOriginal($opportunity->getKeyName()) === null;
            $wonNow = $opportunity->status === 'won';
            $wonBefore = $opportunity->getOriginal('status') === 'won';
            if (! $wonNow && ! $wonBefore) {
                return;
            }
            if (! $created && ! $opportunity->wasChanged(['status', 'contact_id', 'pipeline_id'])) {
                return;
            }

            $service = app(ContactTypeService::class);
            $previousContactId = $opportunity->getOriginal('contact_id');
            if ($previousContactId && (int) $previousContactId !== (int) $opportunity->contact_id) {
                $service->syncFromOpportunities((int) $previousContactId);
            }
            if ($opportunity->contact_id) {
                $service->syncFromOpportunities((int) $opportunity->contact_id);
            }
        });

        // Las etiquetas son polimórficas: la base no las borra en cascada.
        static::deleting(function (Opportunity $opportunity): void {
            $opportunity->tags()->detach();
        });

        static::deleted(function (Opportunity $opportunity): void {
            if ($opportunity->status === 'won' && $opportunity->contact_id) {
                app(ContactTypeService::class)->syncFromOpportunities((int) $opportunity->contact_id);
            }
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

    private static function recordStageChange(Opportunity $opportunity, ?int $from, ?string $setBy): void
    {
        OpportunityStageChange::create([
            'tenant_id' => $opportunity->tenant_id,
            'opportunity_id' => $opportunity->id,
            'pipeline_id' => $opportunity->pipeline_id,
            'conversation_id' => $opportunity->conversation_id,
            'from_stage_id' => $from,
            'to_stage_id' => $opportunity->pipeline_stage_id,
            'assigned_to' => $opportunity->assigned_to,
            'changed_by' => Auth::id(),
            'set_by' => $setBy,
        ]);
    }

    public function stageChanges(): HasMany
    {
        return $this->hasMany(OpportunityStageChange::class);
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
            'stage_set_at' => 'datetime',
            'converts_customer' => 'boolean',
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

    /** Producto del catálogo, si se eligió de ahí; `product_name` guarda el nombre igual (o el texto libre). */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(Note::class);
    }

    /** Llamadas, reuniones y videollamadas sobre esta oportunidad. */
    public function activities(): HasMany
    {
        return $this->hasMany(Activity::class);
    }

    /** Venta informada a Meta (Conversions API); existe solo si el chat vino de un anuncio. */
    public function metaPurchaseEvent(): HasOne
    {
        return $this->hasOne(MetaConversionEvent::class)->where('event_name', MetaConversionEvent::PURCHASE);
    }

    public function leadQualifications(): HasMany
    {
        return $this->hasMany(LeadQualification::class);
    }

    /** Sugerencia del calificador de IA que espera que alguien la acepte o la rechace. */
    public function pendingAiSuggestion(): HasOne
    {
        return $this->hasOne(LeadQualification::class)->where('suggestion_status', LeadQualification::SUGGESTION_PENDING);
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

    /**
     * Mueve a la etapa; el monto de la venta se carga sólo si todavía no tiene uno.
     * $setBy marca el origen cuando no es el usuario autenticado (p. ej. la IA).
     */
    public function moveToStage(PipelineStage $stage, ?float $saleValue = null, ?string $setBy = null): void
    {
        $attributes = ['pipeline_stage_id' => $stage->id];
        if ($saleValue !== null && ! ((float) $this->value > 0)) {
            $attributes['value'] = $saleValue;
        }
        $this->nextStageSetBy = $setBy;

        $this->update($attributes);
    }
}

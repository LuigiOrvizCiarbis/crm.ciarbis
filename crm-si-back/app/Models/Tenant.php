<?php

namespace App\Models;

use App\Services\ConversationReplyState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

class Tenant extends Model
{
    protected $fillable = [
        'name',
        'plan_id',
        'trial_ends_at',
        'timezone',
        'navigation_labels',
        'sidebar_width',
        'chat_list_extra_field',
        'owner_role_id',
        'status',
        'deletion_scheduled_at',
        'deactivated_at',
        'response_time_goal_minutes',
        'cycle_time_goal_days',
        'revenue_goal_monthly',
        'chat_delay_minutes',
        'contacts_table_layout',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
        'trial_ends_at' => 'datetime',
        'navigation_labels' => 'array',
        'deletion_scheduled_at' => 'datetime',
        'deactivated_at' => 'datetime',
        'response_time_goal_minutes' => 'integer',
        'cycle_time_goal_days' => 'integer',
        'revenue_goal_monthly' => 'decimal:2',
        'chat_delay_minutes' => 'integer',
        'sidebar_width' => 'integer',
        'contacts_table_layout' => 'array',
    ];

    protected static function booted(): void
    {
        static::creating(function (Tenant $tenant) {
            if ($tenant->plan_id === null) {
                $tenant->plan_id = Plan::where('key', 'free')->value('id');
            }
        });

        static::created(function (Tenant $tenant) {
            $now = now();

            $pipeline = Pipeline::create([
                'tenant_id' => $tenant->id,
                'name' => 'Ventas',
                'is_default' => true,
                'converts_to_customer' => true,
            ]);

            PipelineStage::insert(array_map(fn (array $stage) => [
                ...$stage,
                'tenant_id' => $tenant->id,
                'pipeline_id' => $pipeline->id,
                'created_at' => $now,
                'updated_at' => $now,
            ], PipelineStage::defaultBlueprint()));

            ContactPriority::ensureDefaultsFor($tenant->id);
            ContactField::ensureFixedFor($tenant->id);
            ContactOrigin::ensureDefaultsFor($tenant->id);
        });
    }

    /** Minutos de espera del cliente para que el chat pase a "Demorados". */
    public function chatDelayMinutes(): int
    {
        return (int) ($this->chat_delay_minutes ?? ConversationReplyState::DEFAULT_DELAY_MINUTES);
    }

    public function pipelines(): HasMany
    {
        return $this->hasMany(Pipeline::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function ownerRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'owner_role_id');
    }

    /**
     * Owner activo del workspace (el más antiguo si hay varios): responsable
     * por defecto de los canales nuevos.
     */
    public function ownerUserId(?int $exceptUserId = null): ?int
    {
        if ($this->owner_role_id === null) {
            return null;
        }

        $id = DB::table('model_has_roles')
            ->join('tenant_memberships', function ($join) {
                $join->on('tenant_memberships.user_id', '=', 'model_has_roles.model_id')
                    ->on('tenant_memberships.tenant_id', '=', 'model_has_roles.tenant_id');
            })
            ->where('model_has_roles.tenant_id', $this->id)
            ->where('model_has_roles.role_id', $this->owner_role_id)
            ->where('model_has_roles.model_type', User::class)
            ->whereNull('tenant_memberships.removed_at')
            ->when($exceptUserId !== null, fn ($query) => $query->where('model_has_roles.model_id', '!=', $exceptUserId))
            ->min('model_has_roles.model_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Relación con channels
     */
    public function channels(): HasMany
    {
        return $this->hasMany(Channel::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    public function activeMembers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'tenant_memberships')
            ->wherePivotNull('removed_at')
            ->withPivot(['id', 'branch_id', 'joined_at'])
            ->withTimestamps();
    }

    public function branches(): HasMany
    {
        return $this->hasMany(Branch::class);
    }

    /**
     * Relación con contacts
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /**
     * Relación con conversations
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /**
     * Relación con messages
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    public function automationRules(): HasMany
    {
        return $this->hasMany(AutomationRule::class);
    }

    /**
     * Scope para plan específico (por key)
     */
    public function scopePlan($query, string $key)
    {
        return $query->whereHas('plan', fn ($q) => $q->where('key', $key));
    }

    /**
     * Key del plan actual. Sin plan asignado se trata como 'free'.
     */
    public function planKey(): string
    {
        return $this->plan?->key ?? 'free';
    }

    /**
     * Verificar si es plan free
     */
    public function isFreePlan(): bool
    {
        return $this->planKey() === 'free';
    }

    /**
     * Verificar si es plan pro
     */
    public function isProPlan(): bool
    {
        return $this->planKey() === 'pro';
    }

    /**
     * Verificar si es plan enterprise
     */
    public function isEnterprisePlan(): bool
    {
        return $this->planKey() === 'enterprise';
    }

    /**
     * Trial activo (plan free, con fecha de vencimiento futura).
     */
    public function onTrial(): bool
    {
        return $this->isFreePlan() && $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    /**
     * Trial vencido (plan free, con fecha de vencimiento pasada).
     */
    public function trialExpired(): bool
    {
        return $this->isFreePlan() && $this->trial_ends_at !== null && $this->trial_ends_at->isPast();
    }

    /**
     * Días restantes de trial, o null si no está en trial.
     */
    public function trialDaysLeft(): ?int
    {
        if (! $this->onTrial()) {
            return null;
        }

        return max(0, (int) ceil(now()->diffInHours($this->trial_ends_at, false) / 24));
    }
}

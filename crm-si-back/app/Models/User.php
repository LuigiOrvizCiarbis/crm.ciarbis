<?php

namespace App\Models;

use App\Enums\NotificationType;
use App\Models\Concerns\BelongsToTenant;
use App\Notifications\CustomResetPassword;
use App\Notifications\CustomVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property int|null $tenant_id
 * @property string $name
 * @property string $email
 */
class User extends Authenticatable implements MustVerifyEmail
{
    use BelongsToTenant, HasApiTokens, HasFactory, HasRoles, Notifiable;

    /**
     * Force Spatie to resolve roles/permissions against a single guard regardless
     * of how the user was authenticated (Sanctum vs session). All roles in the
     * application are seeded under this guard.
     */
    protected string $guard_name = 'web';

    /**
     * Defaults aplicados por el accessor `preferences` sobre lo guardado en
     * DB, para que el front nunca reciba claves faltantes.
     */
    public const DEFAULT_PREFERENCES = [
        'locale' => 'es',
        'timezone' => 'America/Argentina/Buenos_Aires',
        'date_format' => 'dd/MM/yyyy',
    ];

    /**
     * Canales elegidos en Chats, uno por workspace: `{ "<tenant_id>": { types, channel_ids } }`.
     * Hacia el front sale sólo el del workspace activo, como `chats_channels`.
     */
    public const CHATS_CHANNELS_BY_WORKSPACE = 'chats_channels_by_workspace';

    /**
     * Vista y filtros de Tareas, uno por workspace: `{ "<tenant_id>": { view, filters } }`.
     * Hacia el front sale sólo el del workspace activo, como `tasks_view` (un mapa con
     * claves numéricas lo renumera JsonResource y el front no lo encontraría).
     */
    public const TASKS_VIEW_BY_WORKSPACE = 'tasks_view_by_workspace';

    protected $fillable = [
        'name',
        'email',
        'password',
        'tenant_id',
        'branch_id',
        'email_verified_at',
        'avatar_path',
        'phone',
        'job_title',
        'preferences',
    ];

    protected ?bool $isTenantOwnerCache = null;

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'preferences' => 'array',
        ];
    }

    /**
     * URL pública del avatar, o null si no tiene. Mismo patrón que
     * MediaAsset::publicUrl().
     */
    public function avatarUrl(): ?string
    {
        if ($this->avatar_path === null) {
            return null;
        }

        $base = config('app.url');

        return rtrim((string) $base, '/').'/storage/'.$this->avatar_path;
    }

    /**
     * Preferencias del usuario con los defaults ya mezclados.
     *
     * @return array<string, mixed>
     */
    public function preferencesWithDefaults(): array
    {
        $stored = $this->preferences ?? [];
        // tenant_id es el workspace de este pedido (ResolveWorkspaceContext lo fija en memoria).
        $chatsChannels = $stored[self::CHATS_CHANNELS_BY_WORKSPACE][$this->tenant_id] ?? null;
        $tasksView = $stored[self::TASKS_VIEW_BY_WORKSPACE][$this->tenant_id] ?? null;
        unset($stored[self::CHATS_CHANNELS_BY_WORKSPACE], $stored[self::TASKS_VIEW_BY_WORKSPACE]);

        return array_merge(
            self::DEFAULT_PREFERENCES,
            $stored,
            $chatsChannels !== null ? ['chats_channels' => $chatsChannels] : [],
            $tasksView !== null ? ['tasks_view' => $tasksView] : [],
            ['notifications' => $this->notificationPreferences()],
        );
    }

    /**
     * Zona horaria elegida por el usuario, o la de la app si la guardada no es
     * un identificador válido.
     */
    public function preferredTimezone(): string
    {
        $timezone = (string) ($this->preferences['timezone'] ?? self::DEFAULT_PREFERENCES['timezone']);

        return in_array($timezone, timezone_identifiers_list(), true) ? $timezone : (string) config('app.timezone');
    }

    /**
     * Preferencias de notificaciones in-app con defaults: todos los tipos
     * activos, sonido sí, notificación del navegador no (requiere permiso).
     * Los chats nuevos con responsable avisan por defecto sólo a quien ve
     * todos los canales (Owner, Admin): se evalúa con el rol actual, así que
     * requiere el team de Spatie del workspace.
     *
     * @return array{types: array<string, bool>, sound: bool, browser: bool}
     */
    public function notificationPreferences(): array
    {
        $stored = $this->preferences['notifications'] ?? [];
        $types = [];
        foreach (NotificationType::cases() as $type) {
            $types[$type->value] = $this->wantsNotification($type);
        }

        return [
            'types' => $types,
            'sound' => (bool) ($stored['sound'] ?? true),
            'browser' => (bool) ($stored['browser'] ?? false),
        ];
    }

    public function wantsNotification(NotificationType $type): bool
    {
        $stored = $this->preferences['notifications']['types'][$type->value] ?? null;
        if ($stored !== null) {
            return (bool) $stored;
        }

        return $type !== NotificationType::CONVERSATION_CREATED || $this->can('conversations.view_any');
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new CustomVerifyEmail);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new CustomResetPassword($token));
    }

    /**
     * Canales tildados para el usuario en Ajustes > Equipo.
     */
    public function channels(): BelongsToMany
    {
        return $this->belongsToMany(Channel::class, 'channel_user')
            ->withTimestamps();
    }

    /** @return list<int> */
    public function accessibleChannelIds(): array
    {
        return $this->channels()->pluck('channels.id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Si ve los chats del canal: todos con conversations.view_any (Owner y
     * Admin), si no sólo los tildados. Mismo criterio que Conversation::scopeVisibleTo.
     */
    public function seesChannel(int $channelId): bool
    {
        return $this->can('conversations.view_any') || in_array($channelId, $this->accessibleChannelIds(), true);
    }

    public function assignedConversations(): HasMany
    {
        return $this->hasMany(Conversation::class, 'assigned_to');
    }

    public function assignedOpportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class, 'assigned_to');
    }

    public function assignedTasks(): HasMany
    {
        return $this->hasMany(Task::class, 'assigned_to');
    }

    public function googleCalendarConnection(): HasOne
    {
        return $this->hasOne(GoogleCalendarConnection::class);
    }

    public function conversations(): BelongsToMany
    {
        return $this->belongsToMany(Conversation::class, 'conversation_user')
            ->withPivot('assigned_by')
            ->withTimestamps();
    }

    public function sentMessages(): HasMany
    {
        return $this->hasMany(Message::class, 'sender_id');
    }

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(TenantMembership::class);
    }

    public function activeMemberships(): HasMany
    {
        return $this->memberships()->whereNull('removed_at');
    }

    public function tenants(): BelongsToMany
    {
        return $this->belongsToMany(Tenant::class, 'tenant_memberships')
            ->wherePivotNull('removed_at')
            ->withPivot(['id', 'branch_id', 'joined_at', 'removed_at'])
            ->withTimestamps();
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function messages(): MorphMany
    {
        return $this->morphMany(Message::class, 'sender');
    }

    public function isTenantOwner(): bool
    {
        if ($this->isTenantOwnerCache !== null) {
            return $this->isTenantOwnerCache;
        }

        $ownerRoleId = $this->tenant?->owner_role_id;

        if ($ownerRoleId === null) {
            return $this->isTenantOwnerCache = false;
        }

        return $this->isTenantOwnerCache = $this->roles()
            ->where('roles.id', $ownerRoleId)
            ->where('roles.tenant_id', $this->tenant_id)
            ->exists();
    }

    public function forgetTenantOwnerCache(): void
    {
        $this->isTenantOwnerCache = null;
    }
}

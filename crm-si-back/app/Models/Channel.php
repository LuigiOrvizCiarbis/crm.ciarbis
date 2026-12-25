<?php

namespace App\Models;

use App\Enums\ChannelType;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasBranch;
use App\Services\Channels\ChannelAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $user_id
 * @property int|null $responsible_user_id
 * @property int|null $whatsapp_config_id
 * @property int|null $instagram_config_id
 * @property int|null $messenger_config_id
 * @property int|null $mail_config_id
 * @property ChannelType $type
 * @property string $name
 * @property string|null $external_id
 * @property string $status
 * @property Carbon|null $disconnected_at
 * @property int|null $disconnected_by
 * @property bool $ai_enabled
 */
class Channel extends Model
{
    use BelongsToTenant;
    use HasBranch;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'user_id',
        'responsible_user_id',
        'handoff_whatsapp_alert_enabled',
        'ai_enabled',
        'whatsapp_config_id',
        'instagram_config_id',
        'messenger_config_id',
        'mail_config_id',
        'type',
        'name',
        'external_id',
        'status',
        'disconnected_at',
        'disconnected_by',
    ];

    protected $casts = [
        'type' => ChannelType::class,
        'disconnected_at' => 'datetime',
        'handoff_whatsapp_alert_enabled' => 'boolean',
        'ai_enabled' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Sin responsable elegido al conectar, queda el owner de la cuenta
        // hasta que se cambie desde Ajustes.
        static::creating(function (Channel $channel) {
            $channel->responsible_user_id ??= Tenant::query()->find($channel->tenant_id)?->ownerUserId() ?? $channel->user_id;
        });

        // Quien conecta el canal y su responsable lo ven desde el primer
        // momento; a todos los que lo ven se les avisa para que su app se
        // suscriba al canal en tiempo real.
        static::created(function (Channel $channel) {
            $channel->users()->syncWithoutDetaching(array_unique([$channel->user_id, $channel->responsible_user_id]));

            $access = app(ChannelAccess::class);
            foreach ($access->viewerIds($channel) as $userId) {
                $access->announce($userId, $channel->tenant_id);
            }
        });
    }

    /**
     * Relación con tenant
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Relación con user (dueño principal)
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Recibe cada chat nuevo del canal y sus derivaciones de la IA.
     */
    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    /**
     * Usuario que desconectó el canal por última vez.
     */
    public function disconnectedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'disconnected_by');
    }

    /**
     * Usuarios que ven el canal (grilla de Ajustes > Equipo). Owner y Admin
     * lo ven aunque no estén acá.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'channel_user')
            ->withTimestamps();
    }

    /**
     * Relación con conversations
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * Relación con WhatsAppConfig (muchos canales pueden compartir una config)
     */
    public function whatsappConfig(): BelongsTo
    {
        return $this->belongsTo(WhatsAppConfig::class);
    }

    /**
     * Relación con InstagramConfig (muchos canales pueden compartir una config)
     */
    public function instagramConfig(): BelongsTo
    {
        return $this->belongsTo(InstagramConfig::class);
    }

    /**
     * Relación con MessengerConfig (canal FACEBOOK / Messenger).
     *
     * Se llama facebookConfig a propósito: el nombre de la relación define la
     * clave del JSON serializado (`facebook_config`), que es la que el front ya
     * consume en data/types.ts y lib/utils/channelHelpers.ts. La FK explícita es
     * necesaria porque el nombre de la relación no coincide con la columna.
     */
    public function facebookConfig(): BelongsTo
    {
        return $this->belongsTo(MessengerConfig::class, 'messenger_config_id');
    }

    /**
     * Relación con MailConfig (muchos canales pueden compartir una config)
     */
    public function mailConfig(): BelongsTo
    {
        return $this->belongsTo(MailConfig::class);
    }

    /**
     * Scope para canales activos
     */
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    /**
     * Scope para canales desconectados
     */
    public function scopeDisconnected($query)
    {
        return $query->where('status', 'disconnected');
    }

    /**
     * Scope por tipo de canal
     */
    public function scopeOfType($query, ChannelType $type)
    {
        return $query->where('type', $type);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('channels.view_any')) {
            return $query;
        }

        return $query->whereIn('channels.id', DB::table('channel_user')->select('channel_id')->where('user_id', $user->id));
    }

    /**
     * Lo que el front necesita después de conectar para pedir el responsable.
     *
     * @return array{id: int, name: string, type: int, created: bool}
     */
    public function connectionPayload(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type->value,
            'created' => $this->wasRecentlyCreated,
        ];
    }

    /**
     * Verificar si el canal está activo
     */
    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Verificar si el canal está desconectado
     */
    public function isDisconnected(): bool
    {
        return $this->status === 'disconnected';
    }

    /**
     * Activar el canal. Limpia la auditoría de una desconexión previa: sin
     * esto, un canal reconectado arrastraría el disconnected_at/by viejo.
     */
    public function activate(): void
    {
        $this->update([
            'status' => 'active',
            'disconnected_at' => null,
            'disconnected_by' => null,
        ]);
    }

    /**
     * Desconectar el canal
     */
    public function disconnect(?User $actor = null): void
    {
        $this->update([
            'status' => 'disconnected',
            'disconnected_at' => now(),
            'disconnected_by' => $actor?->id,
        ]);
    }
}

<?php

namespace App\Models;

use App\Enums\MessageDirection;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasBranch;
use Illuminate\Support\Facades\DB;
use App\Models\Concerns\HasTags;
use App\Services\ConversationReplyState;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $tenant_id
 * @property int $channel_id
 * @property int|null $contact_id
 * @property string $kind
 * @property int|null $assigned_to
 * @property string $status
 * @property bool $manual_unread
 * @property Carbon|null $last_message_at
 * @property string|null $last_message_content
 * @property int|null $pipeline_stage_id
 * @property bool $ai_autoreply_enabled
 * @property string|null $contact_language
 * @property Carbon|null $archived_at
 * @property Carbon|null $awaiting_reply_since
 * @property Carbon|null $last_replied_at
 * @property Carbon|null $last_reply_wait_started_at
 */
class Conversation extends Model
{
    use BelongsToTenant;
    use HasBranch;
    use HasTags;

    protected $fillable = [
        'tenant_id',
        'branch_id',
        'channel_id',
        'contact_id',
        'kind',
        'assigned_to',
        'status',
        'manual_unread',
        'last_message_at',
        'last_message_content',
        'pipeline_stage_id',
        'ai_autoreply_enabled',
        'contact_language',
        'archived_at',
    ];

    protected $appends = ['archived'];

    protected $casts = [
        'manual_unread' => 'boolean',
        'ai_autoreply_enabled' => 'boolean',
        'last_message_at' => 'datetime',
        'archived_at' => 'datetime',
        'awaiting_reply_since' => 'datetime',
        'last_replied_at' => 'datetime',
        'last_reply_wait_started_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // Cada chat nuevo sin asignado nace asignado al responsable de su
        // canal. Cambiar el responsable después no reasigna los existentes.
        static::creating(function (Conversation $conversation) {
            if ($conversation->assigned_to !== null) {
                return;
            }

            $conversation->assigned_to = Channel::withoutGlobalScopes()
                ->whereKey($conversation->channel_id)
                ->value('responsible_user_id');
        });

        // El origen del contacto es el canal por el que entró su primer chat.
        static::created(function (Conversation $conversation) {
            if ($conversation->contact_id === null || $conversation->channel_id === null) {
                return;
            }

            // DB::table y no Eloquent: no debe mover updated_at ("Últ. contacto").
            DB::table('contacts')
                ->where('id', $conversation->contact_id)
                ->whereNull('origin_channel_id')
                ->whereNull('contact_origin_id')
                ->update(['origin_channel_id' => $conversation->channel_id]);
        });
    }

    protected function archived(): Attribute
    {
        return Attribute::make(
            get: fn () => ! is_null($this->archived_at),
        );
    }

    /**
     * Relación con tenant
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Relación con channel
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class);
    }

    /**
     * Relación con contact. Null en conversaciones de grupo (kind='group').
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class);
    }

    /**
     * FK inversa: el grupo de WhatsApp que generó esta conversación, si es
     * de tipo 'group'. Se guarda la relación del lado de WhatsAppGroup
     * (conversation_id unique) para no tocar el $fillable de este modelo.
     */
    public function whatsappGroup(): HasOne
    {
        return $this->hasOne(WhatsAppGroup::class);
    }

    public function adReferrals(): HasMany
    {
        return $this->hasMany(AdReferral::class);
    }

    public function latestAdReferral(): HasOne
    {
        return $this->hasOne(AdReferral::class)->latestOfMany('referred_at');
    }

    public function isGroup(): bool
    {
        return $this->kind === 'group';
    }

    /**
     * El agente de IA contesta sólo si está prendido en la conversación y en
     * su canal. El switch del canal es un corte general (cualquier proveedor)
     * que no pisa el flag de cada chat.
     */
    public function aiAutoreplyActive(): bool
    {
        return $this->ai_autoreply_enabled && $this->channelAiEnabled();
    }

    /**
     * Lee el switch del canal fresco y sin scopes: el BranchScope del usuario
     * puede ocultar el canal (la conversación puede quedar en otra sucursal
     * que su canal) y los chequeos previos a enviar tienen que ver un apagado
     * hecho mientras la IA generaba. channel_id es siempre del mismo tenant.
     */
    public function channelAiEnabled(): bool
    {
        return (bool) Channel::withoutGlobalScopes()->whereKey($this->channel_id)->value('ai_enabled');
    }

    /**
     * Relación con usuario asignado (responsable principal)
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * Relación many-to-many con usuarios asignados/derivados
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'conversation_user')
            ->withPivot('assigned_by')
            ->withTimestamps();
    }

    /**
     * Relación con messages
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class)->withTrashed();
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function opportunities(): HasMany
    {
        return $this->hasMany(Opportunity::class);
    }

    public function humanHandoffs(): HasMany
    {
        return $this->hasMany(HumanHandoff::class);
    }

    public function activeHumanHandoff(): HasOne
    {
        return $this->hasOne(HumanHandoff::class)->whereIn('status', ['pending', 'acknowledged'])->latestOfMany();
    }

    /**
     * Scope para conversaciones abiertas
     */
    public function scopeOpen($query)
    {
        return $query->where('status', 'open');
    }

    /**
     * Scope para conversaciones cerradas
     */
    public function scopeClosed($query)
    {
        return $query->where('status', 'closed');
    }

    /**
     * Scope para conversaciones pendientes
     */
    public function scopePending($query)
    {
        return $query->where('status', 'pending');
    }

    /**
     * Scope para conversaciones asignadas a un usuario
     */
    public function scopeAssignedTo($query, int $userId)
    {
        return $query->where('assigned_to', $userId);
    }

    /**
     * Scope para conversaciones sin asignar
     */
    public function scopeUnassigned($query)
    {
        return $query->whereNull('assigned_to');
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->can('conversations.view_any')) {
            return $query;
        }

        // Sólo los chats de los canales tildados: nadie atiende chats de un
        // canal que no ve (asignarlos exige que vea el canal).
        return $query->whereIn('conversations.channel_id', $user->accessibleChannelIds());
    }

    /**
     * Obtener el último mensaje
     */
    public function lastMessage(): ?Message
    {
        return $this->messages()
            ->withoutTrashed()
            ->latest('created_at')
            ->latest('id')
            ->first();
    }

    public function syncLastMessageSummary(): void
    {
        $lastMessage = $this->lastMessage();

        $this->updateQuietly([
            'last_message_at' => $lastMessage?->created_at,
            'last_message_content' => $lastMessage?->conversationPreviewContent(),
        ]);

        // Mismo punto de paso para cada alta/cambio/borrado de mensaje: estado de Prioritarios/Demorados.
        app(ConversationReplyState::class)->recompute($this);
    }

    /**
     * Asignar a un usuario
     */
    public function assignTo(int $userId): void
    {
        $this->update(['assigned_to' => $userId]);
    }

    /**
     * Desasignar usuario
     */
    public function unassign(): void
    {
        $this->update(['assigned_to' => null]);
    }

    /**
     * Cerrar conversación
     */
    public function close(): void
    {
        $this->update(['status' => 'closed']);
    }

    /**
     * Abrir conversación
     */
    public function open(): void
    {
        $this->update(['status' => 'open']);
    }

    /**
     * Marcar como pendiente
     */
    public function markAsPending(): void
    {
        $this->update(['status' => 'pending']);
    }

    /**
     * Actualizar timestamp del último mensaje
     */
    public function updateLastMessageAt(): void
    {
        $this->update(['last_message_at' => now()]);
    }

    /**
     * Verificar si está abierta
     */
    public function isOpen(): bool
    {
        return $this->status === 'open';
    }

    /**
     * Verificar si está cerrada
     */
    public function isClosed(): bool
    {
        return $this->status === 'closed';
    }

    /**
     * Verificar si está asignada
     */
    public function isAssigned(): bool
    {
        return ! is_null($this->assigned_to);
    }

    public function pipelineStage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class);
    }

    public function scopeArchived(Builder $query): Builder
    {
        return $query->whereNotNull('archived_at');
    }

    public function scopeNotArchived(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function archive(): void
    {
        $this->update(['archived_at' => now()]);
    }

    public function unarchive(): void
    {
        $this->update(['archived_at' => null]);
    }

    /**
     * Meta no avisa cuando el negocio lee un chat en la app nativa (WhatsApp
     * Business/Web en coexistencia, Instagram, Messenger): no hay webhook de
     * lectura del lado del negocio. El único indicio es que responda desde ahí,
     * así que un eco marca leído lo que el contacto había enviado hasta entonces.
     */
    public function markReadByNativeAppReply(\DateTimeInterface $repliedAt): void
    {
        $this->messages()
            ->where('direction', MessageDirection::INBOUND)
            ->whereNull('read_at')
            ->whereRaw('COALESCE(delivered_at, created_at) <= ?', [$repliedAt])
            ->update(['read_at' => $repliedAt]);

        if ($this->manual_unread) {
            $this->update(['manual_unread' => false]);
        }
    }
}

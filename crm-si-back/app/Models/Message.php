<?php

namespace App\Models;

use App\Enums\BroadcastRecipientStatus;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

/**
 * @property ?string $transcript Texto de un audio entrante para la IA; vacío si no se pudo transcribir.
 */
class Message extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'conversation_id',
        'sender_type',
        'sender_id',
        'content',
        'message_type',
        'contacts',
        'interactive',
        'media_url',
        'media_mime_type',
        'media_filename',
        'link_preview_id',
        'direction',
        'sent_from_native_app',
        'external_id',
        'mail_message_id',
        'mail_parent_message_id',
        'delivered_at',
        'read_at',
        'played_at',
        'failed_at',
        'error_message',
        'edited_at',
        'original_content',
        'reply_to_message_id',
        'ai_trace_id',
        'ai_observation_id',
        'template_category',
        'pricing_billable',
        'pricing_category',
        'pricing_model',
        'pricing_type',
    ];

    /**
     * Columnas mínimas para renderizar la cita de un mensaje respondido.
     */
    private const REPLY_PREVIEW_COLUMNS = [
        'id',
        'conversation_id',
        'sender_type',
        'sender_id',
        'direction',
        'sent_from_native_app',
        'message_type',
        'deleted_at',
    ];

    /**
     * Columnas de la cita que se blanquean si el original está borrado: el
     * front sólo muestra "eliminado", y la API no debe seguir exponiendo el
     * texto ni la media de un mensaje que el contacto borró.
     */
    private const REPLY_PREVIEW_REDACTED_COLUMNS = [
        'content',
        'media_url',
        'media_mime_type',
        'media_filename',
    ];

    protected $casts = [
        'sender_type' => SenderType::class,
        'direction' => MessageDirection::class,
        'sent_from_native_app' => 'boolean',
        'pricing_billable' => 'boolean',
        'message_type' => MessageType::class,
        'contacts' => 'array',
        'interactive' => 'array',
        'delivered_at' => 'datetime',
        'read_at' => 'datetime',
        'played_at' => 'datetime',
        'failed_at' => 'datetime',
        'edited_at' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['media_full_url', 'reaction_summary', 'ai_traced'];

    /**
     * Los ids de Langfuse no salen al front ni a los broadcasts: alcanza con
     * saber si el mensaje se puede calificar (ai_traced). Los datos de
     * facturación de Meta tampoco: los usa Métricas › Mensajes y costos.
     */
    protected $hidden = ['ai_trace_id', 'ai_observation_id', 'template_category', 'pricing_billable', 'pricing_category', 'pricing_model', 'pricing_type'];

    public function getMediaFullUrlAttribute(): ?string
    {
        if (! $this->media_url) {
            return null;
        }

        if (str_starts_with($this->media_url, 'http')) {
            return $this->media_url;
        }

        return rtrim(config('app.url'), '/').$this->media_url;
    }

    /**
     * Path dentro del disco 'public' de la media guardada por el CRM
     * (media_url "/storage/messages/..."), o null si está en otro host.
     */
    public function publicDiskPath(): ?string
    {
        $url = (string) $this->media_url;

        return str_starts_with($url, '/storage/') ? substr($url, strlen('/storage/')) : null;
    }

    /**
     * Agregado de reacciones listo para la burbuja. Devuelve null si la
     * relación no está cargada, para no disparar una query por mensaje desde
     * endpoints que no la pidieron (fail-safe: "no se ven reacciones", no N+1).
     *
     * @return list<array{emoji: string, count: int, reactor_user_ids: list<int>}>|null
     */
    public function getReactionSummaryAttribute(): ?array
    {
        if (! $this->relationLoaded('reactions')) {
            return null;
        }

        return MessageReaction::summaryFor($this);
    }

    /** El mensaje lo escribió la IA y tiene trace en Langfuse: se puede calificar. */
    public function getAiTracedAttribute(): bool
    {
        return $this->ai_trace_id !== null;
    }

    /** Valoraciones de operadores sobre esta respuesta de la IA. */
    public function aiFeedback(): HasMany
    {
        return $this->hasMany(AiMessageFeedback::class);
    }

    public function sender(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Relación con tenant
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    /**
     * Relación con conversation
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(MessageTranslation::class);
    }

    public function mailDetails(): HasOne
    {
        return $this->hasOne(MailMessageDetail::class);
    }

    public function mailAttachments(): HasMany
    {
        return $this->hasMany(self::class, 'mail_parent_message_id')->orderBy('id');
    }

    public function mailParent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'mail_parent_message_id');
    }

    public function linkPreview(): BelongsTo
    {
        return $this->belongsTo(LinkPreview::class);
    }

    public function broadcastRecipient(): HasOne
    {
        return $this->hasOne(BroadcastRecipient::class);
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(MessageInteraction::class, 'target_message_id');
    }

    public function reactions(): HasMany
    {
        return $this->hasMany(MessageReaction::class)->orderBy('reacted_at');
    }

    /**
     * Mensaje citado. withTrashed: si el original se borró después, la cita
     * sigue mostrándose como "Este mensaje fue eliminado", sin su contenido.
     */
    public function replyTo(): BelongsTo
    {
        $redacted = array_map(
            fn (string $column) => DB::raw("CASE WHEN deleted_at IS NULL THEN {$column} END AS {$column}"),
            self::REPLY_PREVIEW_REDACTED_COLUMNS,
        );

        return $this->belongsTo(self::class, 'reply_to_message_id')
            ->withTrashed()
            ->select([...self::REPLY_PREVIEW_COLUMNS, ...$redacted]);
    }

    /**
     * Resuelve el id local del mensaje citado a partir del id externo del canal
     * (wamid / mid), o de una lista de alias del mismo mensaje. Acotar por
     * conversación también acota por tenant; un destino que no está en el CRM
     * devuelve null y no se muestra cita.
     *
     * @param  string|list<string>|null  $externalId
     */
    public static function replyTargetIdByExternalId(int $conversationId, string|array|null $externalId): ?int
    {
        $ids = array_values(array_filter((array) $externalId, fn ($id) => is_string($id) && $id !== ''));
        if ($ids === []) {
            return null;
        }

        return self::withTrashed()
            ->where('conversation_id', $conversationId)
            ->whereIn('external_id', $ids)
            ->value('id');
    }

    /**
     * Carga la cita para broadcasts y respuestas de un mensaje recién creado.
     */
    public function loadReplyPreview(): static
    {
        if ($this->reply_to_message_id !== null) {
            $this->load('replyTo');
        }

        return $this;
    }

    /**
     * Scope para mensajes entrantes
     */
    public function scopeInbound($query)
    {
        return $query->where('direction', MessageDirection::INBOUND);
    }

    /**
     * Scope para mensajes salientes
     */
    public function scopeOutbound($query)
    {
        return $query->where('direction', MessageDirection::OUTBOUND);
    }

    /**
     * Scope para mensajes entregados
     */
    public function scopeDelivered($query)
    {
        return $query->whereNotNull('delivered_at');
    }

    /**
     * Scope para mensajes leídos
     */
    public function scopeRead($query)
    {
        return $query->whereNotNull('read_at');
    }

    /**
     * Marcar mensaje como entregado
     */
    public function markAsDelivered(): void
    {
        $this->update(['delivered_at' => now()]);
    }

    /**
     * Marcar mensaje como leído
     */
    public function markAsRead(): void
    {
        $this->update(['read_at' => now()]);
    }

    /**
     * Marcar un mensaje de voz como reproducido. Meta lo reporta solo la primera
     * vez, así que no tiene sentido volver a escribirlo si ya está seteado.
     */
    public function markAsPlayed(): void
    {
        $this->update(['played_at' => now()]);
    }

    /**
     * Marcar mensaje como fallido, guardando el error reportado por el canal.
     */
    public function markAsFailed(?string $error = null): void
    {
        $this->update([
            'failed_at' => now(),
            'error_message' => $error,
        ]);

        $recipient = $this->broadcastRecipient()->with('campaign')->first();
        if ($recipient) {
            $recipient->update([
                'status' => BroadcastRecipientStatus::Failed,
                'error' => $error,
            ]);
            $recipient->campaign->refreshDeliveryStatus();
        }
    }

    /**
     * Verificar si el mensaje falló al enviarse
     */
    public function isFailed(): bool
    {
        return ! is_null($this->failed_at);
    }

    /**
     * Verificar si el mensaje fue entregado
     */
    public function isDelivered(): bool
    {
        return ! is_null($this->delivered_at);
    }

    /**
     * Verificar si el mensaje fue leído
     */
    public function isRead(): bool
    {
        return ! is_null($this->read_at);
    }

    /**
     * Verificar si el mensaje de voz fue reproducido
     */
    public function isPlayed(): bool
    {
        return ! is_null($this->played_at);
    }

    public function isEdited(): bool
    {
        return ! is_null($this->edited_at);
    }

    public function conversationPreviewContent(): string
    {
        return match ($this->message_type) {
            MessageType::Image => '📷 '.($this->content ?: 'Imagen'),
            MessageType::Sticker => '🏷️ Sticker',
            MessageType::Video => '🎥 '.($this->content ?: 'Video'),
            MessageType::Audio => '🎵 Audio',
            MessageType::Document => '📄 '.($this->content ?: $this->media_filename ?: 'Documento'),
            MessageType::Contacts => '👤 '.($this->content ?: 'Contactos compartidos'),
            default => $this->content ?? '',
        };
    }
}

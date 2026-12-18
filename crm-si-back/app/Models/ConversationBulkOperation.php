<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una acción en lote sobre muchos chats que corre en un job. Guarda el avance
 * para mostrarlo (y retomarlo tras recargar) y deja registro de quién la hizo.
 */
class ConversationBulkOperation extends Model
{
    use BelongsToTenant;

    public const ACTIVE_STATUSES = ['queued', 'processing'];

    /** Sin avance en este tiempo la operación se da por perdida; procesando, se actualiza en cada tramo. */
    public const STALE_AFTER_MINUTES = 15;

    protected $fillable = [
        'tenant_id', 'user_id', 'action', 'params', 'target', 'status', 'total',
        'processed', 'state', 'result', 'error', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'target' => 'array',
            'state' => 'array',
            'result' => 'array',
            'total' => 'integer',
            'processed' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', self::ACTIVE_STATUSES);
    }

    /**
     * Las operaciones del usuario que dejaron de avanzar (el job se perdió o el
     * worker murió) pasan a fallidas: si no, bloquearían para siempre sus
     * próximas acciones grandes. Un job que aparezca tarde ya no las toma.
     */
    public static function expireStale(int $userId): void
    {
        static::query()
            ->where('user_id', $userId)
            ->active()
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update([
                'status' => 'failed',
                'error' => 'La acción dejó de avanzar y se canceló.',
                'finished_at' => now(),
            ]);
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return [
            'id' => $this->id,
            'tenant_id' => $this->tenant_id,
            'action' => $this->action,
            // Lo que el front necesita para el resultado (p. ej. archivar o desarchivar).
            'params' => $this->params,
            'status' => $this->status,
            'total' => $this->total,
            'processed' => $this->processed,
            'result' => $this->result,
            'error' => $this->error,
        ];
    }
}

<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Cambió qué canales ve el usuario (grilla de permisos o cambio de rol): el
 * front recarga canales, bandeja y contadores sin volver a iniciar sesión.
 */
class ChannelAccessChanged implements ShouldBroadcastNow
{
    public function __construct(
        public int $userId,
        public int $tenantId,
    ) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel('App.Models.User.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'channel-access.changed';
    }

    public function broadcastWith(): array
    {
        return ['tenant_id' => $this->tenantId];
    }
}

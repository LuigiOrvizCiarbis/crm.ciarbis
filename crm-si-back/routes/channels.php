<?php

use App\Models\BroadcastCampaign;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('App.Models.User.{id}', function ($user, $id) {
    return (int) $user->id === (int) $id;
});

// Mismo criterio que abrir el chat: sólo quien ve su canal escucha sus mensajes.
Broadcast::channel('conversations.{conversationId}', function (User $user, $conversationId) {
    $conversation = Conversation::find($conversationId);

    return $conversation !== null && $user->can('view', $conversation);
});

Broadcast::channel('messages.{messageId}', function (User $user, int $messageId) {
    return $user->id === Message::findOrNew($messageId)->user_id;
});

// Sólo eventos sin datos de chats (p. ej. fin de importación de historial).
Broadcast::channel('tenant.{tenantId}', function (User $user, int $tenantId) {
    return (int) $user->tenant_id === $tenantId;
});

// Mensajes y cambios de chats de un canal: sólo quien ve ese canal.
Broadcast::channel('tenant.{tenantId}.channel.{channelId}', function (User $user, int $tenantId, int $channelId) {
    return (int) $user->tenant_id === $tenantId && $user->seesChannel($channelId);
});

Broadcast::channel('broadcasts.{campaignId}', function (User $user, int $campaignId) {
    return $user->can('templates.view')
        && (int) $user->tenant_id === (int) BroadcastCampaign::withoutGlobalScopes()->whereKey($campaignId)->value('tenant_id');
});

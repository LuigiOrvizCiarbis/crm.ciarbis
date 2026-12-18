<?php

namespace App\Enums;

enum NotificationType: string
{
    case MESSAGE_RECEIVED = 'message.received';
    case CONVERSATION_ASSIGNED = 'conversation.assigned';
    case CONVERSATION_UNASSIGNED = 'conversation.unassigned';
    /** Primer mensaje de un chat nuevo, para quien lo ve sin ser el asignado (opcional). */
    case CONVERSATION_CREATED = 'conversation.created';
    case CHANNEL_RESPONSIBLE_ASSIGNED = 'channel.responsible_assigned';
    case CHANNEL_CHATS_HANDED_OVER = 'channel.chats_handed_over';
    case HANDOFF_REQUESTED = 'handoff.requested';
    case TASK_ASSIGNED = 'task.assigned';
    case IMPORT_COMPLETED = 'import.completed';
    case IMPORT_FAILED = 'import.failed';
    case CHANNEL_TOKEN_INVALID = 'channel.token_invalid';
    case TRIAL_EXPIRING = 'trial.expiring';
    case SCHEDULED_MESSAGE_FAILED = 'scheduled_message.failed';
    case LEAD_STAGE_SUGGESTED = 'lead.stage_suggested';
    case LEAD_STAGE_CHANGED = 'lead.stage_changed';
    case ZONAPROP_FOUND = 'zonaprop.found';
    case ZONAPROP_FAILED = 'zonaprop.failed';

    /**
     * Obtener todos los valores posibles
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}

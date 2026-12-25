<?php

namespace App\Services\Notifications;

use App\Enums\ChannelType;
use App\Enums\NotificationType;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\HumanHandoff;
use App\Models\LeadQualification;
use App\Models\Opportunity;
use App\Models\ProductImport;
use App\Models\ScheduledMessage;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\ZonaPropConfig;
use Illuminate\Support\Collection;

/**
 * Traduce eventos de negocio a notificaciones in-app. Concentra la forma de
 * `data` de cada tipo: el front arma el texto con i18n a partir de estos campos.
 */
class DomainNotifier
{
    public function __construct(
        private NotificationService $notifications,
        private NotificationRecipients $recipients,
    ) {}

    /**
     * @param  list<int>  $addedUserIds
     * @param  list<int>  $removedUserIds
     */
    public function conversationAssignmentChanged(Conversation $conversation, array $addedUserIds, array $removedUserIds, ?User $actor): void
    {
        $data = [
            'conversation_id' => $conversation->id,
            'contact_name' => $conversation->contact?->name ?? $conversation->contact?->phone,
            'actor_name' => $actor?->name,
            'url' => '/chats?chat='.$conversation->id,
        ];

        $this->notifications->notify(
            $this->recipients->users($conversation->tenant_id, $addedUserIds),
            $conversation->tenant_id,
            NotificationType::CONVERSATION_ASSIGNED,
            $data,
            exceptUserId: $actor?->id,
        );

        $this->notifications->notify(
            $this->recipients->users($conversation->tenant_id, $removedUserIds),
            $conversation->tenant_id,
            NotificationType::CONVERSATION_UNASSIGNED,
            $data,
            exceptUserId: $actor?->id,
        );
    }

    /**
     * Le llega al responsable del chat y al del canal; si ninguno puede verla,
     * a todos los que pueden verla. Una derivación nunca queda sin avisar.
     */
    public function handoffRequested(HumanHandoff $handoff, Conversation $conversation): void
    {
        $channelResponsibleId = $conversation->channel?->responsible_user_id;

        $this->notifications->notify(
            $this->recipients->forConversation($conversation, $channelResponsibleId !== null ? [(int) $channelResponsibleId] : []),
            $handoff->tenant_id,
            NotificationType::HANDOFF_REQUESTED,
            [
                'conversation_id' => $conversation->id,
                'handoff_id' => $handoff->id,
                'contact_name' => $conversation->contact?->name ?? $conversation->contact?->phone,
                'reason' => $handoff->reason,
                'summary' => $handoff->summary,
                'url' => '/chats?chat='.$conversation->id,
            ],
            'handoff:'.$handoff->id,
        );
    }

    /** Quien pasa a ser responsable de un canal: desde ahora recibe sus chats nuevos. */
    public function channelResponsibleAssigned(Channel $channel, ?User $actor): void
    {
        if ($channel->responsible_user_id === null) {
            return;
        }

        $this->notifications->notify(
            $this->recipients->users($channel->tenant_id, [(int) $channel->responsible_user_id]),
            $channel->tenant_id,
            NotificationType::CHANNEL_RESPONSIBLE_ASSIGNED,
            [
                'channel_id' => $channel->id,
                'channel_name' => $channel->name,
                'actor_name' => $actor?->name,
                'url' => '/chats',
            ],
            exceptUserId: $actor?->id,
        );
    }

    /** Al responsable le pasaron los chats abiertos de alguien que dejó de ver el canal. */
    public function channelChatsHandedOver(Channel $channel, int $count, ?User $actor): void
    {
        if ($channel->responsible_user_id === null) {
            return;
        }

        $this->notifications->notify(
            $this->recipients->users($channel->tenant_id, [(int) $channel->responsible_user_id]),
            $channel->tenant_id,
            NotificationType::CHANNEL_CHATS_HANDED_OVER,
            [
                'channel_id' => $channel->id,
                'channel_name' => $channel->name,
                'count' => $count,
                'url' => '/chats',
            ],
            exceptUserId: $actor?->id,
        );
    }

    public function taskAssigned(Task $task, ?User $actor): void
    {
        if ($task->assigned_to === null) {
            return;
        }

        $this->notifications->notify(
            $this->recipients->users($task->tenant_id, [(int) $task->assigned_to]),
            $task->tenant_id,
            NotificationType::TASK_ASSIGNED,
            [
                'task_id' => $task->id,
                'task_name' => $task->name,
                'deadline' => $task->deadline?->toIso8601String(),
                'actor_name' => $actor?->name,
                'url' => '/tareas',
            ],
            exceptUserId: $actor?->id,
        );
    }

    public function importFinished(ProductImport $import): void
    {
        if ($import->requested_by === null || ! in_array($import->status, ['completed', 'failed'], true)) {
            return;
        }

        $this->notifications->notify(
            $this->recipients->users($import->tenant_id, [(int) $import->requested_by]),
            $import->tenant_id,
            $import->status === 'completed' ? NotificationType::IMPORT_COMPLETED : NotificationType::IMPORT_FAILED,
            [
                'import_id' => $import->id,
                'resource' => $import->resource,
                'filename' => $import->original_filename,
                'result' => $import->status === 'completed' ? $import->result : null,
                'url' => $import->resource === 'contacts' ? '/contactos' : '/catalogo',
            ],
        );
    }

    /**
     * La búsqueda de ZonaProp encontró la inmobiliaria y espera confirmación.
     * Solo a quien la inició: es quien está esperando la respuesta.
     */
    public function zonaPropFound(ZonaPropConfig $config): void
    {
        if ($config->sync_requested_by === null) {
            return;
        }

        $this->notifications->notify(
            $this->recipients->users($config->tenant_id, [$config->sync_requested_by]),
            $config->tenant_id,
            NotificationType::ZONAPROP_FOUND,
            [
                'publisher_name' => $config->preview['publisher_name'] ?? null,
                'total' => $config->preview['total'] ?? null,
                'url' => '/configuracion/integraciones#zonaprop',
            ],
        );
    }

    /**
     * La búsqueda de ZonaProp que inició la persona no encontró nada o falló.
     */
    public function zonaPropFailed(ZonaPropConfig $config, string $error): void
    {
        if ($config->sync_requested_by === null) {
            return;
        }

        $this->notifications->notify(
            $this->recipients->users($config->tenant_id, [$config->sync_requested_by]),
            $config->tenant_id,
            NotificationType::ZONAPROP_FAILED,
            ['error' => $error, 'url' => '/configuracion/integraciones#zonaprop'],
        );
    }

    public function channelTokenInvalid(Channel $channel): void
    {
        $recipients = $this->recipients->owners($channel->tenant_id)
            ->merge($channel->user_id ? $this->recipients->users($channel->tenant_id, [(int) $channel->user_id]) : []);

        $this->notifications->notify(
            $recipients,
            $channel->tenant_id,
            NotificationType::CHANNEL_TOKEN_INVALID,
            [
                'channel_id' => $channel->id,
                'channel_name' => $channel->name,
                'channel_type' => $channel->type instanceof ChannelType ? $channel->type->value : $channel->type,
                'url' => '/configuracion/canales',
            ],
            'channel:'.$channel->id.':token',
        );
    }

    public function trialExpiring(Tenant $tenant, int $daysLeft): void
    {
        $this->notifications->notify(
            $this->recipients->owners($tenant->id),
            $tenant->id,
            NotificationType::TRIAL_EXPIRING,
            [
                'days_left' => $daysLeft,
                'trial_ends_at' => $tenant->trial_ends_at?->toIso8601String(),
                'url' => '/pricing',
            ],
            'trial:'.$tenant->id.':'.$daysLeft,
        );
    }

    public function scheduledMessageFailed(ScheduledMessage $scheduledMessage, Conversation $conversation): void
    {
        $this->notifications->notify(
            $this->recipients->users($scheduledMessage->tenant_id, [(int) $scheduledMessage->user_id]),
            $scheduledMessage->tenant_id,
            NotificationType::SCHEDULED_MESSAGE_FAILED,
            [
                'conversation_id' => $conversation->id,
                'scheduled_message_id' => $scheduledMessage->id,
                'contact_name' => $conversation->contact?->name ?? $conversation->contact?->phone,
                'error_message' => $scheduledMessage->error_message,
                'url' => '/chats?chat='.$conversation->id,
            ],
        );
    }

    /**
     * El cliente respondió y salieron los mensajes que el vendedor había dejado
     * en cola fuera de las 24 h. Un aviso por autor y chat.
     *
     * @param  list<int>  $authorIds
     */
    public function scheduledMessagesReleased(Conversation $conversation, array $authorIds, int $count): void
    {
        if ($authorIds === []) {
            return;
        }

        $this->notifications->notify(
            $this->recipients->users($conversation->tenant_id, $authorIds),
            $conversation->tenant_id,
            NotificationType::SCHEDULED_MESSAGE_RELEASED,
            [
                'conversation_id' => $conversation->id,
                'contact_name' => $conversation->contact?->name ?? $conversation->contact?->phone,
                'count' => $count,
                'url' => '/chats?chat='.$conversation->id,
            ],
            'released:'.$conversation->id,
        );
    }

    /** Recordatorio de una tarea que vence pronto o ya venció (una vez por vencimiento). */
    public function taskDeadlineReminder(Task $task, bool $overdue): void
    {
        if ($task->assigned_to === null || $task->deadline === null) {
            return;
        }

        $type = $overdue ? NotificationType::TASK_OVERDUE : NotificationType::TASK_DUE_SOON;
        $this->notifications->notifyOnce(
            $this->recipients->users($task->tenant_id, [(int) $task->assigned_to]),
            $task->tenant_id,
            $type,
            [
                'task_id' => $task->id,
                'task_name' => $task->name,
                'deadline' => $task->deadline->toIso8601String(),
                'url' => '/tareas?tarea='.$task->id,
            ],
            $type->value.':'.$task->id.':'.$task->deadline->timestamp,
        );
    }

    /**
     * Cumpleaños de hoy: a quienes atienden al contacto (chats u oportunidades
     * asignados); si nadie lo atiende, a los owners.
     *
     * @param  list<int>  $userIds
     */
    public function contactBirthday(int $tenantId, int $contactId, string $contactName, ?int $conversationId, array $userIds, string $date): void
    {
        $recipients = $userIds === [] ? $this->recipients->owners($tenantId) : $this->recipients->users($tenantId, $userIds);

        $this->notifications->notifyOnce(
            $recipients,
            $tenantId,
            NotificationType::CONTACT_BIRTHDAY,
            [
                'contact_id' => $contactId,
                'contact_name' => $contactName,
                'conversation_id' => $conversationId,
                'url' => $conversationId ? '/chats?chat='.$conversationId : '/contactos?search='.rawurlencode($contactName),
            ],
            'birthday:'.$contactId.':'.$date,
        );
    }

    /** La IA propone mover un lead y necesita que alguien acepte o rechace. */
    public function leadStageSuggested(LeadQualification $qualification, Opportunity $opportunity): void
    {
        $this->notifyLeadStage(NotificationType::LEAD_STAGE_SUGGESTED, $qualification, $opportunity);
    }

    /** La IA movió un lead hacia o desde una etapa de pérdida: el vendedor tiene que enterarse. */
    public function leadStageChanged(LeadQualification $qualification, Opportunity $opportunity): void
    {
        $this->notifyLeadStage(NotificationType::LEAD_STAGE_CHANGED, $qualification, $opportunity);
    }

    private function notifyLeadStage(NotificationType $type, LeadQualification $qualification, Opportunity $opportunity): void
    {
        // `outcome` también: la sugerencia se emite después con esta misma relación y el front lo necesita para pedir el monto.
        $qualification->loadMissing(['fromStage:id,name', 'toStage:id,name,outcome']);

        $this->notifications->notify(
            $this->leadRecipients($opportunity),
            $opportunity->tenant_id,
            $type,
            [
                'opportunity_id' => $opportunity->id,
                'lead_qualification_id' => $qualification->id,
                'contact_name' => $opportunity->contact?->name ?? $opportunity->contact?->phone,
                'from_stage' => $qualification->fromStage?->name,
                'to_stage' => $qualification->toStage?->name,
                'reason' => $qualification->reason,
                'url' => $opportunity->conversation_id ? '/chats?chat='.$opportunity->conversation_id : '/oportunidades',
            ],
            'lead-stage:'.$opportunity->id,
        );
    }

    /** El dueño de la oportunidad; si no tiene, quien atiende el chat; si tampoco, los owners. */
    private function leadRecipients(Opportunity $opportunity): Collection
    {
        if ($opportunity->assigned_to !== null) {
            $assigned = $this->recipients->users($opportunity->tenant_id, [(int) $opportunity->assigned_to]);
            if ($assigned->isNotEmpty()) {
                return $assigned;
            }
        }

        return $opportunity->conversation
            ? $this->recipients->forConversation($opportunity->conversation)
            : $this->recipients->owners($opportunity->tenant_id);
    }
}

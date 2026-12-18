<?php

namespace App\Services\ConversationBulk\Actions;

use App\Jobs\SendBroadcastMessageJob;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Rules\TemplateHeaderMediaLinks;
use App\Services\ConversationBulk\ConversationBulkTarget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Difusión: envía una plantilla de WhatsApp aprobada a varias conversaciones.
 * Despacha un job por conversación escalonado (~20 msg/s) para no exceder el
 * throughput de Meta; el ritmo sigue entre tramos y jobs.
 */
class BroadcastAction extends BaseBulkAction
{
    private const MILLISECONDS_BETWEEN_MESSAGES = 50;

    private ?WhatsAppTemplate $template = null;

    public function successKey(): string
    {
        return 'queued';
    }

    public function rules(User $user): array
    {
        return [
            'template_id' => ['required', 'integer', 'exists:whatsapp_templates,id'],
            'components' => ['nullable', 'array', new TemplateHeaderMediaLinks],
        ];
    }

    /**
     * Una difusión opera sobre UN solo número de WhatsApp: las plantillas son
     * por número. El front ya lo garantiza; esto es defensa server-side.
     */
    public function precheck(User $user, ConversationBulkTarget $target, Builder $conversations, int $count, array $params): ?string
    {
        // Mismo criterio que la policy sendMessage (la sucursal ya la filtra el
        // BranchScope): sin permiso no se encola nada, y el número único se
        // mira sólo entre los chats a los que el usuario puede enviar.
        if (! $user->can('conversations.send_message')) {
            return 'No hay conversaciones autorizadas para enviar la difusión.';
        }

        $configIds = Channel::query()
            ->whereIn('id', $this->recipients(clone $conversations)->visibleTo($user)->select('conversations.channel_id'))
            ->distinct()
            ->pluck('whatsapp_config_id');

        if ($configIds->isEmpty()) {
            return 'No hay conversaciones autorizadas para enviar la difusión.';
        }

        if ($configIds->count() !== 1 || $configIds->first() === null) {
            return 'Todas las conversaciones deben pertenecer al mismo canal de WhatsApp.';
        }

        $template = $this->template($params);
        if (! $template->status->isApproved() || (int) $template->whatsapp_config_id !== (int) $configIds->first()) {
            return 'La plantilla debe estar aprobada y pertenecer al canal seleccionado.';
        }

        return null;
    }

    public function prepare(Builder $conversations): void
    {
        $conversations->with(['channel:id,whatsapp_config_id', 'contact:id,blocked_at']);
    }

    public function apply(User $user, Collection $conversations, array $params, array &$state): int
    {
        $template = $this->template($params);
        $recipients = $conversations
            ->filter(fn (Conversation $conversation) => $this->isRecipient($conversation, $template))
            ->filter(fn (Conversation $conversation) => $user->can('sendMessage', $conversation))
            ->values();

        $state['started_at'] ??= now()->getTimestampMs();
        $startedAt = Carbon::createFromTimestampMs($state['started_at']);
        foreach ($recipients as $index => $conversation) {
            $sendAt = $startedAt->copy()->addMilliseconds(($state['ok'] + $index) * self::MILLISECONDS_BETWEEN_MESSAGES);

            SendBroadcastMessageJob::dispatch(
                $conversation->id,
                $template->id,
                $params['components'] ?? [],
                $user->id,
                $user->tenant_id,
            )->delay($sendAt->max(now()));
        }

        return $recipients->count();
    }

    /**
     * Las difusiones son 1:1 por contacto: un grupo no tiene sentido acá (y Meta
     * no reporta métricas de plantilla en grupos), y un contacto bloqueado no recibe.
     */
    private function recipients(Builder $conversations): Builder
    {
        return $conversations
            ->where('conversations.kind', 'direct')
            ->whereDoesntHave('contact', fn ($query) => $query->whereNotNull('blocked_at'));
    }

    /** Un chat que llegó de otro número después del chequeo previo cuenta como fallido. */
    private function isRecipient(Conversation $conversation, WhatsAppTemplate $template): bool
    {
        return ! $conversation->isGroup()
            && $conversation->contact?->blocked_at === null
            && (int) $conversation->channel?->whatsapp_config_id === (int) $template->whatsapp_config_id;
    }

    /** @param  array<string, mixed>  $params */
    private function template(array $params): WhatsAppTemplate
    {
        return $this->template ??= WhatsAppTemplate::query()->findOrFail($params['template_id']);
    }
}

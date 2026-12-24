<?php

namespace App\Services;

use App\Enums\ChannelType;
use App\Enums\ScheduledMessageStatus;
use App\Enums\TemplateStatus;
use App\Jobs\ReleaseAwaitingRepliesJob;
use App\Models\Channel;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ScheduledMessage;
use App\Models\User;
use App\Models\WhatsAppTemplate;
use App\Support\GreetingTemplates;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Escribirle a un cliente de WhatsApp fuera de las 24 h sin saber de plantillas:
 *
 * 1. El vendedor escribe como siempre.
 * 2. El CRM manda un saludo aprobado según la hora del tenant (o la plantilla
 *    que el vendedor eligió entre las sugerencias).
 * 3. Lo que escribió queda "pendiente, sale cuando responda" (ScheduledMessage
 *    AwaitingReply). El primer mensaje entrante lo libera (ReleaseAwaitingRepliesJob).
 *
 * Mientras haya pendientes no se repite el saludo: el siguiente mensaje sólo
 * se suma a la cola.
 */
class OutsideWindowService
{
    /** Variables que el CRM completa solo en una plantilla sugerida. */
    private const AUTO_PARAMS = ['nombre', 'vendedor', 'empresa', 'telefono'];

    private const MAX_SUGGESTIONS = 6;

    public function __construct(
        private MessagingWindowService $messagingWindow,
        private WhatsAppTemplateService $templates,
        private ScheduledMessageService $scheduledMessages,
    ) {}

    /** Chat individual de WhatsApp con la ventana de 24 h cerrada. */
    public function applies(Conversation $conversation): bool
    {
        return $conversation->channel?->type === ChannelType::WHATSAPP
            && ! $conversation->isGroup()
            && ! $this->messagingWindow->isOpen($conversation);
    }

    /**
     * Lo que el composer necesita para el aviso amable.
     *
     * @return array<string, mixed>
     */
    public function status(Conversation $conversation, User $user): array
    {
        $applies = $this->applies($conversation);
        $configId = $conversation->channel?->whatsapp_config_id;
        $greeting = $applies ? $this->greetingFor($conversation) : null;

        return [
            'applies' => $applies,
            'channel_id' => $conversation->channel_id,
            'greeting' => $greeting ? $this->describe($greeting, $conversation, $user) : null,
            'greeting_state' => $applies ? $this->greetingState($configId) : null,
            'can_request_greeting' => $applies && $configId !== null && $this->canRequestGreeting($user),
            'opener_sent' => $applies && $this->hasAwaitingReplies($conversation),
            'suggestions' => $applies
                ? $this->suggestions($conversation)->map(fn (WhatsAppTemplate $template) => $this->describe($template, $conversation, $user))->values()->all()
                : [],
        ];
    }

    /**
     * Manda el saludo (si todavía no salió) y deja el mensaje en cola.
     *
     * @param  array{type: string, content?: ?string, voice?: bool, template_id?: ?int}  $data
     * @return array{scheduled: ScheduledMessage, opener: ?Message}
     *
     * @throws InvalidArgumentException con un texto listo para mostrar
     */
    public function queue(Conversation $conversation, User $user, array $data, ?UploadedFile $file): array
    {
        return $this->withConversationLock($conversation, function () use ($conversation, $user, $data, $file) {
            $this->assertApplies($conversation);
            $opener = $this->openerTemplate($conversation, $data['template_id'] ?? null);
            $scheduled = $this->scheduledMessages->queueUntilReply($conversation, $user, $data, $file);

            return ['scheduled' => $scheduled, 'opener' => $this->sendOpenerOrRollback($conversation, $user, $opener, $scheduled)];
        });
    }

    /**
     * Reenvío fuera de las 24 h: el mismo saludo y la misma cola.
     *
     * @return array{scheduled: ScheduledMessage, opener: ?Message}
     */
    public function queueStored(Conversation $conversation, User $user, string $type, ?string $content, ?string $mediaPath, ?string $mediaMime): array
    {
        return $this->withConversationLock($conversation, function () use ($conversation, $user, $type, $content, $mediaPath, $mediaMime) {
            $this->assertApplies($conversation);
            $opener = $this->openerTemplate($conversation, null);
            $scheduled = $this->scheduledMessages->queueStoredUntilReply($conversation, $user, $type, $content, $mediaPath, $mediaMime);

            return ['scheduled' => $scheduled, 'opener' => $this->sendOpenerOrRollback($conversation, $user, $opener, $scheduled)];
        });
    }

    /** Si al chat se le puede escribir con saludo + cola (lo usa el reenvío). */
    public function canQueue(Conversation $conversation): bool
    {
        return $this->applies($conversation)
            && ($this->hasAwaitingReplies($conversation) || $this->greetingFor($conversation) !== null);
    }

    /**
     * El primer entrante abre la ventana: los pendientes pasan a la cola de
     * envío en orden. Update condicional por id: dos entrantes seguidos (o el
     * barrido del dispatcher) no liberan dos veces el mismo mensaje.
     *
     * @return list<int> ids liberados
     */
    public function release(int $conversationId): array
    {
        $ids = ScheduledMessage::withoutGlobalScopes()
            ->where('conversation_id', $conversationId)
            ->where('status', ScheduledMessageStatus::AwaitingReply)
            ->orderBy('id')
            ->pluck('id');

        $released = [];
        foreach ($ids as $id) {
            $claimed = ScheduledMessage::withoutGlobalScopes()
                ->whereKey($id)
                ->where('status', ScheduledMessageStatus::AwaitingReply)
                ->update(['status' => ScheduledMessageStatus::Queued, 'queued_at' => now()->utc()]);
            if ($claimed === 1) {
                $released[] = (int) $id;
            }
        }

        return $released;
    }

    /** Lo llama MessageObserver con cada entrante de un contacto. */
    public function onInbound(Message $message): void
    {
        $waiting = ScheduledMessage::withoutGlobalScopes()
            ->where('conversation_id', $message->conversation_id)
            ->where('status', ScheduledMessageStatus::AwaitingReply)
            ->exists();

        if ($waiting) {
            ReleaseAwaitingRepliesJob::dispatch((int) $message->conversation_id)->afterCommit();
        }
    }

    /**
     * Owner/admin: da de alta en Meta los saludos que falten en la cuenta de
     * WhatsApp del canal. Los rechazados se vuelven a mandar a revisión.
     *
     * @return list<array{name: string, status: string, error?: string}>
     */
    public function requestGreetings(Channel $channel): array
    {
        $config = $channel->whatsappConfig;
        if ($channel->type !== ChannelType::WHATSAPP || $config === null) {
            throw new InvalidArgumentException('El saludo sólo se da de alta en canales de WhatsApp conectados.');
        }

        try {
            $this->templates->syncTemplates($config, (int) $channel->tenant_id);
        } catch (\Throwable $e) {
            // Sin sync igual se intenta crear: si ya existía, Meta lo dice y se informa.
            Log::warning('No se pudieron sincronizar las plantillas antes de pedir el saludo', ['channel_id' => $channel->id, 'error' => $e->getMessage()]);
        }

        $results = [];
        foreach (GreetingTemplates::DEFINITIONS as $key => $definition) {
            $existing = WhatsAppTemplate::withoutGlobalScopes()
                ->where('whatsapp_config_id', $config->id)
                ->where('name', $definition['name'])
                ->where('language', GreetingTemplates::LANGUAGE)
                ->first();

            try {
                $template = match (true) {
                    $existing === null => $this->templates->createTemplate($config, (int) $channel->tenant_id, [
                        'name' => $definition['name'],
                        'language' => GreetingTemplates::LANGUAGE,
                        'category' => GreetingTemplates::CATEGORY,
                        'components' => GreetingTemplates::components($key),
                    ]),
                    $existing->status === TemplateStatus::Rejected => $this->templates->editTemplate($config, $existing, [
                        'components' => GreetingTemplates::components($key),
                        'category' => GreetingTemplates::CATEGORY,
                    ]),
                    default => $existing,
                };
                $results[] = ['name' => $definition['name'], 'status' => $template->status?->value ?? 'PENDING'];
            } catch (\Throwable $e) {
                report($e);
                $results[] = ['name' => $definition['name'], 'status' => 'ERROR', 'error' => $e->getMessage()];
            }
        }

        return $results;
    }

    public function canRequestGreeting(User $user): bool
    {
        return $user->isTenantOwner() || $user->can('templates.create');
    }

    /** Saludo aprobado del turno actual del tenant; si no está, el general. */
    public function greetingFor(Conversation $conversation): ?WhatsAppTemplate
    {
        $configId = $conversation->channel?->whatsapp_config_id;
        if ($configId === null) {
            return null;
        }

        $turn = GreetingTemplates::turnFor($this->localNow($conversation));
        $preferred = [GreetingTemplates::DEFINITIONS[$turn]['name'], GreetingTemplates::DEFINITIONS[GreetingTemplates::GENERAL]['name']];

        $approved = WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_config_id', $configId)
            ->whereIn('name', $preferred)
            ->approved()
            ->get()
            ->keyBy('name');

        foreach ($preferred as $name) {
            if ($approved->has($name)) {
                return $approved->get($name);
            }
        }

        return null;
    }

    /**
     * Plantillas aprobadas que cargó marketing y que el CRM puede completar solo
     * (sin variables o sólo con nombre, vendedor, empresa o teléfono).
     *
     * @return Collection<int, WhatsAppTemplate>
     */
    public function suggestions(Conversation $conversation): Collection
    {
        $configId = $conversation->channel?->whatsapp_config_id;
        if ($configId === null) {
            return collect();
        }

        return WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_config_id', $configId)
            ->whereNotIn('name', GreetingTemplates::names())
            ->approved()
            ->orderBy('name')
            ->get()
            ->filter(fn (WhatsAppTemplate $template) => $this->isAutoFillable($template))
            ->take(self::MAX_SUGGESTIONS)
            ->values();
    }

    public function suggestionLabel(WhatsAppTemplate $template): string
    {
        return GreetingTemplates::labelFor($template->name)
            ?? Str::ucfirst(trim((string) preg_replace('/[_\s]+/', ' ', $template->name)));
    }

    private function isAutoFillable(WhatsAppTemplate $template): bool
    {
        if ($template->headerMediaFormat() !== null && $template->defaultHeaderAsset() === null) {
            return false;
        }

        foreach ($template->components ?? [] as $component) {
            $type = strtoupper($component['type'] ?? '');
            if ($type === 'HEADER' && str_contains((string) ($component['text'] ?? ''), '{{')) {
                return false;
            }
            if ($type === 'BUTTONS') {
                foreach ($component['buttons'] ?? [] as $button) {
                    if (str_contains((string) ($button['url'] ?? ''), '{{')) {
                        return false;
                    }
                }
            }
        }

        foreach ($template->expectedBodyParameters() as $param) {
            if (! in_array($param, self::AUTO_PARAMS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{id: int, name: string, label: string, preview: string, category: ?string}
     */
    private function describe(WhatsAppTemplate $template, Conversation $conversation, User $user): array
    {
        $values = $this->paramValues($template, $conversation, $user);
        $body = collect($template->components ?? [])->first(fn ($c) => strtoupper($c['type'] ?? '') === 'BODY');
        $preview = (string) preg_replace_callback('/\{\{\s*([a-z0-9_]+)\s*\}\}/', fn ($m) => $values[$m[1]] ?? $m[0], (string) ($body['text'] ?? ''));

        return [
            'id' => $template->id,
            'name' => $template->name,
            'label' => $this->suggestionLabel($template),
            'preview' => $preview,
            'category' => $template->category instanceof \BackedEnum ? $template->category->value : $template->category,
        ];
    }

    /** @return array<string, string> */
    private function paramValues(WhatsAppTemplate $template, Conversation $conversation, User $user): array
    {
        $contactName = $conversation->contact?->name;

        return [
            'nombre' => GreetingTemplates::isGreeting($template->name)
                ? GreetingTemplates::firstName($contactName)
                : ((string) $contactName ?: GreetingTemplates::NAME_FALLBACK),
            'vendedor' => (string) $user->name,
            'empresa' => (string) ($conversation->tenant?->name ?? ''),
            'telefono' => (string) ($conversation->contact?->phone ?? ''),
        ];
    }

    private function openerTemplate(Conversation $conversation, ?int $templateId): ?WhatsAppTemplate
    {
        if ($this->hasAwaitingReplies($conversation)) {
            return null; // El saludo ya salió: este mensaje sólo se suma a la cola.
        }

        if ($templateId !== null) {
            $template = $this->suggestions($conversation)->firstWhere('id', $templateId)
                ?? (($greeting = $this->greetingFor($conversation))?->id === $templateId ? $greeting : null);
            if ($template === null) {
                throw new InvalidArgumentException('Esa plantilla no está disponible para este chat.');
            }

            return $template;
        }

        return $this->greetingFor($conversation) ?? throw new InvalidArgumentException($this->missingGreetingMessage($conversation));
    }

    private function sendOpenerOrRollback(Conversation $conversation, User $user, ?WhatsAppTemplate $opener, ScheduledMessage $scheduled): ?Message
    {
        if ($opener === null) {
            return null;
        }

        try {
            return $this->templates->sendTemplateMessage($conversation, $opener, $this->openerComponents($opener, $conversation, $user), $user);
        } catch (\Throwable $e) {
            // Sin saludo el cliente nunca responde: el mensaje no se deja colgado.
            ScheduledMessage::withoutGlobalScopes()->whereKey($scheduled->id)->delete();
            $scheduled->deleteMedia();
            Log::warning('No se pudo enviar el saludo fuera de las 24 h', [
                'conversation_id' => $conversation->id,
                'template_id' => $opener->id,
                'error' => $e->getMessage(),
            ]);
            if ($e instanceof InvalidArgumentException || $e instanceof \App\Exceptions\ContactBlockedException) {
                throw $e;
            }

            throw new InvalidArgumentException('WhatsApp no aceptó el saludo. Probá de nuevo en un rato o revisá la conexión del canal.');
        }
    }

    /** @return list<array<string, mixed>> */
    private function openerComponents(WhatsAppTemplate $template, Conversation $conversation, User $user): array
    {
        $params = $template->expectedBodyParameters();
        if ($params === []) {
            return [];
        }

        $values = $this->paramValues($template, $conversation, $user);
        $named = ! ctype_digit((string) $params[0]);

        return [[
            'type' => 'body',
            'parameters' => array_map(fn (string $param) => array_filter([
                'type' => 'text',
                'parameter_name' => $named ? $param : null,
                'text' => $values[$param] ?? GreetingTemplates::NAME_FALLBACK,
            ], fn ($value) => $value !== null), $params),
        ]];
    }

    private function greetingState(?int $configId): string
    {
        if ($configId === null) {
            return 'missing';
        }

        $statuses = WhatsAppTemplate::withoutGlobalScopes()
            ->where('whatsapp_config_id', $configId)
            ->whereIn('name', GreetingTemplates::names())
            ->pluck('status')
            ->map(fn ($status) => $status instanceof TemplateStatus ? $status : TemplateStatus::tryFrom((string) $status));

        return match (true) {
            $statuses->contains(TemplateStatus::Approved) => 'ready',
            $statuses->contains(TemplateStatus::Pending), $statuses->contains(TemplateStatus::InAppeal) => 'pending_review',
            // Rechazado, pausado o deshabilitado: hay que volver a mandarlo.
            $statuses->isNotEmpty() => 'rejected',
            default => 'missing',
        };
    }

    private function missingGreetingMessage(Conversation $conversation): string
    {
        return match ($this->greetingState($conversation->channel?->whatsapp_config_id)) {
            'pending_review' => 'El saludo para retomar la charla todavía está en revisión de WhatsApp. Cuando lo aprueben vas a poder escribirle.',
            'rejected' => 'WhatsApp rechazó el saludo para retomar la charla. Pedile al owner o a un admin que lo vuelva a enviar.',
            default => 'Este número todavía no tiene el saludo para retomar la charla. Pedile al owner o a un admin que lo envíe a aprobar.',
        };
    }

    private function hasAwaitingReplies(Conversation $conversation): bool
    {
        return ScheduledMessage::withoutGlobalScopes()
            ->where('conversation_id', $conversation->id)
            ->where('status', ScheduledMessageStatus::AwaitingReply)
            ->exists();
    }

    private function assertApplies(Conversation $conversation): void
    {
        if (! $this->applies($conversation)) {
            throw new InvalidArgumentException('Este chat está dentro de las 24 h: el mensaje se puede mandar directo.');
        }
    }

    private function localNow(Conversation $conversation): CarbonImmutable
    {
        $timezone = $conversation->tenant?->timezone ?: config('app.timezone');

        try {
            return CarbonImmutable::now($timezone);
        } catch (\Throwable) {
            return CarbonImmutable::now(config('app.timezone'));
        }
    }

    /**
     * Un doble clic (o dos pestañas) no manda dos saludos: el segundo espera y
     * encuentra el pendiente del primero.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withConversationLock(Conversation $conversation, callable $callback): mixed
    {
        try {
            return Cache::lock("outside-window:conversation:{$conversation->id}", 30)->block(10, $callback);
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('Se está enviando otro mensaje a este chat. Probá de nuevo en unos segundos.');
        }
    }
}

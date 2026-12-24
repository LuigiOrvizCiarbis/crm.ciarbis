<?php

namespace App\Http\Controllers\Api;

use App\Enums\ChannelType;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\WhatsAppTemplate;
use App\Rules\TemplateHeaderMediaLinks;
use App\Services\MessageForwarder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Chats › Reenviar un mensaje o archivo a uno o varios chats.
 *
 * - POST messages/{message}/forward/check: sin enviar nada, dice por cada chat
 *   si se puede, si necesita plantilla (WhatsApp fuera de las 24 h) y, si no se
 *   puede, por qué (formato, permisos, Instagram/Messenger fuera de ventana…).
 * - POST messages/{message}/forward: reenvía; a los chats fuera de las 24 h les
 *   manda la plantilla elegida para su canal (templates[]). Responde 200 con el
 *   resultado de cada chat (los que fallan no frenan a los otros).
 */
class MessageForwardController extends Controller
{
    public function __construct(private MessageForwarder $forwarder) {}

    public function check(Request $request, Message $message): JsonResponse
    {
        [$source, $targets, $missing] = $this->resolve($request, $message);
        $sourceProblem = $this->forwarder->sourceProblem($source);

        $results = $targets->map(function (Conversation $target) use ($source, $sourceProblem, $request) {
            $status = $sourceProblem !== null
                ? ['problem' => $sourceProblem, 'needs_template' => false, 'outside_window' => false, 'queued' => false]
                : $this->forwarder->targetStatus($source, $target, $request->user());

            return [
                'conversation_id' => $target->id,
                'ok' => $status['problem'] === null,
                'error' => $status['problem'],
                // Fuera de las 24 h de WhatsApp: va el saludo y el mensaje sale cuando responda
                // (queued); sin saludo aprobado, con una plantilla de este canal (needs_template).
                'needs_template' => $status['needs_template'],
                'queued' => $status['queued'],
                'outside_window' => $status['outside_window'],
                'channel_id' => $target->channel_id,
            ];
        })->values()->all();

        return response()->json(['data' => [
            'source_error' => $sourceProblem,
            'results' => array_merge($results, $missing),
        ]]);
    }

    public function store(Request $request, Message $message): JsonResponse
    {
        [$source, $targets, $missing] = $this->resolve($request, $message);
        if (($problem = $this->forwarder->sourceProblem($source)) !== null) {
            return response()->json(['message' => $problem], 422);
        }

        $templates = $this->resolveTemplates($request, $targets);

        $results = array_map(fn (array $result) => match (true) {
            isset($result['message']) => ['conversation_id' => $result['conversation_id'], 'ok' => true, 'via' => $result['via'] ?? 'forward', 'message_id' => $result['message']->id],
            isset($result['scheduled_message']) => ['conversation_id' => $result['conversation_id'], 'ok' => true, 'via' => 'queued', 'scheduled_message_id' => $result['scheduled_message']->id],
            default => $result,
        },$this->forwarder->forward($source, $targets, $request->user(), $templates));

        return response()->json(['data' => ['results' => array_merge($results, $missing)]]);
    }

    /**
     * Plantillas elegidas para los chats de WhatsApp fuera de las 24 h, una por canal.
     * Cada una tiene que estar aprobada y ser de la cuenta de WhatsApp de ese canal.
     *
     * @param  \Illuminate\Support\Collection<int, Conversation>  $targets
     * @return array<int, array{template: WhatsAppTemplate, components: array<int, mixed>}>
     */
    private function resolveTemplates(Request $request, $targets): array
    {
        $data = $request->validate([
            'templates' => 'sometimes|array|max:'.MessageForwarder::MAX_TARGETS,
            'templates.*.channel_id' => 'required|integer|distinct',
            'templates.*.template_id' => 'required|integer',
            'templates.*.components' => ['nullable', 'array', new TemplateHeaderMediaLinks],
            'templates.*.components.*.type' => 'sometimes|string',
            'templates.*.components.*.parameters' => 'sometimes|array',
        ]);
        if (empty($data['templates'])) {
            return [];
        }

        $channels = $targets->pluck('channel', 'channel_id')->filter();
        $resolved = [];
        foreach ($data['templates'] as $i => $choice) {
            $channel = $channels->get((int) $choice['channel_id']);
            $template = $channel ? WhatsAppTemplate::query()->find($choice['template_id']) : null;

            if ($channel === null || $channel->type !== ChannelType::WHATSAPP
                || $template === null || $template->whatsapp_config_id !== $channel->whatsapp_config_id) {
                throw ValidationException::withMessages(["templates.{$i}.template_id" => 'La plantilla no es de la cuenta de WhatsApp de esos chats.']);
            }
            if (! $template->status->isApproved()) {
                throw ValidationException::withMessages(["templates.{$i}.template_id" => "La plantilla «{$template->name}» no está aprobada."]);
            }

            $resolved[(int) $choice['channel_id']] = ['template' => $template, 'components' => $choice['components'] ?? []];
        }

        return $resolved;
    }

    /**
     * @return array{0: Message, 1: \Illuminate\Support\Collection<int, Conversation>, 2: list<array{conversation_id: int, ok: false, error: string}>}
     */
    private function resolve(Request $request, Message $message): array
    {
        $this->authorize('view', $message);

        $data = $request->validate([
            'conversation_ids' => 'required|array|min:1|max:'.MessageForwarder::MAX_TARGETS,
            'conversation_ids.*' => 'integer|distinct',
        ]);
        $ids = array_map('intval', $data['conversation_ids']);

        $targets = Conversation::query()
            ->visibleTo($request->user())
            ->with(['channel.whatsappConfig', 'channel.instagramConfig', 'channel.facebookConfig', 'channel.mailConfig', 'contact'])
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (Conversation $conversation) => array_search($conversation->id, $ids, true))
            ->values();

        $found = $targets->pluck('id')->all();
        $missing = array_values(array_map(
            fn (int $id) => ['conversation_id' => $id, 'ok' => false, 'error' => 'El chat no existe o no lo podés ver.'],
            array_diff($ids, $found),
        ));

        return [$message, $targets, $missing];
    }
}

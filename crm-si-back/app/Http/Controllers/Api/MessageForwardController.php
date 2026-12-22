<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\MessageForwarder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Chats › Reenviar un mensaje o archivo a uno o varios chats.
 *
 * - POST messages/{message}/forward/check: sin enviar nada, dice por cada chat
 *   si se puede y, si no, por qué (ventana de 24 h, formato, permisos…).
 * - POST messages/{message}/forward: reenvía; responde 200 con el resultado de
 *   cada chat (los que fallan no frenan a los otros).
 */
class MessageForwardController extends Controller
{
    public function __construct(private MessageForwarder $forwarder) {}

    public function check(Request $request, Message $message): JsonResponse
    {
        [$source, $targets, $missing] = $this->resolve($request, $message);
        $sourceProblem = $this->forwarder->sourceProblem($source);

        $results = $targets->map(fn (Conversation $target) => [
            'conversation_id' => $target->id,
            'ok' => ($problem = $sourceProblem ?? $this->forwarder->targetProblem($source, $target, $request->user())) === null,
            'error' => $problem,
        ])->values()->all();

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

        $results = array_map(fn (array $result) => isset($result['message'])
            ? ['conversation_id' => $result['conversation_id'], 'ok' => true, 'message_id' => $result['message']->id]
            : $result, $this->forwarder->forward($source, $targets, $request->user()));

        return response()->json(['data' => ['results' => array_merge($results, $missing)]]);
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

<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MetaApiException;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Services\GifService;
use App\Services\OutboundMessageSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class GifController extends Controller
{
    public function __construct(private GifService $gifs) {}

    /**
     * Qué ofrece el composer: el front oculta GIF sin key y muestra Sticker y
     * GIF solo en los canales que los admiten.
     */
    public function features(): JsonResponse
    {
        return response()->json(['data' => [
            'gifs' => GifService::enabled(),
            'gif_channels' => GifService::enabled() ? ['whatsapp', 'instagram', 'facebook'] : [],
            'sticker_channels' => ['whatsapp'],
        ]]);
    }

    public function search(Request $request): JsonResponse
    {
        if (! GifService::enabled()) {
            return response()->json(['message' => 'GIFs no configurados.', 'error_code' => 'gifs_disabled'], 404);
        }

        try {
            $results = $this->gifs->search((string) $request->query('q', ''), (int) $request->query('offset', 0));
        } catch (\RuntimeException $e) {
            Log::warning('GifController: búsqueda falló', ['error' => $e->getMessage()]);

            return response()->json(['message' => 'No se pudo buscar en GIPHY.', 'error_code' => 'gif_search_failed'], 502);
        }

        return response()->json(['data' => $results]);
    }

    public function send(Request $request, Conversation $conversation, OutboundMessageSender $sender): JsonResponse
    {
        $this->authorize('sendMessage', $conversation);
        $validated = $request->validate([
            'gif_id' => ['required', 'string', 'max:64'],
            'reply_to_message_id' => ['nullable', 'integer'],
        ]);

        $replyTo = isset($validated['reply_to_message_id'])
            ? Message::where('conversation_id', $conversation->id)->whereKey($validated['reply_to_message_id'])->first()
            : null;

        try {
            $message = $this->gifs->send($conversation, $request->user(), $validated['gif_id'], $sender, $replyTo);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => 'gif_unsupported'], 422);
        } catch (MetaApiException $e) {
            return response()->json(['message' => $e->userMessage(), 'error_code' => 'meta_error'], 422);
        } catch (\RuntimeException $e) {
            Log::error('GifController: error enviando GIF', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'No se pudo enviar el GIF.', 'error_code' => 'send_failed'], 502);
        }

        return response()->json(['data' => $message->fresh()], 201);
    }
}

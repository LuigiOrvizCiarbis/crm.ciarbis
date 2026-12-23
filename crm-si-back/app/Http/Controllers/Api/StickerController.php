<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\MetaApiException;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Sticker;
use App\Services\OutboundMessageSender;
use App\Services\StickerLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Biblioteca de stickers del workspace (V5.23): listar con búsqueda,
 * renombrar, subir un .webp, borrar y mandar a un chat de WhatsApp.
 */
class StickerController extends Controller
{
    public function __construct(private StickerLibrary $library) {}

    public function index(Request $request): JsonResponse
    {
        $query = Sticker::query();
        $search = trim((string) $request->query('q', ''));
        if ($search !== '') {
            // Sin distinguir mayúsculas (en Postgres LIKE sí distingue): "holis" encuentra "Holis".
            $query->whereRaw('LOWER(name) LIKE ?', ['%'.str_replace(['%', '_'], ['\%', '\_'], mb_strtolower($search)).'%']);
        }

        $stickers = $query
            ->orderByRaw('last_used_at IS NULL')
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return response()->json(['data' => $stickers->map->payload()->values()]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'file' => ['required', 'file', 'max:500'],
            'name' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $sticker = $this->library->upload($request->user()->tenant_id, $validated['file'], $validated['name'] ?? null);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => 'invalid_sticker'], 422);
        }

        return response()->json(['data' => $sticker->payload()], 201);
    }

    public function update(Request $request, Sticker $sticker): JsonResponse
    {
        $validated = $request->validate(['name' => ['nullable', 'string', 'max:80']]);
        $name = isset($validated['name']) ? trim($validated['name']) : null;
        $sticker->update(['name' => $name === '' ? null : $name]);

        return response()->json(['data' => $sticker->payload()]);
    }

    public function destroy(Sticker $sticker): JsonResponse
    {
        $sticker->delete();

        return response()->json(['data' => null]);
    }

    public function send(Request $request, Conversation $conversation, Sticker $sticker, OutboundMessageSender $sender): JsonResponse
    {
        $this->authorize('sendMessage', $conversation);
        $validated = $request->validate(['reply_to_message_id' => ['nullable', 'integer']]);

        if (! StickerLibrary::channelSupports($conversation->channel?->type)) {
            return response()->json(['message' => 'Este canal no admite stickers.', 'error_code' => 'stickers_unsupported'], 422);
        }

        $replyTo = isset($validated['reply_to_message_id'])
            ? Message::where('conversation_id', $conversation->id)->whereKey($validated['reply_to_message_id'])->first()
            : null;

        try {
            $message = $this->library->send($sticker, $conversation, $request->user(), $sender, $replyTo);
        } catch (MetaApiException $e) {
            return response()->json(['message' => $e->userMessage(), 'error_code' => 'meta_error'], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => 'stickers_unsupported'], 422);
        } catch (\RuntimeException $e) {
            Log::error('StickerController: error enviando sticker', ['conversation_id' => $conversation->id, 'error' => $e->getMessage()]);

            return response()->json(['message' => 'No se pudo enviar el sticker.', 'error_code' => 'send_failed'], 502);
        }

        return response()->json(['data' => $message->fresh()], 201);
    }
}

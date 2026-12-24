<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ContactBlockedException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ScheduledMessageResource;
use App\Models\Channel;
use App\Models\Conversation;
use App\Services\OutsideWindowService;
use App\Services\ScheduledMessageService;
use App\Support\OutboundDocument;
use App\Support\OutboundVideo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Chats › escribir fuera de las 24 h de WhatsApp: estado del aviso, enviar
 * (saludo + mensaje en cola) y, para owner/admin, mandar a aprobar el saludo.
 */
class OutsideWindowController extends Controller
{
    public function __construct(private OutsideWindowService $outsideWindow) {}

    public function show(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        return response()->json(['data' => $this->outsideWindow->status($conversation->loadMissing(['channel', 'contact', 'tenant']), $request->user())]);
    }

    public function store(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('sendMessage', $conversation);

        $data = $request->validate([
            'type' => ['required', 'string', 'in:text,image,audio,document,video'],
            'content' => ['required_if:type,text', 'nullable', 'string', 'max:'.ScheduledMessageService::MAX_CONTENT_LENGTH],
            'image' => ['required_if:type,image', 'image', 'max:10240'],
            'audio' => ['required_if:type,audio', 'file', 'mimetypes:'.implode(',', MessageController::ALLOWED_AUDIO_MIMES), 'max:16384'],
            'document' => ['required_if:type,document', 'file', 'extensions:'.implode(',', array_keys(OutboundDocument::MIME_BY_EXTENSION)), 'max:'.OutboundDocument::MAX_KILOBYTES],
            'video' => ['required_if:type,video', 'file', 'mimetypes:'.implode(',', OutboundVideo::MIMES), 'max:'.OutboundVideo::MAX_KILOBYTES],
            'voice' => ['sometimes', 'boolean'],
            'template_id' => ['sometimes', 'nullable', 'integer'],
        ], [
            'content.required_if' => 'Escribí el mensaje.',
            'audio.mimetypes' => 'Este formato de audio no es compatible. Probá grabar de nuevo o adjuntar un MP3, OGG o M4A.',
            'document.extensions' => 'Formato no admitido. Adjuntá un CSV, Excel, PDF o PowerPoint.',
            'video.mimetypes' => 'Formato de video no admitido. Usá MP4.',
        ]);
        $file = $data['type'] === 'text' ? null : $request->file($data['type']);

        try {
            $result = $this->outsideWindow->queue($conversation->loadMissing(['channel', 'contact', 'tenant']), $request->user(), $data, $file);
        } catch (ContactBlockedException $e) {
            return response()->json(['message' => $e->getMessage() ?: 'El contacto está bloqueado.'], 422);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'data' => (new ScheduledMessageResource($result['scheduled']->loadMissing('user')))->resolve(),
            'opener' => $result['opener'],
        ], 201);
    }

    public function requestGreetings(Request $request, Channel $channel): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && $channel->visibleTo($user)->whereKey($channel->id)->exists(), 403);
        abort_unless($this->outsideWindow->canRequestGreeting($user), 403, 'Sólo el owner o un admin pueden enviar el saludo a aprobar.');

        try {
            $results = $this->outsideWindow->requestGreetings($channel->loadMissing('whatsappConfig'));
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $failed = array_values(array_filter($results, fn (array $result) => $result['status'] === 'ERROR'));
        if (count($failed) === count($results)) {
            return response()->json(['message' => 'WhatsApp no aceptó el saludo: '.($failed[0]['error'] ?? 'probá de nuevo más tarde.'), 'data' => $results], 422);
        }

        return response()->json(['data' => $results]);
    }
}

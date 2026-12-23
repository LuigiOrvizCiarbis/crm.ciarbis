<?php

namespace App\Services\Ai;

use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Exceptions\TranslationException;
use App\Models\AiConfig;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Note;
use Illuminate\Support\Facades\Cache;

/**
 * "Resumen de conversación" (V5.23): un resumen corto del chat con la IA del
 * tenant (su propia key, modelo económico de traducción). Se guarda en caché
 * por último mensaje: volver a pedirlo sin mensajes nuevos no gasta otra
 * llamada. El tope por minuto lo pone la ruta (throttle:ai-drafts).
 */
class ConversationSummaryService
{
    private const MAX_MESSAGES = 80;

    private const MAX_CHARS = 14000;

    private const MAX_TOKENS = 500;

    private const SYSTEM_PROMPT = 'Sos un asistente de un CRM de ventas. Resumí la conversación entre el negocio y el cliente en español rioplatense, '
        .'en 4 secciones cortas con estos títulos exactos, cada una en una línea que empiece con el título y dos puntos: '
        .'"Quién es", "Qué busca", "En qué quedó", "Próximos pasos". Máximo 2 oraciones por sección. '
        .'Usá solo lo que dice la conversación; si algo no aparece, escribí "Sin datos". No inventes, no saludes, no uses markdown.';

    public function __construct(private TenantAiProviderFactory $providers) {}

    /**
     * @return array{summary: string, generated_at: string, cached: bool, message_count: int}
     */
    public function summarize(Conversation $conversation, bool $refresh = false): array
    {
        $config = AiConfig::withoutGlobalScopes()->where('tenant_id', $conversation->tenant_id)->first();
        $provider = $config ? $this->providers->make($config) : null;
        if (! $config || ! $provider) {
            throw new TranslationException('Configurá una API key de IA en Configuración → IA para usar el resumen.', 'ai_not_configured', 422);
        }

        $model = (string) config("services.ai.translation_models.{$config->provider->value}");
        if ($model === '') {
            throw new TranslationException('No hay un modelo configurado para el resumen.', 'model_not_configured', 422);
        }

        $messages = $conversation->messages()
            ->withoutTrashed()
            ->latest('created_at')
            ->latest('id')
            ->limit(self::MAX_MESSAGES)
            ->get()
            ->reverse()
            ->values();

        if ($messages->isEmpty()) {
            throw new TranslationException('Todavía no hay mensajes para resumir.', 'empty_conversation', 422);
        }

        $cacheKey = 'conversation-summary:'.$conversation->id.':'.$messages->last()->id;
        if (! $refresh && ($cached = Cache::get($cacheKey))) {
            return [...$cached, 'cached' => true];
        }

        $transcript = $this->transcript($conversation, $messages->all());
        $text = $provider->summarize($transcript, self::SYSTEM_PROMPT, $model, self::MAX_TOKENS);
        if (! is_string($text) || trim($text) === '') {
            throw new TranslationException('No se pudo generar el resumen. Intentá de nuevo.', 'summary_failed', 502);
        }

        $result = [
            'summary' => trim($text),
            'generated_at' => now()->toIso8601String(),
            'message_count' => $messages->count(),
        ];
        Cache::put($cacheKey, $result, now()->addDay());

        return [...$result, 'cached' => false];
    }

    /**
     * Transcripción compacta, del final hacia atrás hasta MAX_CHARS: lo más
     * reciente es lo que define "en qué quedó".
     *
     * @param  array<int, Message>  $messages
     */
    private function transcript(Conversation $conversation, array $messages): string
    {
        $contact = trim((string) ($conversation->contact?->name ?? '')) ?: 'Cliente';
        $lines = [];
        foreach ($messages as $message) {
            $who = $message->direction === MessageDirection::INBOUND ? $contact : 'Negocio';
            $lines[] = '['.$message->created_at?->format('d/m H:i').'] '.$who.': '.$this->messageText($message);
        }

        $notes = Note::withoutGlobalScopes()
            ->where('conversation_id', $conversation->id)
            ->latest('id')
            ->limit(10)
            ->pluck('body')
            ->map(fn ($body) => 'Nota interna del equipo: '.trim((string) $body))
            ->all();

        $out = [];
        $length = 0;
        foreach (array_reverse([...$lines, ...$notes]) as $line) {
            $length += mb_strlen($line) + 1;
            if ($length > self::MAX_CHARS) {
                break;
            }
            array_unshift($out, $line);
        }

        return "Contacto: {$contact}\n\n".implode("\n", $out);
    }

    private function messageText(Message $message): string
    {
        $content = trim((string) $message->content);

        return match ($message->message_type) {
            MessageType::Text => $content,
            MessageType::Image => '[imagen]'.($content !== '' ? ' '.$content : ''),
            MessageType::Sticker => '[sticker]',
            MessageType::Audio => '[audio]',
            MessageType::Video => '[video]'.($content !== '' ? ' '.$content : ''),
            MessageType::Document => '[documento]'.($content !== '' ? ' '.$content : ''),
            default => $content !== '' ? $content : '['.$message->message_type?->value.']',
        };
    }
}

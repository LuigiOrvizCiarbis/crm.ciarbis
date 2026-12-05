<?php

namespace App\Services\Ai\PromptOptimization;

use App\Enums\AiInterventionReason;
use App\Enums\MessageDirection;
use App\Enums\SenderType;
use App\Models\Message;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfuseScores;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Junta la evidencia para optimizar el prompt de un tenant: sus respuestas
 * de IA recientes (de la base, con el scope del tenant) y las señales que
 * Langfuse tiene de cada una (pedidas solo por las trazas de esas respuestas).
 */
final class PromptOptimizationEvidence
{
    /** Respuestas con alguna señal necesarias para que las sugerencias tengan base. */
    public const MIN_REPLIES_WITH_SIGNALS = 20;

    public const WINDOW_DAYS = 30;

    private const MAX_REPLIES = 500;

    private const COUNT_CACHE_MINUTES = 10;

    private const MAX_NEGATIVE = 25;

    private const MAX_POSITIVE = 5;

    private const MESSAGES_BEFORE = 8;

    private const MESSAGES_AFTER = 4;

    private const MESSAGE_CHARS = 400;

    private const COMMENT_CHARS = 300;

    private const SCORE_NAMES = [
        LangfuseNames::USER_FEEDBACK,
        LangfuseNames::FEEDBACK_REASON,
        LangfuseNames::INTERVENTION_REASON,
        LangfuseNames::OPERATOR_INTERVENED,
        LangfuseNames::BOT_DISABLED,
        LangfuseNames::HANDOFF,
        LangfuseNames::CONVERSATION_OUTCOME,
    ];

    public function __construct(private readonly LangfuseScores $scores) {}

    /** Cacheado: lo muestra la pantalla de configuración en cada visita. */
    public function countRepliesWithSignals(int $tenantId): int
    {
        return Cache::remember(
            'prompt-optimization:replies-with-signals:'.$tenantId,
            now()->addMinutes(self::COUNT_CACHE_MINUTES),
            fn () => count($this->repliesWithSignals($tenantId)),
        );
    }

    /**
     * Respuestas de los últimos días con alguna señal, la más reciente primero.
     *
     * @return list<ReplyEvidence>
     */
    public function repliesWithSignals(int $tenantId): array
    {
        // Una traza puede dejar más de un mensaje: la evidencia es el último.
        $replies = Message::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('direction', MessageDirection::OUTBOUND)
            ->where('sender_type', SenderType::SYSTEM)
            ->whereNotNull('ai_trace_id')
            ->whereNull('deleted_at')
            ->where('created_at', '>=', now()->subDays(self::WINDOW_DAYS))
            ->latest('id')
            ->limit(self::MAX_REPLIES)
            ->get(['id', 'conversation_id', 'ai_trace_id'])
            ->unique('ai_trace_id');

        $scores = $this->scores->forTraces($replies->pluck('ai_trace_id')->all(), self::SCORE_NAMES);

        $evidence = [];
        foreach ($replies as $reply) {
            $item = $this->describe($reply, $scores[$reply->ai_trace_id] ?? []);
            if ($item !== null) {
                $evidence[] = $item;
            }
        }

        return $evidence;
    }

    /**
     * Las que van al optimizador: problemas (primero los que el operador
     * explicó) y algunas buenas como contraste.
     *
     * @param  list<ReplyEvidence>  $evidence
     * @return list<ReplyEvidence>
     */
    public function select(array $evidence): array
    {
        $negative = array_values(array_filter($evidence, fn (ReplyEvidence $item) => $item->negative));
        // usort es estable: dentro de cada grupo se mantiene el orden por fecha.
        usort($negative, fn (ReplyEvidence $a, ReplyEvidence $b) => $b->explicit <=> $a->explicit);
        $positive = array_filter($evidence, fn (ReplyEvidence $item) => ! $item->negative);

        return [
            ...array_slice($negative, 0, self::MAX_NEGATIVE),
            ...array_slice(array_values($positive), 0, self::MAX_POSITIVE),
        ];
    }

    /**
     * La conversación alrededor de la respuesta: lo que llevó a ella y lo que
     * pasó después (ahí suele estar la corrección del operador).
     */
    public function transcript(int $tenantId, ReplyEvidence $reply): string
    {
        $messages = fn () => Message::withoutGlobalScopes()
            ->where('tenant_id', $tenantId)
            ->where('conversation_id', $reply->conversationId)
            ->whereNull('deleted_at');

        $before = $messages()->where('id', '<=', $reply->messageId)->latest('id')->limit(self::MESSAGES_BEFORE)->get()->reverse();
        $after = $messages()->where('id', '>', $reply->messageId)->oldest('id')->limit(self::MESSAGES_AFTER)->get();

        return $before->concat($after)
            ->map(fn (Message $message) => $this->line($message, $message->id === $reply->messageId))
            ->implode("\n");
    }

    /**
     * @param  list<array{name: string, value: mixed, comment: ?string}>  $scores
     */
    private function describe(Message $reply, array $scores): ?ReplyEvidence
    {
        $signals = [];
        $negative = false;
        $explicit = false;

        foreach ($scores as $score) {
            $value = $score['value'];
            $isTrue = in_array($value, [true, 1, 1.0, '1', 'true'], true);
            $comment = filled($score['comment']) ? ' Comentario del operador: "'.$this->clean((string) $score['comment'], self::COMMENT_CHARS).'"' : '';

            switch ($score['name']) {
                case LangfuseNames::USER_FEEDBACK:
                    $signals[] = $isTrue ? 'Un operador la calificó como buena (👍).' : 'Un operador la calificó como mala (👎).';
                    $negative = $negative || ! $isTrue;
                    $explicit = $explicit || ! $isTrue;
                    break;
                case LangfuseNames::FEEDBACK_REASON:
                case LangfuseNames::INTERVENTION_REASON:
                    $reason = AiInterventionReason::tryFrom((string) $value);
                    if ($reason === null) {
                        break;
                    }
                    $signals[] = ($score['name'] === LangfuseNames::FEEDBACK_REASON
                        ? 'Qué salió mal, según el operador que la calificó con 👎: '
                        : 'Un operador tomó la conversación. Motivo: ').$reason->description().'.'.$comment;
                    $negative = $explicit = true;
                    break;
                case LangfuseNames::OPERATOR_INTERVENED:
                    if ($isTrue) {
                        $signals[] = 'Un operador escribió poco después de esta respuesta.';
                        $negative = true;
                    }
                    break;
                case LangfuseNames::BOT_DISABLED:
                    if ($isTrue) {
                        $signals[] = 'Un operador apagó el bot poco después de esta respuesta.';
                        $negative = true;
                    }
                    break;
                case LangfuseNames::HANDOFF:
                    if ($isTrue) {
                        $signals[] = 'La IA derivó la conversación a una persona.';
                        $negative = true;
                    }
                    break;
                case LangfuseNames::CONVERSATION_OUTCOME:
                    if (in_array($value, ['won', 'lost'], true)) {
                        $signals[] = $value === 'won' ? 'La venta de esta conversación se ganó.' : 'La venta de esta conversación se perdió.';
                        $negative = $negative || $value === 'lost';
                    }
                    break;
            }
        }

        return $signals === []
            ? null
            : new ReplyEvidence((int) $reply->id, (int) $reply->conversation_id, $signals, $negative, $explicit);
    }

    private function line(Message $message, bool $evaluated): string
    {
        $author = match (true) {
            $message->direction === MessageDirection::INBOUND => 'Cliente',
            $message->sender_type === SenderType::USER => 'Operador',
            $message->ai_trace_id !== null => $evaluated ? '››› IA (respuesta evaluada)' : 'IA',
            default => 'Sistema',
        };
        $text = filled($message->content) ? $message->content : ($message->transcript ?: '['.($message->message_type?->label() ?? 'Mensaje').']');

        return $author.': '.$this->clean((string) $text, self::MESSAGE_CHARS);
    }

    /**
     * Una línea, acotada, y sin "<" ni ">": el texto de clientes y operadores
     * no puede cerrar las etiquetas que separan los datos de las instrucciones.
     */
    private function clean(string $text, int $limit): string
    {
        $text = str_replace(['<', '>'], ['‹', '›'], (string) preg_replace('/\s+/u', ' ', trim($text)));

        return Str::limit($text, $limit);
    }
}

<?php

namespace App\Services\Observability\Langfuse;

use Laravel\Ai\Messages\AssistantMessage;
use Laravel\Ai\Messages\Message;
use Laravel\Ai\Messages\ToolResultMessage;
use Laravel\Ai\Messages\UserMessage;
use Laravel\Ai\Responses\Data\ToolCall;

/**
 * Input y output de las generaciones en el formato de chat que Langfuse
 * muestra como conversación: un mensaje por rol (system, user, assistant,
 * tool), las llamadas a herramientas en tool_calls con los argumentos como
 * JSON y el razonamiento del modelo en thinking. Con el formato propio de
 * cada proveedor Langfuse muestra un JSON crudo y la vista de sesión no
 * puede unir los mensajes de la conversación.
 */
final class ChatTranscript
{
    /** Imágenes y adjuntos no se exportan (datos personales): queda su lugar en la conversación. */
    private const IMAGE_PLACEHOLDER = '[imagen]';

    private const ATTACHMENT_PLACEHOLDER = '[adjunto]';

    /**
     * Mensajes de la API de Anthropic, con el system aparte.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function fromAnthropic(string $system, array $messages): array
    {
        $chat = [['role' => 'system', 'content' => $system]];
        foreach ($messages as $message) {
            array_push($chat, ...self::anthropicMessage($message));
        }

        return $chat;
    }

    /**
     * Bloques de una respuesta de Anthropic (objetos del SDK o arrays del JSON crudo).
     *
     * @param  iterable<object|array<string, mixed>>  $blocks
     * @return array<string, mixed>
     */
    public static function fromAnthropicResponse(iterable $blocks): array
    {
        $field = fn ($block, string $key) => is_array($block) ? ($block[$key] ?? null) : ($block->{$key} ?? null);
        $texts = [];
        $toolCalls = [];
        $thinking = [];
        foreach ($blocks as $block) {
            $type = $field($block, 'type');
            if ($type === 'text') {
                $texts[] = (string) $field($block, 'text');
            } elseif ($type === 'tool_use') {
                $toolCalls[] = self::toolCall((string) $field($block, 'id'), (string) $field($block, 'name'), $field($block, 'input'));
            } elseif ($type === 'thinking' && trim((string) $field($block, 'thinking')) !== '') {
                $thinking[] = ['type' => 'thinking', 'content' => (string) $field($block, 'thinking')];
            }
        }

        return self::assistant(implode("\n\n", $texts), $toolCalls, $thinking);
    }

    /**
     * Mensajes de la API de OpenAI, con el system como primer mensaje.
     *
     * @param  array<int, array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function fromOpenAi(array $messages): array
    {
        return array_values(array_map(
            fn (array $message) => is_array($message['content'] ?? null)
                ? [...$message, 'content' => self::openAiPartsText($message['content'])]
                : $message,
            $messages,
        ));
    }

    /** Mensaje de respuesta del SDK de OpenAI. */
    public static function fromOpenAiResponse(?object $message): array
    {
        $toolCalls = array_map(
            fn ($call) => self::toolCall((string) $call->id, (string) $call->function->name, $call->function->arguments),
            $message?->toolCalls ?? [],
        );

        return self::assistant((string) ($message?->content ?? ''), $toolCalls);
    }

    /**
     * Mensajes de un agente de laravel/ai, con las instrucciones como system.
     *
     * @param  array<int, Message>  $messages
     * @return list<array<string, mixed>>
     */
    public static function fromLaravelAi(string $instructions, array $messages): array
    {
        $chat = [['role' => 'system', 'content' => $instructions]];
        foreach ($messages as $message) {
            array_push($chat, ...self::laravelAiMessage($message));
        }

        return $chat;
    }

    /**
     * Respuesta de un step de laravel/ai.
     *
     * @param  array<int, ToolCall>  $toolCalls
     * @return array<string, mixed>
     */
    public static function fromLaravelAiResponse(?string $text, array $toolCalls): array
    {
        return self::assistant((string) $text, array_map(
            fn (ToolCall $call) => self::toolCall((string) $call->id, $call->name, $call->arguments),
            array_values($toolCalls),
        ));
    }

    /**
     * @param  array<string, mixed>  $message
     * @return list<array<string, mixed>>
     */
    private static function anthropicMessage(array $message): array
    {
        $content = $message['content'] ?? '';
        if (! is_array($content)) {
            return [['role' => $message['role'], 'content' => (string) $content]];
        }

        return $message['role'] === 'assistant'
            ? [self::fromAnthropicResponse($content)]
            : self::anthropicUserMessages($content);
    }

    /**
     * Un turno user de Anthropic: los tool_result pasan a mensajes tool y el
     * resto (texto e imágenes) a un mensaje user.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private static function anthropicUserMessages(array $blocks): array
    {
        $messages = [];
        $texts = [];
        foreach ($blocks as $block) {
            $type = $block['type'] ?? null;
            if ($type === 'tool_result') {
                $content = $block['content'] ?? '';
                $messages[] = ['role' => 'tool', 'tool_call_id' => (string) ($block['tool_use_id'] ?? ''), 'content' => is_string($content) ? $content : self::json($content)];
            } elseif ($type === 'image') {
                $texts[] = self::IMAGE_PLACEHOLDER;
            } elseif ($type === 'text') {
                $texts[] = (string) ($block['text'] ?? '');
            }
        }

        if ($texts !== []) {
            $messages[] = ['role' => 'user', 'content' => implode("\n", $texts)];
        }

        return $messages;
    }

    /**
     * @param  array<int, array<string, mixed>>  $parts
     */
    private static function openAiPartsText(array $parts): string
    {
        return implode("\n", array_map(
            fn (array $part) => ($part['type'] ?? null) === 'text' ? (string) ($part['text'] ?? '') : self::IMAGE_PLACEHOLDER,
            $parts,
        ));
    }

    /** @return list<array<string, mixed>> */
    private static function laravelAiMessage(Message $message): array
    {
        if ($message instanceof ToolResultMessage) {
            return $message->toolResults->map(fn ($result) => [
                'role' => 'tool',
                'tool_call_id' => (string) $result->id,
                'content' => is_string($result->result) ? $result->result : self::json($result->result),
            ])->values()->all();
        }

        if ($message instanceof AssistantMessage) {
            return [self::fromLaravelAiResponse($message->content, $message->toolCalls->all())];
        }

        $content = (string) $message->content;
        if ($message instanceof UserMessage && $message->attachments->isNotEmpty()) {
            $content = trim($content."\n".str_repeat(self::ATTACHMENT_PLACEHOLDER, $message->attachments->count()));
        }

        return [['role' => $message->role->value, 'content' => $content]];
    }

    /**
     * Mensaje assistant: content null si sólo llamó herramientas.
     *
     * @param  list<array<string, mixed>>  $toolCalls
     * @param  list<array{type: string, content: string}>  $thinking
     * @return array<string, mixed>
     */
    private static function assistant(string $text, array $toolCalls, array $thinking = []): array
    {
        return array_filter([
            'role' => 'assistant',
            'content' => trim($text) !== '' ? $text : null,
            'tool_calls' => $toolCalls,
            'thinking' => $thinking,
        ], fn ($value) => $value !== null && $value !== []) + ['content' => null];
    }

    /** @return array<string, mixed> */
    private static function toolCall(string $id, string $name, mixed $arguments): array
    {
        return [
            'id' => $id,
            'type' => 'function',
            'function' => ['name' => $name, 'arguments' => is_string($arguments) ? $arguments : self::json($arguments ?: new \stdClass)],
        ];
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }
}

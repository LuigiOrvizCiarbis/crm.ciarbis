<?php

namespace App\Services\Ai;

use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Exceptions\AssistantException;
use App\Models\Message;
use App\Services\Ai\Assistant\AssistantProviderResolver;
use App\Services\Ai\Assistant\AssistantUsageMeter;
use App\Services\Ai\Assistant\ResolvedAssistantProvider;
use App\Services\AudioDuration;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfuseTracer;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Ai;
use Laravel\Ai\Files\StoredAudio;
use Laravel\Ai\Responses\Data\TranscriptionUsage;
use Laravel\Ai\Transcription;
use Throwable;

/**
 * Transcribe los audios que manda el cliente para que la IA los entienda:
 * Claude no recibe audio. Usa el mismo proveedor que el dictado del
 * asistente (la key OpenAI del workspace o la de transcripción nuestra).
 *
 * La transcripción se guarda en el mensaje: cada audio se transcribe una
 * sola vez aunque siga apareciendo en el historial. Un audio que no se pudo
 * transcribir queda con texto vacío y la IA lo ve como "no se pudo escuchar".
 */
final class InboundAudioTranscriber
{
    // El mercado es Argentina: fijar el idioma evita que Whisper confunda
    // un audio corto con otro idioma.
    private const LANGUAGE = 'es';

    /**
     * Formatos que aceptan Whisper (Groq) y OpenAI, por mime sin parámetros.
     * Otro formato (p. ej. AMR) queda como audio que no se pudo escuchar.
     */
    private const EXTENSIONS = [
        'audio/ogg' => 'ogg',
        'audio/opus' => 'ogg',
        'audio/mpeg' => 'mp3',
        'audio/mp3' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/m4a' => 'm4a',
        'audio/x-m4a' => 'm4a',
        'audio/aac' => 'm4a',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/webm' => 'webm',
        'audio/flac' => 'flac',
    ];

    // Por debajo de esto no vale la pena empezar otro request.
    private const MIN_REQUEST_SECONDS = 3.0;

    public function __construct(
        private readonly AssistantProviderResolver $resolver,
        private readonly AssistantUsageMeter $meter,
        private readonly AudioDuration $duration,
    ) {}

    /**
     * Transcribe los audios entrantes del historial que todavía no tienen
     * texto, los más recientes primero. El tiempo total tiene tope: la
     * respuesta del bot corre después dentro del mismo job. Lo que no entra
     * queda sin transcribir y se reintenta en la próxima respuesta.
     *
     * Con la key nuestra se aplica el mismo cupo diario de audio del dictado
     * del asistente y se registra lo transcripto: pasado el cupo, los audios
     * quedan pendientes y el bot los ve como "no se pudo escuchar".
     *
     * @param  Collection<int, Message>  $history
     */
    public function transcribePending(Collection $history, int $tenantId): void
    {
        $pending = $history
            ->filter(fn (Message $message) => $message->message_type === MessageType::Audio
                && $message->direction === MessageDirection::INBOUND
                && $message->transcript === null)
            ->reverse()
            ->take((int) config('services.ai.audio_transcription.max_per_reply', 3));

        if ($pending->isEmpty()) {
            return;
        }

        $provider = $this->provider($tenantId);
        if ($provider === null) {
            return;
        }

        $deadline = microtime(true) + (float) config('services.ai.audio_transcription.budget_seconds', 20);
        $fullBudget = true;
        foreach ($pending as $message) {
            $remaining = $deadline - microtime(true);
            if ($remaining < self::MIN_REQUEST_SECONDS || ! $this->withinDailyLimit($provider, $tenantId)) {
                return;
            }

            // Después del primer audio, el request tiene menos tiempo que el
            // presupuesto y puede cortar un audio largo: si falla, queda
            // pendiente para la próxima respuesta, donde va con el tiempo entero.
            $transcript = $this->transcribe($message, $provider, $tenantId, (int) ceil($remaining), retryable: ! $fullBudget);
            if ($transcript === null) {
                return;
            }
            $message->forceFill(['transcript' => $transcript])->save();
            $fullBudget = false;
        }
    }

    private function withinDailyLimit(ResolvedAssistantProvider $provider, int $tenantId): bool
    {
        if (! $provider->metered) {
            return true;
        }

        try {
            $this->meter->ensureWithinDailyAudioLimit($tenantId);

            return true;
        } catch (AssistantException $e) {
            Log::info('InboundAudioTranscriber: cupo diario de audio agotado', ['tenant_id' => $tenantId]);

            return false;
        }
    }

    /** Sin proveedor (p. ej. falta la key nuestra) los audios quedan sin transcribir. */
    private function provider(int $tenantId): ?ResolvedAssistantProvider
    {
        try {
            return $this->resolver->resolveTranscription($tenantId);
        } catch (AssistantException $e) {
            Log::warning('InboundAudioTranscriber: sin proveedor de transcripción', ['tenant_id' => $tenantId, 'error' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Texto del audio; vacío si el archivo no sirve o la transcripción falla
     * (no se reintenta). Null si falló un request $retryable: queda pendiente.
     */
    private function transcribe(Message $message, ResolvedAssistantProvider $provider, int $tenantId, int $timeout, bool $retryable): ?string
    {
        $path = $message->publicDiskPath();
        $mime = trim(explode(';', (string) $message->media_mime_type)[0]);
        $extension = self::EXTENSIONS[$mime] ?? null;
        if ($path === null || $extension === null || ! Storage::disk('public')->exists($path)
            || Storage::disk('public')->size($path) > (int) config('services.ai.assistant.transcription.max_kb', 10240) * 1024) {
            return '';
        }

        $generation = app(LangfuseTracer::class)->current()
            ->generation(LangfuseNames::TRANSCRIBE_AUDIO, $provider->model)
            ->input(['message_id' => $message->id, 'mime_type' => $message->media_mime_type]);

        try {
            // El proveedor reconoce el formato por el nombre del archivo: los
            // audios guardados antes como .bin se mandan con su extensión real.
            $audio = (new StoredAudio($path, 'public'))->as("audio.{$extension}")->withMimeType($mime);
            $response = Transcription::of($audio)
                ->language(self::LANGUAGE)
                ->timeout($timeout)
                ->generate([Ai::build($provider->config)]);
        } catch (Throwable $e) {
            Log::warning('InboundAudioTranscriber: falló la transcripción', ['message_id' => $message->id, 'retryable' => $retryable, 'error' => $e->getMessage()]);
            $generation->fail($e)->end();

            return $retryable ? null : '';
        }

        $text = trim($response->text);
        $generation->output($text)
            ->metadata(['audio_seconds' => $response->usage->audioSeconds])
            ->end();
        $this->recordUsage($provider, $tenantId, $response->usage, $path);

        return $text;
    }

    /**
     * Igual que el dictado: si el proveedor no informa la duración, se mide;
     * sin eso el cupo de lo que pagamos nunca avanzaría.
     */
    private function recordUsage(ResolvedAssistantProvider $provider, int $tenantId, TranscriptionUsage $usage, string $path): void
    {
        if (! $provider->metered) {
            return;
        }

        $measured = $usage->audioSeconds === null ? $this->duration->seconds(Storage::disk('public')->path($path)) : null;
        $this->meter->record($tenantId, $usage, $measured);
    }
}

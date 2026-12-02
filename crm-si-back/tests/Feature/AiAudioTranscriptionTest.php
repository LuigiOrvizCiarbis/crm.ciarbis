<?php

namespace Tests\Feature;

use App\Enums\AiProvider;
use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\AiConfig;
use App\Models\AssistantUsage;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AiReplyService;
use App\Services\AudioDuration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Prompts\TranscriptionPrompt;
use Laravel\Ai\Transcription;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Audios del cliente en el historial del bot: Claude no recibe audio, así que
 * se transcriben antes de responder (buildHistory es privado: se ejercita
 * por reflexión, como en AiReplyImageTest).
 */
class AiAudioTranscriptionTest extends TestCase
{
    use RefreshDatabase;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config([
            'services.ai.assistant.source' => 'tenant',
            'services.ai.assistant.transcription.platform' => [
                'driver' => 'groq',
                'key' => 'gsk-test',
                'url' => null,
                'model' => 'whisper-large-v3-turbo',
            ],
        ]);
        // Sin ffprobe real: la duración medida de cada audio es fija.
        $this->mock(AudioDuration::class, fn ($mock) => $mock->shouldReceive('seconds')->andReturn(7.0));
        $this->conversation = $this->makeConversation();
    }

    /** El caso que antes quedaba sin respuesta: el bot ya habló y el cliente contesta solo con un audio. */
    public function test_an_audio_reply_reaches_the_model_as_its_transcript(): void
    {
        Transcription::fake(['quería saber si tienen el conjunto de Boca en talle 2']);
        $this->addMessage(MessageType::Text, MessageDirection::INBOUND, 'Hola');
        $this->addMessage(MessageType::Text, MessageDirection::OUTBOUND, '¡Hola! ¿Qué estás buscando?');
        $audio = $this->addAudio(MessageDirection::INBOUND);

        $history = $this->buildHistory();

        $this->assertSame('user', end($history)['role']);
        $this->assertStringStartsWith(
            AiReplyService::AUDIO_TRANSCRIPT_PREFIX.'quería saber si tienen el conjunto de Boca en talle 2',
            end($history)['content'],
        );
        $this->assertSame('quería saber si tienen el conjunto de Boca en talle 2', $audio->fresh()->transcript);
    }

    /**
     * Con un audio en el historial el modelo recibe la regla de mensajes de
     * voz: sin ella le hablaba al cliente de "la transcripción" y le decía que
     * el audio no le había llegado. Sin audios la regla no ocupa el prompt.
     */
    public function test_the_voice_note_rule_goes_in_the_prompt_only_when_the_customer_sent_audio(): void
    {
        Transcription::fake(['¿tienen el conjunto de Boca?']);
        $this->addMessage(MessageType::Text, MessageDirection::INBOUND, 'Hola');

        $this->assertStringNotContainsString(AiReplyService::VOICE_NOTE_RULE, $this->systemPrompt());

        $this->addAudio(MessageDirection::INBOUND);

        $this->assertStringContainsString(AiReplyService::VOICE_NOTE_RULE, $this->systemPrompt());
    }

    public function test_an_audio_is_transcribed_only_once(): void
    {
        $calls = 0;
        Transcription::fake(function () use (&$calls) {
            $calls++;

            return 'tienen envío a Córdoba';
        });
        $this->addAudio(MessageDirection::INBOUND);

        $this->buildHistory();
        $this->buildHistory();

        $this->assertSame(1, $calls);
    }

    /** Si la transcripción falla, el bot sabe que hubo un audio y no lo vuelve a intentar en cada respuesta. */
    public function test_a_failed_transcription_is_seen_as_an_unheard_audio(): void
    {
        Transcription::fake(fn () => throw new RuntimeException('groq down'));
        $audio = $this->addAudio(MessageDirection::INBOUND);

        $history = $this->buildHistory();

        $this->assertSame([['role' => 'user', 'content' => AiReplyService::AUDIO_UNHEARD]], $history);
        $this->assertSame('', $audio->fresh()->transcript);
    }

    /** Sin key de transcripción nuestra (workspace con Claude) el audio queda pendiente para la próxima respuesta. */
    public function test_without_a_transcription_provider_the_audio_stays_pending(): void
    {
        config(['services.ai.assistant.transcription.platform.key' => null]);
        Transcription::fake();
        $audio = $this->addAudio(MessageDirection::INBOUND);

        $history = $this->buildHistory();

        $this->assertSame([['role' => 'user', 'content' => AiReplyService::AUDIO_UNHEARD]], $history);
        $this->assertNull($audio->fresh()->transcript);
        Transcription::assertNothingGenerated();
    }

    /** Notas de voz guardadas antes del arreglo como .bin: se mandan como audio.ogg, que es lo que el proveedor reconoce. */
    public function test_a_voice_note_saved_as_bin_is_sent_with_its_real_extension(): void
    {
        Transcription::fake(['hola, ¿siguen abiertos?']);
        $path = "messages/{$this->conversation->tenant_id}/wa_legacy.bin";
        Storage::disk('public')->put($path, 'fake-ogg');
        $this->addMessage(MessageType::Audio, MessageDirection::INBOUND, '', '/storage/'.$path, 'audio/ogg; codecs=opus');

        $this->buildHistory();

        Transcription::assertGenerated(fn (TranscriptionPrompt $prompt) => $prompt->audio->name() === 'audio.ogg'
            && $prompt->audio->mimeType() === 'audio/ogg');
    }

    /** Un formato que Whisper no acepta (AMR) no gasta un request que va a fallar. */
    public function test_an_unsupported_audio_format_is_unheard_without_a_request(): void
    {
        Transcription::fake();
        $path = "messages/{$this->conversation->tenant_id}/wa_old.amr";
        Storage::disk('public')->put($path, 'fake-amr');
        $audio = $this->addMessage(MessageType::Audio, MessageDirection::INBOUND, '', '/storage/'.$path, 'audio/amr');

        $this->assertSame([['role' => 'user', 'content' => AiReplyService::AUDIO_UNHEARD]], $this->buildHistory());
        $this->assertSame('', $audio->fresh()->transcript);
        Transcription::assertNothingGenerated();
    }

    /** Un audio que falla con el tiempo que sobró de otro queda pendiente, no "no se pudo escuchar" para siempre. */
    public function test_an_audio_that_fails_with_the_leftover_budget_is_retried_later(): void
    {
        $calls = 0;
        Transcription::fake(function () use (&$calls) {
            if (++$calls === 2) {
                throw new RuntimeException('timeout');
            }

            return 'texto';
        });
        $older = $this->addAudio(MessageDirection::INBOUND);
        $newer = $this->addAudio(MessageDirection::INBOUND);

        $this->buildHistory();

        $this->assertSame('texto', $newer->fresh()->transcript);
        $this->assertNull($older->fresh()->transcript);
    }

    /** Workspace con Claude: transcribe la key nuestra y cuenta en el cupo diario de audio, como el dictado. */
    public function test_transcription_with_our_key_is_recorded_in_the_daily_usage(): void
    {
        Transcription::fake(['tienen envío a Córdoba']);
        $this->addAudio(MessageDirection::INBOUND);

        $this->buildHistory();

        $this->assertSame(7.0, $this->audioSecondsUsedToday());
    }

    /** Pasado el cupo diario no se paga otra transcripción: el audio queda pendiente. */
    public function test_over_the_daily_audio_limit_the_audio_stays_pending(): void
    {
        Transcription::fake();
        AssistantUsage::query()->create([
            'tenant_id' => $this->conversation->tenant_id,
            'date' => today()->toDateString(),
            'input_tokens' => 0,
            'output_tokens' => 0,
            'audio_seconds' => (float) config('services.ai.assistant.transcription.daily_audio_seconds_limit_per_tenant'),
        ]);
        $audio = $this->addAudio(MessageDirection::INBOUND);

        $this->assertSame([['role' => 'user', 'content' => AiReplyService::AUDIO_UNHEARD]], $this->buildHistory());
        $this->assertNull($audio->fresh()->transcript);
        Transcription::assertNothingGenerated();
    }

    /** Con la key OpenAI del workspace paga el cliente: no se cuenta ni se limita. */
    public function test_transcription_with_the_workspace_key_is_not_metered(): void
    {
        AiConfig::withoutGlobalScopes()->where('tenant_id', $this->conversation->tenant_id)->update(['provider' => AiProvider::OPENAI]);
        Transcription::fake(['hola']);
        $this->addAudio(MessageDirection::INBOUND);

        $this->buildHistory();

        $this->assertFalse(AssistantUsage::query()->where('tenant_id', $this->conversation->tenant_id)->exists());
    }

    private function audioSecondsUsedToday(): float
    {
        return (float) AssistantUsage::query()->where('tenant_id', $this->conversation->tenant_id)->value('audio_seconds');
    }

    public function test_audios_sent_by_the_team_are_not_transcribed(): void
    {
        Transcription::fake();
        $this->addMessage(MessageType::Text, MessageDirection::INBOUND, '¿Me mandás el detalle?');
        $this->addAudio(MessageDirection::OUTBOUND);
        $this->addMessage(MessageType::Text, MessageDirection::INBOUND, 'Gracias');

        $history = $this->buildHistory();

        $this->assertSame('[Se envió un audio al cliente]', $history[1]['content']);
        Transcription::assertNothingGenerated();
    }

    /** System prompt de la conversación con el historial actual. */
    private function systemPrompt(): string
    {
        $service = app(AiReplyService::class);
        $config = AiConfig::withoutGlobalScopes()->where('tenant_id', $this->conversation->tenant_id)->sole();
        $messages = (new ReflectionMethod(AiReplyService::class, 'buildHistory'))->invoke($service, $this->conversation->fresh());

        return (new ReflectionMethod(AiReplyService::class, 'systemPrompt'))
            ->invoke($service, $config, $this->conversation->tenant_id, 'Acme', $messages);
    }

    /** @return array<int, array{role: string, content: string|array<int, array<string, mixed>>}> */
    private function buildHistory(): array
    {
        $method = new ReflectionMethod(AiReplyService::class, 'buildHistory');

        return $method->invoke(app(AiReplyService::class), $this->conversation->fresh());
    }

    private function makeConversation(): Conversation
    {
        $tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        AiConfig::withoutGlobalScopes()->create([
            'tenant_id' => $tenant->id,
            'provider' => AiProvider::CLAUDE,
            'enabled' => true,
        ])->setEncryptedApiKey('sk-ant-test');
        $channel = Channel::create(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'type' => ChannelType::WHATSAPP, 'name' => 'Main', 'status' => 'active']);
        $contact = Contact::create(['tenant_id' => $tenant->id, 'name' => 'Jane Doe', 'phone' => '+5491111111111', 'source' => 'whatsapp']);

        return Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
    }

    private function addAudio(MessageDirection $direction): Message
    {
        $path = "messages/{$this->conversation->tenant_id}/".uniqid('wa_').'.ogg';
        Storage::disk('public')->put($path, 'fake-ogg');

        return $this->addMessage(MessageType::Audio, $direction, '', '/storage/'.$path, 'audio/ogg');
    }

    private function addMessage(MessageType $type, MessageDirection $direction, string $content, ?string $mediaUrl = null, ?string $mime = null): Message
    {
        return Message::create([
            'tenant_id' => $this->conversation->tenant_id,
            'conversation_id' => $this->conversation->id,
            'sender_type' => $direction === MessageDirection::INBOUND ? SenderType::CONTACT : SenderType::USER,
            'content' => $content,
            'message_type' => $type,
            'media_url' => $mediaUrl,
            'media_mime_type' => $mime,
            'direction' => $direction,
        ]);
    }
}

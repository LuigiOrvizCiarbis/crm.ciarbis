<?php

namespace Tests\Feature;

use App\Enums\AiProvider;
use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\TemplateCategory;
use App\Enums\TemplateStatus;
use App\Enums\UserRole;
use App\Jobs\GenerateAiReplyJob;
use App\Jobs\SendAiSignalScoreJob;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use App\Services\Ai\AiReplyDecision;
use App\Services\AiReplyService;
use App\Services\AiTypingIndicatorService;
use App\Services\HumanHandoffService;
use App\Services\InstagramMessageService;
use App\Services\MailMessageService;
use App\Services\MessengerMessageService;
use App\Services\MessagingWindowService;
use App\Services\Observability\Langfuse\LangfuseNames;
use App\Services\Observability\Langfuse\LangfuseTracer;
use App\Services\SystemMessageSender;
use App\Services\WhatsAppMessageService;
use App\Services\WhatsAppTemplateService;
use App\Support\PermissionCatalog;
use App\Support\RoleProvisioner;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use OpenTelemetry\SDK\Trace\SpanExporter\InMemoryExporter;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

class AiAutoreplyTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private const PHONE_NUMBER_ID = 'PHONE_TEST_1';

    protected function setUp(): void
    {
        parent::setUp();

        // El lock de unicidad de GenerateAiReplyJob usa el cache default.
        // En el contenedor, las env vars de Docker ($_SERVER) pisan el force
        // de phpunit.xml y el lock iría a Redis real, quedando huérfano entre
        // corridas (Queue::fake nunca lo libera). Forzar array lo aísla.
        config(['cache.default' => 'array']);
    }

    public function test_inbound_text_dispatches_ai_reply_job(): void
    {
        Queue::fake();
        Http::fake([
            'graph.facebook.com/*' => Http::response(['success' => true], 200),
        ]);

        // Tenant con AiConfig habilitada + key propia (BYOK).
        $this->createChannelSetup(aiDefault: true);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundTextPayload('Hola, ¿tienen stock?'));

        $conversation = Conversation::withoutGlobalScopes()->firstOrFail();
        $this->assertTrue($conversation->ai_autoreply_enabled);

        Queue::assertPushed(GenerateAiReplyJob::class, function (GenerateAiReplyJob $job) use ($conversation) {
            return $job->conversationId === $conversation->id;
        });
        Http::assertSent(fn ($request) => ($request['status'] ?? null) === 'read'
            && ($request['typing_indicator']['type'] ?? null) === 'text'
            && str_starts_with((string) ($request['message_id'] ?? ''), 'wamid.TEST_'));
    }

    /**
     * El historial de coexistencia entra con created_at de hoy, así que la
     * ventana de 24 h lo ve abierto: sin este corte la IA le escribiría a
     * contactos que hablaron hace meses.
     */
    public function test_imported_history_does_not_dispatch_ai_reply_but_a_new_message_does(): void
    {
        Queue::fake();
        Http::fake([
            'graph.facebook.com/*' => Http::response(['success' => true], 200),
        ]);
        [, $channel] = $this->createChannelSetup(aiDefault: true);
        $service = app(WhatsAppMessageService::class);

        $result = $service->processHistorySync(['history' => [[
            'metadata' => ['phase' => 0, 'chunk_order' => 1, 'progress' => 100],
            'threads' => [['id' => '5491111111111', 'messages' => [[
                'id' => 'wamid.HISTORY_OLD',
                'from' => '5491111111111',
                'timestamp' => (string) now()->subMonths(3)->timestamp,
                'type' => 'text',
                'text' => ['body' => '¿Tienen stock?'],
                'history_context' => ['status' => 'READ'],
            ]]]],
        ]]], $channel);

        $this->assertSame(1, $result['imported']);
        $this->assertTrue(Conversation::withoutGlobalScopes()->sole()->ai_autoreply_enabled);
        Queue::assertNotPushed(GenerateAiReplyJob::class);
        Http::assertNothingSent();

        $service->processIncomingMessage($this->inboundTextPayload('Hola, sigo interesado'));

        $this->assertSame(1, Conversation::withoutGlobalScopes()->count());
        Queue::assertPushed(GenerateAiReplyJob::class, 1);
    }

    public function test_typing_indicator_stops_after_one_minute(): void
    {
        Queue::fake();
        Http::fake([
            'graph.facebook.com/*' => Http::response(['success' => true], 200),
        ]);
        $this->createChannelSetup(aiDefault: true);

        $message = app(WhatsAppMessageService::class)
            ->processIncomingMessage($this->inboundTextPayload('Hola'));

        $this->assertNotNull($message);
        $cacheKey = 'ai-typing-indicator:'.$message->conversation_id;
        $this->assertTrue(Cache::has($cacheKey));

        $this->travel(61)->seconds();
        app(AiTypingIndicatorService::class)->refresh($message->conversation_id, $message->id);

        $this->assertFalse(Cache::has($cacheKey));
    }

    public function test_inbound_image_dispatches_ai_reply_job(): void
    {
        // La descarga de media pega a graph.facebook.com (metadata + binario);
        // se fakea para que el webhook de imagen persista y dispare el job.
        Storage::fake('public');
        Http::fake([
            'graph.facebook.com/*/MEDIA_TEST_1' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/img.png',
                'mime_type' => 'image/png',
            ], 200),
            'lookaside.fbsbx.com/*' => Http::response('fake-binary', 200),
            'graph.facebook.com/*' => Http::response(['success' => true], 200),
        ]);
        Queue::fake();

        $this->createChannelSetup(aiDefault: true);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundImagePayload());

        $conversation = Conversation::withoutGlobalScopes()->firstOrFail();

        Queue::assertPushed(GenerateAiReplyJob::class, function (GenerateAiReplyJob $job) use ($conversation) {
            return $job->conversationId === $conversation->id;
        });
    }

    /**
     * Un audio solo también tiene que llegar al bot: antes no despachaba el
     * job y el cliente quedaba sin respuesta. Las notas de voz llegan como
     * "audio/ogg; codecs=opus": se guardan como .ogg, no como .bin.
     */
    public function test_inbound_audio_dispatches_ai_reply_job(): void
    {
        Storage::fake('public');
        Http::fake([
            'graph.facebook.com/*/MEDIA_AUDIO_1' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/audio.ogg',
                'mime_type' => 'audio/ogg; codecs=opus',
            ], 200),
            'lookaside.fbsbx.com/*' => Http::response('fake-binary', 200),
            'graph.facebook.com/*' => Http::response(['success' => true], 200),
        ]);
        Queue::fake();

        $this->createChannelSetup(aiDefault: true);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundAudioPayload());

        $conversation = Conversation::withoutGlobalScopes()->firstOrFail();
        $audio = Message::withoutGlobalScopes()->where('message_type', MessageType::Audio)->sole();

        Queue::assertPushed(GenerateAiReplyJob::class, fn (GenerateAiReplyJob $job) => $job->conversationId === $conversation->id);
        $this->assertSame('audio/ogg', $audio->media_mime_type);
        $this->assertStringEndsWith('.ogg', $audio->media_url);
        Storage::disk('public')->assertExists($audio->publicDiskPath());
    }

    /**
     * Un archivo solo también llega al bot. Se guarda con su nombre original
     * y el texto que lo acompaña: antes el nombre iba al contenido y el texto
     * se perdía.
     */
    public function test_inbound_document_dispatches_ai_reply_job_with_its_name_and_caption(): void
    {
        Storage::fake('public');
        Http::fake([
            'graph.facebook.com/*/MEDIA_DOC_1' => Http::response([
                'url' => 'https://lookaside.fbsbx.com/doc.pdf',
                'mime_type' => 'application/pdf',
            ], 200),
            'lookaside.fbsbx.com/*' => Http::response('fake-binary', 200),
            'graph.facebook.com/*' => Http::response(['success' => true], 200),
        ]);
        Queue::fake();

        $this->createChannelSetup(aiDefault: true);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundDocumentPayload());

        $conversation = Conversation::withoutGlobalScopes()->firstOrFail();
        $document = Message::withoutGlobalScopes()->where('message_type', MessageType::Document)->sole();

        Queue::assertPushed(GenerateAiReplyJob::class, fn (GenerateAiReplyJob $job) => $job->conversationId === $conversation->id);
        $this->assertSame('productos.pdf', $document->media_filename);
        $this->assertSame('Te paso el listado', $document->content);
        Storage::disk('public')->assertExists($document->publicDiskPath());
    }

    /** Un contacto compartido también llega al bot: antes no despachaba el job y el cliente quedaba sin respuesta. */
    public function test_inbound_shared_contact_dispatches_ai_reply_job(): void
    {
        Queue::fake();
        $this->createChannelSetup(aiDefault: true);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundPayload('contacts', [
            'contacts' => [['name' => ['formatted_name' => 'Juan Pérez'], 'phones' => [['phone' => '+54 9 11 5555-1234', 'wa_id' => '5491155551234']]]],
        ]));

        $conversation = Conversation::withoutGlobalScopes()->firstOrFail();
        Queue::assertPushed(GenerateAiReplyJob::class, fn (GenerateAiReplyJob $job) => $job->conversationId === $conversation->id);
        $this->assertSame('Juan Pérez', Message::withoutGlobalScopes()->where('message_type', MessageType::Contacts)->sole()->contacts[0]['name']['formatted_name']);
    }

    public function test_inbound_video_dispatches_ai_reply_job(): void
    {
        Storage::fake('public');
        Http::fake([
            'graph.facebook.com/*/MEDIA_VIDEO_1' => Http::response(['url' => 'https://lookaside.fbsbx.com/video.mp4', 'mime_type' => 'video/mp4'], 200),
            'lookaside.fbsbx.com/*' => Http::response('fake-binary', 200),
            'graph.facebook.com/*' => Http::response(['success' => true], 200),
        ]);
        Queue::fake();
        $this->createChannelSetup(aiDefault: true);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundPayload('video', [
            'video' => ['id' => 'MEDIA_VIDEO_1', 'mime_type' => 'video/mp4', 'caption' => 'así me queda'],
        ]));

        $conversation = Conversation::withoutGlobalScopes()->firstOrFail();
        Queue::assertPushed(GenerateAiReplyJob::class, fn (GenerateAiReplyJob $job) => $job->conversationId === $conversation->id);
    }

    public function test_inbound_text_does_not_dispatch_when_channel_default_off(): void
    {
        Queue::fake();

        $this->createChannelSetup(aiDefault: false);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundTextPayload('Hola'));

        $this->assertFalse(Conversation::withoutGlobalScopes()->firstOrFail()->ai_autoreply_enabled);
        Queue::assertNotPushed(GenerateAiReplyJob::class);
    }

    public function test_inbound_text_does_not_dispatch_when_tenant_has_no_ai_config(): void
    {
        Queue::fake();

        // Sin AiConfig del tenant (BYOK): aunque la conversación quede con
        // ai_autoreply activo, no se despacha el job.
        $this->createChannelSetup(aiDefault: true, withAiConfig: false);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundTextPayload('Hola'));

        Queue::assertNotPushed(GenerateAiReplyJob::class);
    }

    public function test_inbound_text_does_not_dispatch_when_channel_ai_is_off(): void
    {
        Queue::fake();

        [, $channel] = $this->createChannelSetup(aiDefault: true);
        $channel->update(['ai_enabled' => false]);

        app(WhatsAppMessageService::class)->processIncomingMessage($this->inboundTextPayload('Hola'));

        // El flag de la conversación queda intacto: el corte es del canal.
        $this->assertTrue(Conversation::withoutGlobalScopes()->firstOrFail()->ai_autoreply_enabled);
        Queue::assertNotPushed(GenerateAiReplyJob::class);
    }

    public function test_human_reply_disables_autoreply_handoff(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.HUMAN']]], 200),
        ]);
        Queue::fake();

        [$user, $conversation] = $this->createConversationSetup(aiEnabled: true);

        $message = app(WhatsAppMessageService::class)
            ->sendTextMessageFromCRM($conversation, 'Respuesta humana', $user);

        $this->assertFalse($conversation->fresh()->ai_autoreply_enabled);
        $this->assertNull($message->delivered_at, 'La aceptación de Meta sólo confirma envío, no entrega.');
        $this->assertNull($message->read_at, 'El mensaje no debe figurar leído antes del webhook read.');
    }

    public function test_template_message_disables_autoreply_handoff(): void
    {
        Http::fake([
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.TEMPLATE']]], 200),
        ]);

        [$user, $conversation] = $this->createConversationSetup(aiEnabled: true);

        // WhatsAppConfig no tiene HasFactory, así que no se puede usar la
        // factory de template (referencia WhatsAppConfig::factory()). Se crea
        // el modelo directo con la config del canal ya existente.
        $template = WhatsAppTemplate::create([
            'tenant_id' => $conversation->tenant_id,
            'whatsapp_config_id' => $conversation->channel->whatsapp_config_id,
            'external_id' => '9999999999',
            'name' => 'pedido_listo',
            'language' => 'es_AR',
            'category' => TemplateCategory::Utility,
            'status' => TemplateStatus::Approved,
            'components' => [
                ['type' => 'BODY', 'text' => 'Hola {{1}}, tu pedido está listo.'],
            ],
            'synced_at' => now(),
        ]);

        $message = app(WhatsAppTemplateService::class)->sendTemplateMessage(
            $conversation,
            $template,
            [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Juan']]]],
            $user,
        );

        $this->assertFalse($conversation->fresh()->ai_autoreply_enabled);
        $this->assertNull($message->delivered_at, 'El template espera el webhook delivered de Meta.');
        $this->assertNull($message->read_at, 'El template espera el webhook read de Meta.');
    }

    public function test_smb_echo_from_human_disables_autoreply_handoff(): void
    {
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);

        // El eco resuelve el contacto por teléfono exacto (findOrCreateContact),
        // así que el `to` del eco debe coincidir con el phone del contacto del
        // setup para caer sobre la misma conversación.
        $echoTo = $conversation->contact->phone;

        // Eco de un mensaje enviado por un humano desde el WhatsApp Business App.
        // Debe apagar el bot igual que los send*FromCRM.
        app(WhatsAppMessageService::class)->processSmbMessageEchoes([
            'value' => [
                'metadata' => [
                    'phone_number_id' => self::PHONE_NUMBER_ID,
                ],
                'message_echoes' => [
                    [
                        'id' => 'wamid.ECHO_'.uniqid(),
                        'to' => $echoTo,
                        'timestamp' => (string) now()->timestamp,
                        'type' => 'text',
                        'text' => ['body' => 'Respuesta desde la app'],
                    ],
                ],
            ],
        ]);

        $this->assertFalse($conversation->fresh()->ai_autoreply_enabled);
        $this->assertTrue(Message::where('content', 'Respuesta desde la app')->firstOrFail()->sent_from_native_app);
    }

    public function test_job_sends_system_message_with_ai_reply(): void
    {
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);

        $this->mock(AiReplyService::class, function ($mock) use ($conversation) {
            $mock->shouldReceive('decide')
                ->once()
                ->withArgs(fn (Conversation $c, AiConfig $config) => $c->id === $conversation->id
                    && $config->tenant_id === $conversation->tenant_id)
                ->andReturn(AiReplyDecision::reply('Hola, sí tenemos stock.'));
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) use ($conversation) {
            $mock->shouldReceive('sendSystemTextMessageFromCRM')
                ->once()
                ->withArgs(fn (Conversation $c, string $content) => $c->id === $conversation->id
                    && $content === 'Hola, sí tenemos stock.');
        });

        (new GenerateAiReplyJob($conversation->id))->handle(
            app(AiReplyService::class),
            app(WhatsAppMessageService::class),
            app(InstagramMessageService::class),
            app(MessengerMessageService::class),
            app(MailMessageService::class),
            app(HumanHandoffService::class),
            app(AiTypingIndicatorService::class),
            app(MessagingWindowService::class),
        );
    }

    public function test_handoff_acknowledges_with_model_text(): void
    {
        Queue::fake();
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldReceive('decide')->once()->andReturn(AiReplyDecision::handoff(
                ['reason' => 'customer_requested_human', 'summary' => 'Quiere hablar con ventas.', 'customer_locale' => 'es'],
                'Dale, ya le aviso a alguien del equipo.',
            ));
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) use ($conversation) {
            $mock->shouldReceive('sendSystemTextMessageFromCRM')
                ->once()
                ->withArgs(fn (Conversation $c, string $content) => $c->id === $conversation->id
                    && $content === 'Dale, ya le aviso a alguien del equipo.');
        });

        $this->runJob($conversation);

        $this->assertFalse($conversation->fresh()->ai_autoreply_enabled);
        $this->assertSame('pending', $conversation->humanHandoffs()->sole()->status);
    }

    public function test_handoff_without_model_text_uses_fallback_acknowledgement(): void
    {
        Queue::fake();
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldReceive('decide')->once()->andReturn(AiReplyDecision::handoff(
                ['reason' => 'customer_requested_human', 'summary' => 'Wants a person.', 'customer_locale' => 'en'],
                '   ',
            ));
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) {
            $mock->shouldReceive('sendSystemTextMessageFromCRM')
                ->once()
                ->withArgs(fn (Conversation $c, string $content) => str_starts_with($content, 'I’m passing your message to a team member'));
        });

        $this->runJob($conversation);
    }

    /** Cada respuesta que sale lleva si derivó o no: el promedio es la tasa de derivación. */
    public function test_sent_reply_records_it_did_not_hand_off(): void
    {
        Queue::fake();
        $exporter = $this->traceInMemory();
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        $this->mock(AiReplyService::class, fn ($mock) => $mock->shouldReceive('decide')->once()->andReturn(AiReplyDecision::reply('Hola, sí tenemos stock.')));
        $this->mock(WhatsAppMessageService::class, fn ($mock) => $mock->shouldReceive('sendSystemTextMessageFromCRM')->once());

        $this->runJob($conversation);
        app(LangfuseTracer::class)->flush();

        $traceId = $exporter->getSpans()[0]->getContext()->getTraceId();
        Queue::assertPushed(SendAiSignalScoreJob::class, fn (SendAiSignalScoreJob $job) => $job->name === LangfuseNames::HANDOFF
            && $job->value === false
            && $job->trace->traceId === $traceId);
    }

    public function test_handoff_records_it_handed_off(): void
    {
        Queue::fake();
        $this->traceInMemory();
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        $this->mock(AiReplyService::class, fn ($mock) => $mock->shouldReceive('decide')->once()->andReturn(AiReplyDecision::handoff(
            ['reason' => 'customer_requested_human', 'summary' => 'Quiere hablar con ventas.', 'customer_locale' => 'es'],
            'Dale, ya le aviso a alguien del equipo.',
        )));
        $this->mock(WhatsAppMessageService::class, fn ($mock) => $mock->shouldReceive('sendSystemTextMessageFromCRM')->once());

        $this->runJob($conversation);

        Queue::assertPushed(SendAiSignalScoreJob::class, fn (SendAiSignalScoreJob $job) => $job->name === LangfuseNames::HANDOFF && $job->value === true);
    }

    private function traceInMemory(): InMemoryExporter
    {
        $exporter = new InMemoryExporter;
        $this->app->instance(LangfuseTracer::class, LangfuseTracer::withExporter($exporter, [
            'enabled' => true, 'environment' => 'testing', 'timeout' => 3, 'max_string_chars' => 50000,
        ] + config('langfuse')));

        return $exporter;
    }

    /**
     * El transporte se elige por tipo de canal. Antes había un if/else con
     * default WhatsApp: una conversación de Messenger salía por WhatsApp.
     */
    public function test_job_sends_via_messenger_for_facebook_channel(): void
    {
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        $conversation->channel->update(['type' => ChannelType::FACEBOOK]);

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldReceive('decide')->once()->andReturn(AiReplyDecision::reply('Respuesta IA'));
        });

        $this->mock(MessengerMessageService::class, function ($mock) use ($conversation) {
            $mock->shouldReceive('sendSystemTextMessageFromCRM')
                ->once()
                ->withArgs(fn (Conversation $c, string $content) => $c->id === $conversation->id
                    && $content === 'Respuesta IA');
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) {
            $mock->shouldNotReceive('sendSystemTextMessageFromCRM');
        });

        $this->mock(InstagramMessageService::class, function ($mock) {
            $mock->shouldNotReceive('sendSystemTextMessageFromCRM');
        });

        (new GenerateAiReplyJob($conversation->id))->handle(
            app(AiReplyService::class),
            app(WhatsAppMessageService::class),
            app(InstagramMessageService::class),
            app(MessengerMessageService::class),
            app(MailMessageService::class),
            app(HumanHandoffService::class),
            app(AiTypingIndicatorService::class),
            app(MessagingWindowService::class),
        );
    }

    /**
     * Un canal sin transporte de IA no debe caer a WhatsApp: aborta y loguea.
     */
    public function test_job_aborts_for_channel_without_transport(): void
    {
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        $conversation->channel->update(['type' => ChannelType::TELEGRAM]);

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldReceive('decide')->once()->andReturn(AiReplyDecision::reply('Respuesta IA'));
        });

        foreach ([WhatsAppMessageService::class, InstagramMessageService::class, MessengerMessageService::class, MailMessageService::class] as $service) {
            $this->mock($service, function ($mock) {
                $mock->shouldNotReceive('sendSystemTextMessageFromCRM');
            });
        }

        (new GenerateAiReplyJob($conversation->id))->handle(
            app(AiReplyService::class),
            app(WhatsAppMessageService::class),
            app(InstagramMessageService::class),
            app(MessengerMessageService::class),
            app(MailMessageService::class),
            app(HumanHandoffService::class),
            app(AiTypingIndicatorService::class),
            app(MessagingWindowService::class),
        );
    }

    public function test_job_skips_when_autoreply_was_turned_off(): void
    {
        [, $conversation] = $this->createConversationSetup(aiEnabled: false);

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldNotReceive('decide');
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) {
            $mock->shouldNotReceive('sendSystemTextMessageFromCRM');
        });

        (new GenerateAiReplyJob($conversation->id))->handle(
            app(AiReplyService::class),
            app(WhatsAppMessageService::class),
            app(InstagramMessageService::class),
            app(MessengerMessageService::class),
            app(MailMessageService::class),
            app(HumanHandoffService::class),
            app(AiTypingIndicatorService::class),
            app(MessagingWindowService::class),
        );
    }

    public function test_job_skips_when_ai_config_disabled(): void
    {
        // Conversación con autoreply activo pero AiConfig del tenant deshabilitada:
        // gate BYOK → no responde.
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        AiConfig::withoutGlobalScopes()
            ->where('tenant_id', $conversation->tenant_id)
            ->update(['enabled' => false]);

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldNotReceive('decide');
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) {
            $mock->shouldNotReceive('sendSystemTextMessageFromCRM');
        });

        (new GenerateAiReplyJob($conversation->id))->handle(
            app(AiReplyService::class),
            app(WhatsAppMessageService::class),
            app(InstagramMessageService::class),
            app(MessengerMessageService::class),
            app(MailMessageService::class),
            app(HumanHandoffService::class),
            app(AiTypingIndicatorService::class),
            app(MessagingWindowService::class),
        );
    }

    public function test_job_skips_when_channel_ai_was_turned_off(): void
    {
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        $conversation->channel()->update(['ai_enabled' => false]);

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldNotReceive('decide');
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) {
            $mock->shouldNotReceive('sendSystemTextMessageFromCRM');
        });

        $this->runJob($conversation);

        $this->assertTrue($conversation->fresh()->ai_autoreply_enabled);
    }

    public function test_channel_ai_switch_is_saved_and_listed(): void
    {
        [$user, $channel] = $this->createChannelSetup(aiDefault: true);

        Sanctum::actingAs($user);

        $this->getJson('/api/channels')
            ->assertOk()
            ->assertJsonPath('data.0.ai_enabled', true)
            ->assertJsonPath('meta.ai_status', 'active');

        $this->patchJson("/api/channels/{$channel->id}", ['ai_enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.ai_enabled', false);

        $this->assertFalse($channel->fresh()->ai_enabled);
    }

    public function test_channel_list_reports_paused_and_unconfigured_ai(): void
    {
        [$user] = $this->createChannelSetup(aiDefault: true);
        $config = AiConfig::withoutGlobalScopes()->where('tenant_id', $user->tenant_id)->firstOrFail();

        Sanctum::actingAs($user);

        $config->update(['enabled' => false]);
        $this->getJson('/api/channels')->assertOk()->assertJsonPath('meta.ai_status', 'paused');

        // Prendida pero sin API key propia (BYOK): no hay IA que mostrar.
        $config->update(['enabled' => true, 'api_key' => null]);
        $this->getJson('/api/channels')->assertOk()->assertJsonPath('meta.ai_status', 'unconfigured');
    }

    public function test_job_hands_off_to_a_human_when_the_messaging_window_is_closed(): void
    {
        [, $conversation] = $this->createConversationSetup(aiEnabled: true, lastInboundAt: now()->subHours(25));

        $this->mock(AiReplyService::class, function ($mock) {
            $mock->shouldNotReceive('decide');
        });

        $this->mock(WhatsAppMessageService::class, function ($mock) {
            $mock->shouldNotReceive('sendSystemTextMessageFromCRM');
        });

        $this->runJob($conversation);

        $conversation->refresh();
        $this->assertFalse($conversation->ai_autoreply_enabled);
        $this->assertSame('messaging_window_closed', $conversation->humanHandoffs()->sole()->reason);
    }

    public function test_toggle_endpoint_updates_conversation(): void
    {
        [$user, $conversation] = $this->createConversationSetup(aiEnabled: false);

        Sanctum::actingAs($user);

        $this->patchJson("/api/conversations/{$conversation->id}/ai-autoreply", ['enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.ai_autoreply_enabled', true);

        $this->assertTrue($conversation->fresh()->ai_autoreply_enabled);

        $this->patchJson("/api/conversations/{$conversation->id}/ai-autoreply", ['enabled' => false])
            ->assertOk()
            ->assertJsonPath('data.ai_autoreply_enabled', false);

        $this->assertFalse($conversation->fresh()->ai_autoreply_enabled);
    }

    public function test_conversation_list_includes_autoreply_flag(): void
    {
        [$user, $conversation] = $this->createConversationSetup(aiEnabled: true);

        Sanctum::actingAs($user);

        // El listado arma la respuesta a mano: el flag debe venir para que el
        // switch de la UI no aparezca apagado tras un reload/cambio de canal.
        $this->getJson('/api/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.id', $conversation->id)
            ->assertJsonPath('data.0.ai_autoreply_enabled', true);
    }

    public function test_job_traces_reply_and_links_message(): void
    {
        $exporter = new InMemoryExporter;
        $this->app->instance(LangfuseTracer::class, LangfuseTracer::withExporter($exporter, [
            'enabled' => true, 'environment' => 'testing', 'timeout' => 3, 'max_string_chars' => 50000,
        ] + config('langfuse')));
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        // Plantilla de Configuración → Asistente IA: la variable tiene que llegar reemplazada a la API.
        AiConfig::withoutGlobalScopes()->where('tenant_id', $conversation->tenant_id)
            ->update(['system_prompt' => 'Sos el asistente de atención de {{tenant_name}}.']);

        Http::fake([
            'api.anthropic.com/*' => Http::response([
                'id' => 'msg_1', 'type' => 'message', 'role' => 'assistant',
                'content' => [['type' => 'text', 'text' => 'Hola, sí tenemos stock.']], 'stop_reason' => 'end_turn',
                'model' => 'claude-opus-4-8', 'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ]),
            'graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]]),
        ]);

        $this->runJob($conversation);
        app(LangfuseTracer::class)->flush();

        $spans = collect($exporter->getSpans())->keyBy(fn ($span) => $span->getName());
        $root = $spans[LangfuseNames::AUTO_REPLY];
        $rootAttributes = $root->getAttributes()->toArray();
        $generationAttributes = $spans[LangfuseNames::GENERATE_REPLY]->getAttributes()->toArray();

        // El trace se lee de un vistazo: entra el mensaje del cliente, sale lo que recibió; el resultado va a metadata.
        $this->assertSame('agent', $rootAttributes['langfuse.observation.type']);
        $this->assertSame('"Hola"', $rootAttributes['langfuse.observation.input']);
        $this->assertSame('"Hola, sí tenemos stock."', $rootAttributes['langfuse.observation.output']);
        $this->assertSame('reply_sent', $rootAttributes['langfuse.observation.metadata.outcome']);
        $this->assertSame('generation', $generationAttributes['langfuse.observation.type']);
        $this->assertSame('claude-opus-4-8', $generationAttributes['langfuse.observation.model.name']);
        $this->assertSame('{"input":1,"output":1}', $generationAttributes['langfuse.observation.usage_details']);
        // La generación se ve como conversación: system con el prompt, el turno del cliente y la respuesta del asistente.
        $generationInput = json_decode($generationAttributes['langfuse.observation.input'], true);
        $this->assertSame(['system', 'user'], array_column($generationInput['messages'], 'role'));
        $this->assertStringStartsWith('Sos el asistente de atención de '.$conversation->tenant->name.'.', $generationInput['messages'][0]['content']);
        $this->assertSame(['role' => 'assistant', 'content' => 'Hola, sí tenemos stock.'], json_decode($generationAttributes['langfuse.observation.output'], true));
        // El trace muestra la consulta real del cliente, sin la nota interna que viaja a la API.
        $this->assertSame('Hola', json_decode($spans[LangfuseNames::SEARCH_CATALOG]->getAttributes()->get('langfuse.observation.input'), true)['query']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.anthropic.com')
            && str_starts_with($request['system'][0]['text'], 'Sos el asistente de atención de '.$conversation->tenant->name.'.'));
        foreach ($spans as $span) {
            $attributes = $span->getAttributes()->toArray();
            $this->assertSame('conversation-'.$conversation->id, $attributes['langfuse.session.id']);
            $this->assertSame((string) $conversation->tenant_id, $attributes['langfuse.trace.metadata.tenant_id']);
            $this->assertContains('tenant:'.$conversation->tenant->name, $attributes['langfuse.trace.tags']);
            $this->assertContains('whatsapp', $attributes['langfuse.trace.tags']);
        }

        $message = $conversation->messages()->where('direction', MessageDirection::OUTBOUND)->latest('id')->firstOrFail();
        $this->assertSame($root->getContext()->getTraceId(), $message->ai_trace_id);
        $this->assertSame($root->getContext()->getSpanId(), $message->ai_observation_id);
        $this->assertTrue($message->toArray()['ai_traced']);
        $this->assertArrayNotHasKey('ai_trace_id', $message->toArray());
    }

    /** La respuesta que salió con las fichas queda como salida del trace, no solo el resultado. */
    public function test_reply_delivered_by_a_tool_is_the_trace_output(): void
    {
        $exporter = new InMemoryExporter;
        $this->app->instance(LangfuseTracer::class, LangfuseTracer::withExporter($exporter, [
            'enabled' => true, 'environment' => 'testing', 'timeout' => 3, 'max_string_chars' => 50000,
        ] + config('langfuse')));
        [, $conversation] = $this->createConversationSetup(aiEnabled: true);
        $this->mock(AiReplyService::class, fn ($mock) => $mock->shouldReceive('decide')->once()
            ->andReturn(AiReplyDecision::delivered('Te mandé el conjunto de Boca. ¿Qué edad tiene el bebé?')));
        $this->mock(WhatsAppMessageService::class, fn ($mock) => $mock->shouldNotReceive('sendSystemTextMessageFromCRM'));

        $this->runJob($conversation);
        app(LangfuseTracer::class)->flush();

        $root = collect($exporter->getSpans())->first(fn ($span) => $span->getName() === LangfuseNames::AUTO_REPLY)->getAttributes();
        $this->assertSame('"Te mandé el conjunto de Boca. ¿Qué edad tiene el bebé?"', $root->get('langfuse.observation.output'));
        $this->assertSame('reply_sent_by_tool', $root->get('langfuse.observation.metadata.outcome'));
    }

    /**
     * Tenant + config + canal WhatsApp listos para recibir webhooks.
     *
     * @return array{0: User, 1: Channel, 2: WhatsAppConfig}
     */
    private function createChannelSetup(bool $aiDefault, bool $withAiConfig = true): array
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        foreach (PermissionCatalog::all() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $registrar->forgetCachedPermissions();

        $tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        app(RoleProvisioner::class)->provisionDefaultRoles($tenant);
        $registrar->setPermissionsTeamId($tenant->id);

        $user = User::factory()->create([
            'tenant_id' => $tenant->id,
            'role' => UserRole::ADMIN,
        ]);
        $user->assignRole('Owner');

        $config = WhatsAppConfig::create([
            'phone_number_id' => self::PHONE_NUMBER_ID,
            'display_phone_number' => '+54911999',
            'waba_id' => 'WABA_TEST',
            'bussines_token' => Crypt::encryptString('token-test'),
            'ai_autoreply_default' => $aiDefault,
        ]);

        $channel = Channel::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Main channel',
            'status' => 'active',
            'whatsapp_config_id' => $config->id,
        ]);

        // Config de IA del tenant con key propia habilitada (BYOK).
        if ($withAiConfig) {
            $aiConfig = AiConfig::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'provider' => AiProvider::CLAUDE,
                'model' => 'claude-opus-4-8',
                'enabled' => true,
            ]);
            $aiConfig->setEncryptedApiKey('sk-test-key');
        }

        return [$user, $channel, $config];
    }

    private function runJob(Conversation $conversation): void
    {
        (new GenerateAiReplyJob($conversation->id))->handle(
            app(AiReplyService::class),
            app(WhatsAppMessageService::class),
            app(InstagramMessageService::class),
            app(MessengerMessageService::class),
            app(MailMessageService::class),
            app(HumanHandoffService::class),
            app(AiTypingIndicatorService::class),
            app(MessagingWindowService::class),
        );
    }

    /**
     * Setup completo con conversación ya creada.
     *
     * @return array{0: User, 1: Conversation}
     */
    private function createConversationSetup(bool $aiEnabled, ?CarbonInterface $lastInboundAt = null): array
    {
        [$user, $channel] = $this->createChannelSetup(aiDefault: false);

        $contact = Contact::create([
            'tenant_id' => $channel->tenant_id,
            'name' => 'Jane Doe',
            'phone' => '+5491111111111',
            'source' => 'whatsapp',
        ]);

        $conversation = Conversation::create([
            'tenant_id' => $channel->tenant_id,
            'channel_id' => $channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            'ai_autoreply_enabled' => $aiEnabled,
        ]);
        $this->receiveInbound($conversation, $lastInboundAt);

        return [$user, $conversation];
    }

    /**
     * Payload mínimo de webhook de Meta para un mensaje de texto entrante.
     *
     * @return array<string, mixed>
     */
    private function inboundTextPayload(string $body): array
    {
        return [
            'value' => [
                'metadata' => [
                    'phone_number_id' => self::PHONE_NUMBER_ID,
                ],
                'contacts' => [
                    ['profile' => ['name' => 'Jane Doe'], 'wa_id' => '5491111111111'],
                ],
                'messages' => [
                    [
                        'id' => 'wamid.TEST_'.uniqid(),
                        'from' => '5491111111111',
                        'timestamp' => (string) now()->timestamp,
                        'type' => 'text',
                        'text' => ['body' => $body],
                    ],
                ],
            ],
        ];
    }

    /**
     * Payload de webhook de Meta para un mensaje de imagen entrante.
     *
     * @return array<string, mixed>
     */
    private function inboundImagePayload(): array
    {
        return [
            'value' => [
                'metadata' => [
                    'phone_number_id' => self::PHONE_NUMBER_ID,
                ],
                'contacts' => [
                    ['profile' => ['name' => 'Jane Doe'], 'wa_id' => '5491111111111'],
                ],
                'messages' => [
                    [
                        'id' => 'wamid.IMG_'.uniqid(),
                        'from' => '5491111111111',
                        'timestamp' => (string) now()->timestamp,
                        'type' => 'image',
                        'image' => [
                            'id' => 'MEDIA_TEST_1',
                            'mime_type' => 'image/png',
                            'caption' => 'Mirá esta foto',
                        ],
                    ],
                ],
            ],
        ];
    }

    private function inboundAudioPayload(): array
    {
        return [
            'value' => [
                'metadata' => ['phone_number_id' => self::PHONE_NUMBER_ID],
                'contacts' => [['profile' => ['name' => 'Jane Doe'], 'wa_id' => '5491111111111']],
                'messages' => [[
                    'id' => 'wamid.AUDIO_'.uniqid(),
                    'from' => '5491111111111',
                    'timestamp' => (string) now()->timestamp,
                    'type' => 'audio',
                    'audio' => ['id' => 'MEDIA_AUDIO_1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true],
                ]],
            ],
        ];
    }

    private function inboundDocumentPayload(): array
    {
        return [
            'value' => [
                'metadata' => ['phone_number_id' => self::PHONE_NUMBER_ID],
                'contacts' => [['profile' => ['name' => 'Jane Doe'], 'wa_id' => '5491111111111']],
                'messages' => [[
                    'id' => 'wamid.DOC_'.uniqid(),
                    'from' => '5491111111111',
                    'timestamp' => (string) now()->timestamp,
                    'type' => 'document',
                    'document' => ['id' => 'MEDIA_DOC_1', 'mime_type' => 'application/pdf', 'filename' => 'productos.pdf', 'caption' => 'Te paso el listado'],
                ]],
            ],
        ];
    }

    /** @param  array<string, mixed>  $body  Campos propios del tipo de mensaje (p. ej. ['video' => [...]]). */
    private function inboundPayload(string $type, array $body): array
    {
        return [
            'value' => [
                'metadata' => ['phone_number_id' => self::PHONE_NUMBER_ID],
                'contacts' => [['profile' => ['name' => 'Jane Doe'], 'wa_id' => '5491111111111']],
                'messages' => [[
                    'id' => 'wamid.'.strtoupper($type).'_'.uniqid(),
                    'from' => '5491111111111',
                    'timestamp' => (string) now()->timestamp,
                    'type' => $type,
                    ...$body,
                ]],
            ],
        ];
    }
}

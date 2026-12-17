<?php

namespace Tests\Feature;

use App\Enums\ChannelType;
use App\Enums\MessageType;
use App\Events\ScheduledMessageUpdated;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramConfig;
use App\Models\Message;
use App\Models\MessengerConfig;
use App\Models\ScheduledMessage;
use App\Models\User;
use App\Models\WhatsAppConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

class SendDocumentMessageTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config()->set('services.facebook.graph_version', 'v26.0');
        config()->set('services.facebook.public_media_base_url', 'https://public.example.com');
    }

    public function test_whatsapp_sends_excel_as_document_with_its_original_name(): void
    {
        Http::fake([
            'https://graph.facebook.com/v26.0/*/media' => Http::response(['id' => 'media_doc'], 200),
            'https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid_doc']]], 200),
        ]);
        [$user, $conversation] = $this->conversation(ChannelType::WHATSAPP);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('Cotización Q3.xlsx', 200, self::XLSX),
            'content' => 'Te paso la cotización',
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.message_type', 'document')
            ->assertJsonPath('data.media_filename', 'Cotización Q3.xlsx');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/media')
            && str_contains($request->body(), self::XLSX)
            && str_contains($request->body(), 'filename="Cotización Q3.xlsx"'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request['type'] === 'document'
            && $request['document'] === ['id' => 'media_doc', 'filename' => 'Cotización Q3.xlsx', 'caption' => 'Te paso la cotización']);

        $message = Message::query()->where('external_id', 'wamid_doc')->firstOrFail();
        $this->assertSame(MessageType::Document, $message->message_type);
        $this->assertSame(self::XLSX, $message->media_mime_type);
        Storage::disk('public')->assertExists(substr($message->media_url, strlen('/storage/')));
        $this->assertSame('📄 Te paso la cotización', $conversation->fresh()->last_message_content);
    }

    public function test_long_multibyte_filename_is_cut_by_bytes_and_still_saved(): void
    {
        Http::fake([
            'https://graph.facebook.com/v26.0/*/media' => Http::response(['id' => 'media_long'], 200),
            'https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid_long']]], 200),
        ]);
        [$user, $conversation] = $this->conversation(ChannelType::WHATSAPP);
        Sanctum::actingAs($user);

        // 60 × 2 bytes + 60 × 3 bytes = 300 bytes: pasa el tope de 255 del sistema de archivos.
        $name = str_repeat('ñ', 60).str_repeat('日', 60).'.pdf';
        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create($name, 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $message = Message::query()->where('external_id', 'wamid_long')->firstOrFail();
        $this->assertLessThanOrEqual(255, strlen($message->media_filename));
        $this->assertTrue(mb_check_encoding($message->media_filename, 'UTF-8'));
        $this->assertStringStartsWith(str_repeat('ñ', 60).'日', $message->media_filename);
        $this->assertStringEndsWith('.pdf', $message->media_filename);
        Storage::disk('public')->assertExists(substr($message->media_url, strlen('/storage/')));
    }

    public function test_whatsapp_uploads_csv_as_plain_text_but_keeps_the_csv_name(): void
    {
        Http::fake([
            'https://graph.facebook.com/v26.0/*/media' => Http::response(['id' => 'media_csv'], 200),
            'https://graph.facebook.com/v26.0/*/messages' => Http::response(['messages' => [['id' => 'wamid_csv']]], 200),
        ]);
        [$user, $conversation] = $this->conversation(ChannelType::WHATSAPP);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->createWithContent('precios.csv', "sku,precio\nA1,100\n"),
        ], ['Accept' => 'application/json'])->assertCreated();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/media')
            && str_contains($request->body(), 'text/plain')
            && ! str_contains($request->body(), 'text/csv'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request['document']['filename'] === 'precios.csv'
            && ! isset($request['document']['caption']));
        $this->assertSame('text/csv', Message::query()->where('external_id', 'wamid_csv')->value('media_mime_type'));
    }

    /**
     * Meta manda estos rechazos con type=OAuthException: no deben leerse como
     * token vencido.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function rejectedFileErrors(): array
    {
        return [
            'mime que no coincide (131053)' => [[
                'message' => '(#131053) Media upload error', 'type' => 'OAuthException', 'code' => 131053,
            ]],
            'formato no admitido en /media (100)' => [[
                'message' => '(#100) Param file must be a file with one of the following types: application/pdf, text/plain',
                'type' => 'OAuthException', 'code' => 100,
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $error
     */
    #[DataProvider('rejectedFileErrors')]
    public function test_whatsapp_rejected_file_reports_the_attachment_not_the_channel(array $error): void
    {
        Http::fake([
            'https://graph.facebook.com/v26.0/*/media' => Http::response(['error' => $error], 400),
        ]);
        [$user, $conversation] = $this->conversation(ChannelType::WHATSAPP);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('catalogo.pptx', 50),
        ], ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonPath('message', 'El archivo adjunto no es compatible con WhatsApp. Probá con otro formato.');

        $this->assertSame(0, Message::outbound()->count());
    }

    public function test_instagram_only_accepts_pdf_documents(): void
    {
        Http::fake();
        [$user, $conversation] = $this->conversation(ChannelType::INSTAGRAM);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('precios.xlsx', 20, self::XLSX),
        ], ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonPath('message', 'Instagram sólo admite documentos PDF.');

        Http::assertNothingSent();
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_instagram_pdf_goes_as_file_attachment_with_encoded_url(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::response(['message_id' => 'mid_doc'], 200)]);
        [$user, $conversation] = $this->conversation(ChannelType::INSTAGRAM);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('Catálogo 2027.pdf', 30, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.media_filename', 'Catálogo 2027.pdf');

        Http::assertSent(fn (Request $request) => $request['message']['attachment']['type'] === 'file'
            && str_starts_with($request['message']['attachment']['payload']['url'], 'https://public.example.com/storage/messages/')
            && str_ends_with($request['message']['attachment']['payload']['url'], '/Cat%C3%A1logo%202027.pdf'));
    }

    public function test_messenger_caption_is_its_own_tracked_text_and_its_echo_is_not_duplicated(): void
    {
        config()->set('services.facebook.app_secret', 'test-app-secret');
        Http::fake(['https://graph.facebook.com/*' => Http::sequence()
            ->push(['message_id' => 'mid_ppt'])
            ->push(['message_id' => 'mid_caption'])]);
        [$user, $conversation] = $this->conversation(ChannelType::FACEBOOK);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('propuesta.ppt', 30),
            'content' => 'La propuesta',
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.external_id', 'mid_ppt')
            ->assertJsonPath('data.content', '');

        Http::assertSentCount(2);
        $document = Message::query()->where('external_id', 'mid_ppt')->firstOrFail();
        $this->assertSame(MessageType::Document, $document->message_type);
        $this->assertSame('application/vnd.ms-powerpoint', $document->media_mime_type);
        $caption = Message::query()->where('external_id', 'mid_caption')->firstOrFail();
        $this->assertSame(MessageType::Text, $caption->message_type);
        $this->assertSame('La propuesta', $caption->content);
        $this->assertSame($user->id, $caption->sender_id);

        $pageId = MessengerConfig::query()->value('page_id');
        $echo = function (string $mid, string $text) use ($pageId, $conversation): void {
            $body = json_encode(['object' => 'page', 'entry' => [[
                'id' => $pageId,
                'time' => now()->timestamp,
                'messaging' => [[
                    'sender' => ['id' => $pageId],
                    'recipient' => ['id' => $conversation->contact->external_id],
                    'message' => ['mid' => $mid, 'text' => $text, 'is_echo' => true],
                ]],
            ]]]);
            $this->call('POST', '/api/messenger-webhook', [], [], [], [
                'HTTP_X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, 'test-app-secret'),
                'CONTENT_TYPE' => 'application/json',
            ], $body)->assertOk();
        };

        // Meta devuelve el epígrafe como eco: ya está guardado con su id.
        $echo('mid_caption', 'La propuesta');
        $this->assertSame(2, Message::outbound()->count());

        // Control: un eco desconocido (escrito en la app nativa) sí se guarda.
        $echo('mid_native', 'Escrito desde Messenger');
        $this->assertSame(3, Message::outbound()->count());
    }

    public function test_instagram_caption_failure_keeps_the_delivered_document(): void
    {
        Http::fake(['https://graph.facebook.com/*' => Http::sequence()
            ->push(['message_id' => 'mid_pdf'])
            ->push(['error' => ['message' => 'Temporary failure', 'code' => 2]], 500)]);
        [$user, $conversation] = $this->conversation(ChannelType::INSTAGRAM);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('catalogo.pdf', 30, 'application/pdf'),
            'content' => 'El catálogo',
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.external_id', 'mid_pdf');

        Http::assertSentCount(2);
        $this->assertSame(1, Message::outbound()->count());
        $this->assertSame(MessageType::Document, Message::query()->where('external_id', 'mid_pdf')->value('message_type'));
    }

    public function test_rejects_unsupported_formats_and_oversized_documents(): void
    {
        Http::fake();
        [$user, $conversation] = $this->conversation(ChannelType::WHATSAPP);
        Sanctum::actingAs($user);

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('setup.exe', 10),
        ], ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonPath('errors.document.0', 'Formato no admitido. Adjuntá un CSV, Excel, PDF o PowerPoint.');

        $this->post('/api/messages', [
            'conversation_id' => $conversation->id,
            'type' => 'document',
            'document' => UploadedFile::fake()->create('catalogo.pdf', 25 * 1024 + 1, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertStatus(422)
            ->assertJsonPath('errors.document.0', 'El documento supera el máximo de 25 MB.');

        Http::assertNothingSent();
    }

    public function test_schedules_a_document_keeping_its_name(): void
    {
        Event::fake([ScheduledMessageUpdated::class]);
        [$user, $conversation] = $this->conversation(ChannelType::WHATSAPP);
        Sanctum::actingAs($user);

        $this->post("/api/conversations/{$conversation->id}/scheduled-messages", [
            'type' => 'document',
            'document' => UploadedFile::fake()->create('lista.xls', 10),
            'content' => 'Lista de precios',
            'scheduled_for' => now()->utc()->addDay()->toIso8601String(),
        ], ['Accept' => 'application/json'])->assertCreated()
            ->assertJsonPath('data.message_type', 'document');

        $scheduled = ScheduledMessage::firstOrFail();
        $this->assertSame('lista.xls', basename($scheduled->media_path));
        $this->assertSame('application/vnd.ms-excel', $scheduled->media_mime);
        Storage::disk('public')->assertExists($scheduled->media_path);
    }

    /**
     * @return array{0: User, 1: Conversation}
     */
    private function conversation(ChannelType $type): array
    {
        $tenant = $this->createTenantWithRoles('Acme '.uniqid());
        $user = User::factory()->create(['tenant_id' => $tenant->id]);
        $user->assignRole('Owner');
        $attributes = ['tenant_id' => $tenant->id, 'user_id' => $user->id, 'type' => $type, 'name' => $type->value, 'status' => 'active'];
        if ($type === ChannelType::WHATSAPP) {
            $attributes['whatsapp_config_id'] = WhatsAppConfig::create(['phone_number_id' => 'PHONE_'.uniqid(), 'waba_id' => 'WABA_'.uniqid(), 'bussines_token' => Crypt::encryptString('token')])->id;
        } elseif ($type === ChannelType::INSTAGRAM) {
            $attributes['instagram_config_id'] = InstagramConfig::create(['tenant_id' => $tenant->id, 'ig_user_id' => 'IG_'.uniqid(), 'page_id' => 'PAGE_'.uniqid(), 'webhook_object_id' => 'IG_'.uniqid(), 'username' => 'test', 'page_access_token' => Crypt::encryptString('token')])->id;
        } else {
            $attributes['messenger_config_id'] = MessengerConfig::create(['tenant_id' => $tenant->id, 'page_id' => 'PAGE_'.uniqid(), 'page_access_token' => Crypt::encryptString('token')])->id;
        }
        $channel = Channel::create($attributes);
        $contact = Contact::create([
            'tenant_id' => $tenant->id,
            'name' => 'Contact',
            'phone' => '+5491112345678',
            'source' => strtolower($type->value),
            'external_id' => 'CONTACT_'.uniqid(),
        ]);
        $conversation = Conversation::create(['tenant_id' => $tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
        $this->receiveInbound($conversation);

        return [$user, $conversation];
    }
}

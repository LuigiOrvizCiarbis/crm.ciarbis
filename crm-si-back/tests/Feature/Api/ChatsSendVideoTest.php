<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageType;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\InstagramConfig;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsAppConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

/**
 * Chats V5.17.1: mandar un video desde el chat, con el formato y el peso que admite
 * cada canal (WhatsApp MP4/3GP hasta 16 MB; Instagram MP4/MOV/WEBM hasta 25 MB).
 */
class ChatsSendVideoTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config()->set('services.facebook.graph_version', 'v26.0');
        config()->set('services.facebook.public_media_base_url', 'https://public.example.com');
        Http::fake([
            'https://graph.facebook.com/v26.0/*/media' => Http::response(['id' => 'media_1'], 200),
            'https://graph.facebook.com/v26.0/*/messages' => fn () => Http::response(['messages' => [['id' => 'wamid_'.uniqid()]], 'message_id' => 'mid_'.uniqid(), 'recipient_id' => 'r'], 200),
        ]);

        $tenant = $this->createTenantWithRoles('Acme '.uniqid());
        $this->user = User::factory()->create(['tenant_id' => $tenant->id]);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
    }

    public function test_sends_an_mp4_by_whatsapp_with_its_caption(): void
    {
        $chat = $this->conversation(ChannelType::WHATSAPP);

        $this->post('/api/messages', [
            'conversation_id' => $chat->id,
            'type' => 'video',
            'content' => 'Mirá cómo queda instalado',
            'video' => UploadedFile::fake()->create('instalacion.mp4', 2048, 'video/mp4'),
        ], ['Accept' => 'application/json'])->assertCreated();

        $message = Message::query()->where('conversation_id', $chat->id)->latest('id')->firstOrFail();
        $this->assertSame(MessageType::Video, $message->message_type);
        $this->assertSame('Mirá cómo queda instalado', $message->content);
        // Se guarda con su nombre original: así lo ven el contacto y quien lo reenvía.
        $this->assertSame('instalacion.mp4', $message->media_filename);
        Storage::disk('public')->assertExists(substr($message->media_url, strlen('/storage/')));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request['type'] === 'video' && $request['video']['caption'] === 'Mirá cómo queda instalado');
        $this->assertSame('🎥 Mirá cómo queda instalado', $chat->fresh()->last_message_content);
    }

    public function test_whatsapp_rejects_mov_and_videos_over_16_mb(): void
    {
        $chat = $this->conversation(ChannelType::WHATSAPP);

        $this->post('/api/messages', [
            'conversation_id' => $chat->id,
            'type' => 'video',
            'video' => UploadedFile::fake()->create('clip.mov', 1024, 'video/quicktime'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('message', 'WhatsApp sólo admite videos MP4 o 3GP.');

        $this->post('/api/messages', [
            'conversation_id' => $chat->id,
            'type' => 'video',
            'video' => UploadedFile::fake()->create('largo.mp4', 17 * 1024, 'video/mp4'),
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('message', 'WhatsApp admite videos de hasta 16 MB.');

        Http::assertNothingSent();
    }

    public function test_instagram_accepts_mov_by_public_url(): void
    {
        $chat = $this->conversation(ChannelType::INSTAGRAM);

        $this->post('/api/messages', [
            'conversation_id' => $chat->id,
            'type' => 'video',
            'video' => UploadedFile::fake()->create('clip.mov', 1024, 'video/quicktime'),
        ], ['Accept' => 'application/json'])->assertCreated();

        Http::assertSent(fn (Request $request) => ($request->data()['message']['attachment']['type'] ?? null) === 'video'
            && str_starts_with($request['message']['attachment']['payload']['url'], 'https://public.example.com/storage/'));
    }

    public function test_rejects_files_that_are_not_video(): void
    {
        $chat = $this->conversation(ChannelType::WHATSAPP);

        $this->post('/api/messages', [
            'conversation_id' => $chat->id,
            'type' => 'video',
            'video' => UploadedFile::fake()->create('nota.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('video');
    }

    private function conversation(ChannelType $type): Conversation
    {
        $tenantId = $this->user->tenant_id;
        $attributes = ['tenant_id' => $tenantId, 'user_id' => $this->user->id, 'type' => $type, 'name' => $type->value.' '.uniqid(), 'status' => 'active'];
        if ($type === ChannelType::WHATSAPP) {
            $attributes['whatsapp_config_id'] = WhatsAppConfig::create(['phone_number_id' => 'PHONE_'.uniqid(), 'waba_id' => 'WABA_'.uniqid(), 'bussines_token' => Crypt::encryptString('token')])->id;
        } else {
            $attributes['instagram_config_id'] = InstagramConfig::create(['tenant_id' => $tenantId, 'ig_user_id' => 'IG_'.uniqid(), 'page_id' => 'PAGE_'.uniqid(), 'webhook_object_id' => 'IG_'.uniqid(), 'username' => 'test', 'page_access_token' => Crypt::encryptString('token')])->id;
        }
        $channel = Channel::create($attributes);
        $contact = Contact::create([
            'tenant_id' => $tenantId,
            'name' => 'Contacto '.uniqid(),
            'phone' => '+54911'.random_int(10000000, 99999999),
            'source' => strtolower($type->value),
            'external_id' => 'CONTACT_'.uniqid(),
        ]);
        $conversation = Conversation::create(['tenant_id' => $tenantId, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
        $this->receiveInbound($conversation);

        return $conversation->fresh(['contact', 'channel']);
    }
}

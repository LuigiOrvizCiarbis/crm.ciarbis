<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Enums\TemplateCategory;
use App\Enums\TemplateStatus;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\ContactPriority;
use App\Models\Conversation;
use App\Models\InstagramConfig;
use App\Models\Message;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use App\Services\MessageForwarder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

/**
 * Chats V5.13.0: reenviar mensajes a otros chats, filtro por prioridad del
 * cliente y dato extra del contacto junto al nombre en la lista.
 */
class ChatsForwardAndListTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private Tenant $tenant;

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

        $this->tenant = $this->createTenantWithRoles('Acme '.uniqid());
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
    }

    // ------------------------------------------------------------------ Reenviar

    public function test_forwards_a_text_to_several_whatsapp_chats(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        $message = $this->outboundText($source, 'Promo de diciembre: 20% off');
        $a = $this->conversation(ChannelType::WHATSAPP);
        $b = $this->conversation(ChannelType::WHATSAPP);

        $this->postJson("/api/messages/{$message->id}/forward", ['conversation_ids' => [$a->id, $b->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', true)
            ->assertJsonPath('data.results.1.ok', true);

        foreach ([$a, $b] as $target) {
            $copy = Message::query()->where('conversation_id', $target->id)->where('direction', MessageDirection::OUTBOUND)->firstOrFail();
            $this->assertSame('Promo de diciembre: 20% off', $copy->content);
            $this->assertSame($message->id, $copy->forwarded_from_message_id);
        }
        Http::assertSentCount(2);
    }

    public function test_whatsapp_chat_outside_24h_needs_a_template_and_others_still_go(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        $message = $this->outboundText($source, 'Hola');
        $open = $this->conversation(ChannelType::WHATSAPP);
        $closed = $this->conversation(ChannelType::WHATSAPP, inboundAt: now()->subDays(2));

        $this->postJson("/api/messages/{$message->id}/forward/check", ['conversation_ids' => [$open->id, $closed->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', true)
            ->assertJsonPath('data.results.0.needs_template', false)
            ->assertJsonPath('data.results.0.outside_window', false)
            ->assertJsonPath('data.results.1.ok', true)
            ->assertJsonPath('data.results.1.needs_template', true)
            ->assertJsonPath('data.results.1.channel_id', $closed->channel_id);
        Http::assertNothingSent();

        // Sin plantilla elegida, el de fuera de las 24 h vuelve con el motivo y el otro sale igual.
        $this->postJson("/api/messages/{$message->id}/forward", ['conversation_ids' => [$open->id, $closed->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', true)
            ->assertJsonPath('data.results.1.ok', false)
            ->assertJsonPath('data.results.1.error', MessageForwarder::NEEDS_TEMPLATE);
        $this->assertSame(0, Message::query()->where('conversation_id', $closed->id)->where('direction', MessageDirection::OUTBOUND)->count());
    }

    public function test_chat_outside_24h_gets_the_chosen_template_with_its_variables(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        $message = $this->outboundText($source, 'Promo de diciembre');
        $open = $this->conversation(ChannelType::WHATSAPP);
        $closed = $this->conversation(ChannelType::WHATSAPP, inboundAt: now()->subDays(3));
        $template = $this->approvedTemplate($closed);

        $this->postJson("/api/messages/{$message->id}/forward", [
            'conversation_ids' => [$open->id, $closed->id],
            'templates' => [[
                'channel_id' => $closed->channel_id,
                'template_id' => $template->id,
                'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Marta']]]],
            ]],
        ])->assertOk()
            ->assertJsonPath('data.results.0.via', 'forward')
            ->assertJsonPath('data.results.1.ok', true)
            ->assertJsonPath('data.results.1.via', 'template');

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request['type'] === 'template'
            && $request['template']['name'] === 'promo_diciembre'
            && $request['template']['components'][0]['parameters'][0]['text'] === 'Marta');
        $sent = Message::query()->where('conversation_id', $closed->id)->where('direction', MessageDirection::OUTBOUND)->firstOrFail();
        $this->assertStringContainsString('Marta', $sent->content);
    }

    public function test_template_from_another_whatsapp_account_or_not_approved_is_rejected(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        $message = $this->outboundText($source, 'Hola');
        $closed = $this->conversation(ChannelType::WHATSAPP, inboundAt: now()->subDays(3));
        $foreign = $this->approvedTemplate($this->conversation(ChannelType::WHATSAPP));
        $pending = $this->approvedTemplate($closed, ['status' => TemplateStatus::Pending, 'name' => 'pendiente']);

        foreach ([$foreign, $pending] as $template) {
            $this->postJson("/api/messages/{$message->id}/forward", [
                'conversation_ids' => [$closed->id],
                'templates' => [['channel_id' => $closed->channel_id, 'template_id' => $template->id]],
            ])->assertUnprocessable()->assertJsonValidationErrors('templates.0.template_id');
        }
        Http::assertNothingSent();
    }

    public function test_instagram_outside_its_window_stays_disabled_with_the_reason(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        $message = $this->outboundText($source, 'Hola');
        $instagram = $this->conversation(ChannelType::INSTAGRAM, inboundAt: now()->subDays(10));

        $this->postJson("/api/messages/{$message->id}/forward/check", ['conversation_ids' => [$instagram->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', false)
            ->assertJsonPath('data.results.0.needs_template', false)
            ->assertJsonPath('data.results.0.outside_window', true)
            ->assertJsonPath('data.results.0.error', fn (?string $error) => is_string($error) && $error !== '');
    }

    public function test_forwards_a_document_copying_the_file(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        Storage::disk('public')->put("messages/{$this->tenant->id}/x/lista.pdf", '%PDF-1.4 test');
        $message = $this->message($source, [
            'message_type' => MessageType::Document,
            'content' => 'lista.pdf',
            'media_url' => "/storage/messages/{$this->tenant->id}/x/lista.pdf",
            'media_mime_type' => 'application/pdf',
            'media_filename' => 'lista.pdf',
        ]);
        $target = $this->conversation(ChannelType::WHATSAPP);

        $this->postJson("/api/messages/{$message->id}/forward", ['conversation_ids' => [$target->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', true);

        $copy = Message::query()->where('conversation_id', $target->id)->where('direction', MessageDirection::OUTBOUND)->firstOrFail();
        $this->assertSame(MessageType::Document, $copy->message_type);
        $this->assertNotSame($message->media_url, $copy->media_url);
        Storage::disk('public')->assertExists(substr($copy->media_url, strlen('/storage/')));
        // El nombre del archivo no se repite como pie.
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request['type'] === 'document' && ! isset($request['document']['caption']));
    }

    public function test_excel_cannot_go_to_instagram_and_says_why(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        Storage::disk('public')->put("messages/{$this->tenant->id}/x/precios.xlsx", 'xlsx');
        $message = $this->message($source, [
            'message_type' => MessageType::Document,
            'media_url' => "/storage/messages/{$this->tenant->id}/x/precios.xlsx",
            'media_mime_type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'media_filename' => 'precios.xlsx',
        ]);
        $instagram = $this->conversation(ChannelType::INSTAGRAM);

        $this->postJson("/api/messages/{$message->id}/forward/check", ['conversation_ids' => [$instagram->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.error', 'Instagram sólo admite documentos PDF.');
    }

    public function test_forwards_a_video_respecting_each_channel_format(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        $mp4 = $this->video($source, 'demo.mp4', 'video/mp4');
        $mov = $this->video($source, 'demo.mov', 'video/quicktime');
        $whatsapp = $this->conversation(ChannelType::WHATSAPP);
        $instagram = $this->conversation(ChannelType::INSTAGRAM);

        $this->postJson("/api/messages/{$mp4->id}/forward", ['conversation_ids' => [$whatsapp->id, $instagram->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', true)
            ->assertJsonPath('data.results.1.ok', true);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages') && ($request->data()['type'] ?? null) === 'video');
        Http::assertSent(fn (Request $request) => ($request->data()['message']['attachment']['type'] ?? null) === 'video');
        $copy = Message::query()->where('conversation_id', $whatsapp->id)->where('direction', MessageDirection::OUTBOUND)->firstOrFail();
        $this->assertSame(MessageType::Video, $copy->message_type);
        $this->assertSame($mp4->id, $copy->forwarded_from_message_id);

        // MOV: Instagram sí, WhatsApp no (sólo MP4 o 3GP).
        $this->postJson("/api/messages/{$mov->id}/forward/check", ['conversation_ids' => [$whatsapp->id, $instagram->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.error', 'WhatsApp sólo admite videos MP4 o 3GP.')
            ->assertJsonPath('data.results.1.ok', true);
    }

    public function test_video_over_the_whatsapp_limit_is_rejected_and_unknown_chats_are_reported(): void
    {
        $source = $this->conversation(ChannelType::WHATSAPP);
        $big = $this->video($source, 'largo.mp4', 'video/mp4', 17 * 1024 * 1024);
        $whatsapp = $this->conversation(ChannelType::WHATSAPP);
        $instagram = $this->conversation(ChannelType::INSTAGRAM);

        $this->postJson("/api/messages/{$big->id}/forward/check", ['conversation_ids' => [$whatsapp->id, $instagram->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.error', 'WhatsApp admite videos de hasta 16 MB.')
            ->assertJsonPath('data.results.1.ok', true);

        $text = $this->outboundText($source, 'Hola');
        $this->postJson("/api/messages/{$text->id}/forward/check", ['conversation_ids' => [999999]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', false)
            ->assertJsonPath('data.results.0.error', 'El chat no existe o no lo podés ver.');
    }

    public function test_cannot_forward_a_message_from_another_tenant(): void
    {
        $other = $this->createTenantWithRoles('Otra '.uniqid());
        $foreign = Message::unguarded(fn () => Message::create([
            'tenant_id' => $other->id,
            'conversation_id' => $this->conversation(ChannelType::WHATSAPP)->id,
            'sender_type' => SenderType::CONTACT,
            'content' => 'secreto',
            'message_type' => MessageType::Text,
            'direction' => MessageDirection::INBOUND,
        ]));
        $target = $this->conversation(ChannelType::WHATSAPP);

        $this->postJson("/api/messages/{$foreign->id}/forward", ['conversation_ids' => [$target->id]])->assertForbidden();
    }

    // ------------------------------------------------------------ Filtro prioridad

    public function test_priority_filter_and_low_includes_contacts_without_priority(): void
    {
        $vip = ContactPriority::query()->where('tenant_id', $this->tenant->id)->where('name', 'VIP')->firstOrFail();
        $baja = ContactPriority::query()->where('tenant_id', $this->tenant->id)->where('system_key', 'baja')->firstOrFail();
        $vipChat = $this->conversation(ChannelType::WHATSAPP);
        $vipChat->contact->forceFill(['priority_id' => $vip->id])->save();
        $noPriority = $this->conversation(ChannelType::WHATSAPP);

        $this->assertSame([$vipChat->id], $this->listIds(['priorities' => (string) $vip->id]));
        $this->assertSame([$noPriority->id], $this->listIds(['priorities' => (string) $baja->id]));
        $this->assertEqualsCanonicalizing([$vipChat->id, $noPriority->id], $this->listIds(['priorities' => "{$vip->id},{$baja->id}"]));
    }

    // ------------------------------------------------------- Dato junto al nombre

    public function test_extra_field_preference_is_saved_and_sends_custom_data_only_when_needed(): void
    {
        $chat = $this->conversation(ChannelType::WHATSAPP);
        $chat->contact->forceFill(['custom_data' => ['empresa' => 'Ferretería Norte']])->save();

        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonMissingPath('data.0.contact.custom_data');

        $this->putJson('/api/profile/sidebar', ['chat_list_extra_field' => 'empresa'])
            ->assertOk()
            ->assertJsonPath('data.preferences.chat_list_extra_field', 'empresa');

        $this->getJson('/api/conversations?per_page=50')->assertOk()
            ->assertJsonPath('data.0.contact.custom_data.empresa', 'Ferretería Norte');

        $this->putJson('/api/profile/sidebar', ['chat_list_extra_field' => 'Empresa; drop'])->assertUnprocessable();
        $this->putJson('/api/profile/sidebar', ['chat_list_extra_field' => null])
            ->assertOk()
            ->assertJsonMissingPath('data.preferences.chat_list_extra_field');
    }

    // ------------------------------------------------------------------ helpers

    /** @param  array<string, string>  $filters */
    private function listIds(array $filters): array
    {
        return collect($this->getJson('/api/conversations?'.http_build_query($filters + ['per_page' => 50]))->assertOk()->json('data'))
            ->pluck('id')->all();
    }

    private function conversation(ChannelType $type, $inboundAt = null): Conversation
    {
        $attributes = ['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'type' => $type, 'name' => $type->value.' '.uniqid(), 'status' => 'active'];
        if ($type === ChannelType::WHATSAPP) {
            $attributes['whatsapp_config_id'] = WhatsAppConfig::create(['phone_number_id' => 'PHONE_'.uniqid(), 'waba_id' => 'WABA_'.uniqid(), 'bussines_token' => Crypt::encryptString('token')])->id;
        } else {
            $attributes['instagram_config_id'] = InstagramConfig::create(['tenant_id' => $this->tenant->id, 'ig_user_id' => 'IG_'.uniqid(), 'page_id' => 'PAGE_'.uniqid(), 'webhook_object_id' => 'IG_'.uniqid(), 'username' => 'test', 'page_access_token' => Crypt::encryptString('token')])->id;
        }
        $channel = Channel::create($attributes);
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Contacto '.uniqid(),
            'phone' => '+54911'.random_int(10000000, 99999999),
            'source' => strtolower($type->value),
            'external_id' => 'CONTACT_'.uniqid(),
        ]);
        $conversation = Conversation::create(['tenant_id' => $this->tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
        $this->receiveInbound($conversation, $inboundAt);

        return $conversation->fresh(['contact', 'channel']);
    }

    private function video(Conversation $conversation, string $name, string $mime, int $bytes = 2048): Message
    {
        $path = "messages/{$this->tenant->id}/".uniqid().'/'.$name;
        Storage::disk('public')->put($path, str_repeat('v', $bytes));

        return $this->message($conversation, [
            'message_type' => MessageType::Video,
            'content' => $name,
            'media_url' => '/storage/'.$path,
            'media_mime_type' => $mime,
            'media_filename' => $name,
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function approvedTemplate(Conversation $conversation, array $overrides = []): WhatsAppTemplate
    {
        return WhatsAppTemplate::create($overrides + [
            'tenant_id' => $this->tenant->id,
            'whatsapp_config_id' => $conversation->channel->whatsapp_config_id,
            'external_id' => 'TPL_'.uniqid(),
            'name' => 'promo_diciembre',
            'language' => 'es_AR',
            'category' => TemplateCategory::Marketing,
            'status' => TemplateStatus::Approved,
            'components' => [['type' => 'BODY', 'text' => 'Hola {{1}}, tenemos novedades para vos.']],
            'synced_at' => now(),
        ]);
    }

    private function outboundText(Conversation $conversation, string $content): Message
    {
        return $this->message($conversation, ['content' => $content]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function message(Conversation $conversation, array $attributes): Message
    {
        return Message::unguarded(fn () => Message::create($attributes + [
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'sender_type' => SenderType::USER,
            'sender_id' => $this->user->id,
            'content' => '',
            'message_type' => MessageType::Text,
            'direction' => MessageDirection::OUTBOUND,
            'external_id' => 'out.'.uniqid(),
        ]));
    }
}

<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\ScheduledMessageStatus;
use App\Enums\SenderType;
use App\Enums\TemplateCategory;
use App\Enums\TemplateStatus;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\ScheduledMessage;
use App\Models\Tenant;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use App\Services\OutsideWindowService;
use App\Support\GreetingTemplates;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\ReceivesInboundMessages;
use Tests\TestCase;

/**
 * Chats V5.20.0: escribir fuera de las 24 h de WhatsApp sin saber de plantillas.
 * Saludo automático según la hora del tenant, mensaje en cola hasta que el
 * cliente responda, sugerencias de plantillas y variables con botones.
 */
class ChatsOutsideWindowTest extends TestCase
{
    use ReceivesInboundMessages;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private bool $metaFails = false;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        config()->set('services.facebook.graph_version', 'v26.0');
        config()->set('services.facebook.public_media_base_url', 'https://public.example.com');
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/message_templates')) {
                return $request->method() === 'GET'
                    ? Http::response(['data' => []], 200)
                    : Http::response(['id' => 'TPL_'.uniqid(), 'status' => 'PENDING', 'category' => 'UTILITY'], 200);
            }
            if (str_ends_with($url, '/messages')) {
                return $this->metaFails
                    ? Http::response(['error' => ['message' => 'boom']], 500)
                    : Http::response(['messages' => [['id' => 'wamid_'.uniqid()]]], 200);
            }

            return Http::response(['id' => 'media_1'], 200);
        });

        $this->tenant = $this->createTenantWithRoles('Muebles Sur');
        $this->tenant->update(['timezone' => 'America/Argentina/Buenos_Aires']);
        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id, 'name' => 'Lucía Pérez']);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);
        // 10:00 en Buenos Aires: turno mañana.
        $this->travelTo(CarbonImmutable::parse('2026-12-22 10:00', 'America/Argentina/Buenos_Aires'));
    }

    public function test_without_approved_greeting_the_notice_says_so_and_owner_can_request_it(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3));

        $this->getJson("/api/conversations/{$chat->id}/outside-window")
            ->assertOk()
            ->assertJsonPath('data.applies', true)
            ->assertJsonPath('data.greeting', null)
            ->assertJsonPath('data.greeting_state', 'missing')
            ->assertJsonPath('data.can_request_greeting', true);

        $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Te paso el presupuesto'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Este número todavía no tiene el saludo para retomar la charla. Pedile al owner o a un admin que lo envíe a aprobar.');
        $this->assertSame(0, ScheduledMessage::query()->count());

        $this->postJson("/api/channels/{$chat->channel_id}/greeting-templates")
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('data.0.name', 'bims_saludo_manana')
            ->assertJsonPath('data.0.status', 'PENDING');

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && str_contains($request->url(), '/message_templates')
            && $request['name'] === 'bims_saludo_tarde'
            && $request['category'] === 'UTILITY'
            && $request['language'] === 'es_AR'
            && $request['components'][0]['text'] === 'Hola {{nombre}}, buenas tardes 👋 ¿Seguimos con tu consulta?');
        $this->assertSame(4, WhatsAppTemplate::query()->whereIn('name', GreetingTemplates::names())->count());

        $this->getJson("/api/conversations/{$chat->id}/outside-window")->assertJsonPath('data.greeting_state', 'pending_review');
    }

    public function test_member_without_template_permission_cannot_request_the_greeting(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3));
        $member = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $member->assignRole('Member');
        Sanctum::actingAs($member);

        $this->postJson("/api/channels/{$chat->channel_id}/greeting-templates")->assertForbidden();
        Http::assertNothingSent();
    }

    public function test_sends_the_turn_greeting_and_queues_the_message_until_the_client_replies(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3), contactName: 'Marta Gómez');
        $this->greetings($chat);

        $this->getJson("/api/conversations/{$chat->id}/outside-window")
            ->assertJsonPath('data.greeting.name', 'bims_saludo_manana')
            ->assertJsonPath('data.greeting.preview', 'Hola Marta, buenos días 👋 ¿Seguimos con tu consulta?');

        $response = $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Te paso el presupuesto, {{nombre}}'])
            ->assertCreated()
            ->assertJsonPath('data.status', 'awaiting_reply')
            ->assertJsonPath('data.scheduled_for', null);
        $this->assertNotNull($response->json('opener.id'));

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && $request['type'] === 'template'
            && $request['template']['name'] === 'bims_saludo_manana'
            && $request['template']['components'][0]['parameters'][0]['parameter_name'] === 'nombre'
            && $request['template']['components'][0]['parameters'][0]['text'] === 'Marta');

        // Un segundo mensaje no repite el saludo: se suma a la cola.
        $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Y las fotos del sillón'])
            ->assertCreated()
            ->assertJsonPath('opener', null);
        $this->assertSame(1, $this->templateSends());
        $this->assertSame(0, $this->textSends());

        // El cliente responde: salen los dos, en orden y con las variables resueltas.
        $this->receiveInbound($chat);

        $sent = Message::query()->where('conversation_id', $chat->id)->where('direction', MessageDirection::OUTBOUND)
            ->where('message_type', MessageType::Text)->orderBy('id')->pluck('content')->all();
        $this->assertSame(["📋 Saludo de la mañana\nHola Marta, buenos días 👋 ¿Seguimos con tu consulta?", 'Te paso el presupuesto, Marta Gómez', 'Y las fotos del sillón'], $sent);
        $this->assertSame(2, ScheduledMessage::query()->where('status', ScheduledMessageStatus::Sent)->count());

        // Otro entrante o el barrido del dispatcher no los vuelven a mandar.
        $this->receiveInbound($chat);
        Artisan::call('messages:dispatch-scheduled');
        $this->assertSame(2, $this->textSends());
    }

    public function test_greeting_follows_the_tenant_local_time_and_falls_back_to_the_general_one(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3), contactName: 'Raúl');
        $this->greetings($chat, only: ['bims_saludo_noche', 'bims_saludo']);
        $service = app(OutsideWindowService::class);

        $this->travelTo(CarbonImmutable::parse('2026-12-22 21:30', 'America/Argentina/Buenos_Aires'));
        $this->assertSame('bims_saludo_noche', $service->greetingFor($chat->fresh(['channel', 'tenant']))->name);

        // A la tarde no hay saludo de la tarde aprobado: va el general.
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00', 'America/Argentina/Buenos_Aires'));
        $this->assertSame('bims_saludo', $service->greetingFor($chat->fresh(['channel', 'tenant']))->name);
    }

    public function test_pending_message_can_be_edited_or_cancelled_while_it_waits(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3));
        $this->greetings($chat);
        $id = $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Borrador'])->json('data.id');

        $this->putJson("/api/scheduled-messages/{$id}", ['content' => 'Texto corregido'])
            ->assertOk()
            ->assertJsonPath('data.content', 'Texto corregido')
            ->assertJsonPath('data.status', 'awaiting_reply');
        $this->putJson("/api/scheduled-messages/{$id}", ['scheduled_for' => now()->addDay()->toIso8601String()])->assertStatus(422);

        $this->deleteJson("/api/scheduled-messages/{$id}")->assertNoContent();
        $this->assertSame(ScheduledMessageStatus::Cancelled, ScheduledMessage::query()->find($id)->status);

        // Cancelado: cuando el cliente responde no sale nada.
        $this->receiveInbound($chat);
        $this->assertSame(0, $this->textSends());
    }

    public function test_once_sent_the_pending_message_can_no_longer_be_edited(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3));
        $this->greetings($chat);
        $id = $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Hola'])->json('data.id');
        $this->receiveInbound($chat);

        $this->putJson("/api/scheduled-messages/{$id}", ['content' => 'Tarde'])->assertStatus(422);
    }

    public function test_if_the_greeting_fails_nothing_stays_queued(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3));
        $this->greetings($chat);
        $this->metaFails = true;

        $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Hola'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'WhatsApp no aceptó el saludo. Probá de nuevo en un rato o revisá la conexión del canal.');
        $this->assertSame(0, ScheduledMessage::query()->count());
    }

    public function test_marketing_templates_show_as_suggestions_with_readable_names(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3), contactName: 'Cristian');
        $this->greetings($chat);
        $promo = $this->template($chat, 'promo_navidad_2026', 'Hola {{nombre}}, soy {{vendedor}} de {{empresa}}. ¡Tenemos ofertas de Navidad!');
        $this->template($chat, 'cupon_personal', 'Tu cupón es {{codigo}}'); // variable que el CRM no puede completar

        $this->getJson("/api/conversations/{$chat->id}/outside-window")
            ->assertJsonCount(1, 'data.suggestions')
            ->assertJsonPath('data.suggestions.0.label', 'Promo navidad 2026')
            ->assertJsonPath('data.suggestions.0.preview', 'Hola Cristian, soy Lucía Pérez de Muebles Sur. ¡Tenemos ofertas de Navidad!');

        $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Te espero', 'template_id' => $promo->id])
            ->assertCreated();
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && ($request['template']['name'] ?? null) === 'promo_navidad_2026'
            && collect($request['template']['components'][0]['parameters'])->pluck('text', 'parameter_name')->all()
                === ['nombre' => 'Cristian', 'vendedor' => 'Lucía Pérez', 'empresa' => 'Muebles Sur']);
    }

    public function test_composer_variables_are_replaced_when_sending_inside_the_window(): void
    {
        $chat = $this->conversation(contactName: 'Marta Gómez');

        $this->postJson('/api/messages', ['conversation_id' => $chat->id, 'type' => 'text', 'content' => 'Hola {{nombre}}, soy {{vendedor}} de {{empresa}}'])
            ->assertSuccessful();

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/messages')
            && ($request['text']['body'] ?? null) === 'Hola Marta Gómez, soy Lucía Pérez de Muebles Sur');
    }

    public function test_forward_outside_24h_uses_the_same_greeting_and_queue(): void
    {
        $source = $this->conversation();
        $message = Message::unguarded(fn () => Message::create([
            'tenant_id' => $this->tenant->id, 'conversation_id' => $source->id, 'sender_type' => SenderType::USER,
            'sender_id' => $this->user->id, 'content' => 'Catálogo de verano', 'message_type' => MessageType::Text,
            'direction' => MessageDirection::OUTBOUND,
        ]));
        $closed = $this->conversation(inboundAt: now()->subDays(2), contactName: 'Graciela');
        $this->greetings($closed);

        $this->postJson("/api/messages/{$message->id}/forward/check", ['conversation_ids' => [$closed->id]])
            ->assertJsonPath('data.results.0.ok', true)
            ->assertJsonPath('data.results.0.queued', true)
            ->assertJsonPath('data.results.0.needs_template', false)
            ->assertJsonPath('data.results.0.outside_window', true);

        $this->postJson("/api/messages/{$message->id}/forward", ['conversation_ids' => [$closed->id]])
            ->assertOk()
            ->assertJsonPath('data.results.0.ok', true)
            ->assertJsonPath('data.results.0.via', 'queued');
        $this->assertSame(1, $this->templateSends());
        $this->assertSame(0, $this->textSends());

        $this->receiveInbound($closed);
        $this->assertSame(1, $this->textSends());
        $this->assertTrue(Message::query()->where('conversation_id', $closed->id)->where('content', 'Catálogo de verano')->exists());
    }

    public function test_dispatcher_releases_answered_chats_if_the_inbound_job_never_ran(): void
    {
        $chat = $this->conversation(inboundAt: now()->subDays(3));
        $this->greetings($chat);
        $this->postJson("/api/conversations/{$chat->id}/outside-window/messages", ['type' => 'text', 'content' => 'Hola de nuevo'])->assertCreated();

        // Entrante guardado sin pasar por el observer (como si el job se hubiera perdido).
        Message::withoutEvents(fn () => $this->receiveInbound($chat, now()->addMinute()));
        $this->travel(2)->minutes();
        $this->assertSame(0, $this->textSends());

        Artisan::call('messages:dispatch-scheduled');
        $this->assertSame(1, $this->textSends());
    }

    // ------------------------------------------------------------------ helpers

    private function conversation($inboundAt = null, string $contactName = 'Contacto'): Conversation
    {
        $config = WhatsAppConfig::create(['phone_number_id' => 'PHONE_'.uniqid(), 'waba_id' => 'WABA_'.uniqid(), 'bussines_token' => Crypt::encryptString('token')]);
        $channel = Channel::create(['tenant_id' => $this->tenant->id, 'user_id' => $this->user->id, 'type' => ChannelType::WHATSAPP, 'name' => 'WA '.uniqid(), 'status' => 'active', 'whatsapp_config_id' => $config->id]);
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => $contactName,
            'phone' => '+54911'.random_int(10000000, 99999999),
            'source' => 'whatsapp',
            'external_id' => 'CONTACT_'.uniqid(),
        ]);
        $conversation = Conversation::create(['tenant_id' => $this->tenant->id, 'channel_id' => $channel->id, 'contact_id' => $contact->id, 'status' => 'open']);
        Message::withoutEvents(fn () => $this->receiveInbound($conversation, $inboundAt));

        return $conversation->fresh(['contact', 'channel']);
    }

    /** @param  list<string>|null  $only */
    private function greetings(Conversation $conversation, ?array $only = null): void
    {
        foreach (GreetingTemplates::DEFINITIONS as $definition) {
            if ($only !== null && ! in_array($definition['name'], $only, true)) {
                continue;
            }
            $this->template($conversation, $definition['name'], $definition['body'], TemplateCategory::Utility);
        }
    }

    private function template(Conversation $conversation, string $name, string $body, TemplateCategory $category = TemplateCategory::Marketing): WhatsAppTemplate
    {
        return WhatsAppTemplate::create([
            'tenant_id' => $this->tenant->id,
            'whatsapp_config_id' => $conversation->channel->whatsapp_config_id,
            'external_id' => 'TPL_'.uniqid(),
            'name' => $name,
            'language' => 'es_AR',
            'category' => $category,
            'status' => TemplateStatus::Approved,
            'components' => [['type' => 'BODY', 'text' => $body]],
            'synced_at' => now(),
        ]);
    }

    private function templateSends(): int
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/messages') && ($request['type'] ?? null) === 'template')->count();
    }

    private function textSends(): int
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/messages') && ($request['type'] ?? null) === 'text')->count();
    }
}

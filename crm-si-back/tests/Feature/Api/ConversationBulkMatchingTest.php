<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\TemplateCategory;
use App\Enums\TemplateStatus;
use App\Events\ConversationBulkOperationUpdated;
use App\Jobs\ProcessConversationBulkOperationJob;
use App\Jobs\SendBroadcastMessageJob;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\ConversationBulkOperation;
use App\Models\Tenant;
use App\Models\TenantMembership;
use App\Models\User;
use App\Models\WhatsAppConfig;
use App\Models\WhatsAppTemplate;
use App\Services\ConversationBulk\ConversationBulkActions;
use App\Services\ConversationBulk\ConversationBulkRunner;
use App\Services\ConversationBulk\ConversationBulkTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\BuildsNotificationWorkspace;
use Tests\TestCase;

/** "Seleccionar todos los que coinciden": las acciones en lote sobre los filtros de la bandeja. */
class ConversationBulkMatchingTest extends TestCase
{
    use BuildsNotificationWorkspace;
    use RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createWorkspace();
        $this->owner = $this->addMember($this->tenant);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);
        $this->channel = $this->channel('Ventas');
        Sanctum::actingAs($this->owner);
    }

    public function test_matching_applies_to_every_chat_of_the_view_except_the_unticked_ones(): void
    {
        $inbox = $this->conversations(3);
        $archived = $this->conversation(['archived_at' => now()]);
        $otherChannel = $this->conversation(channel: $this->channel('Soporte'));

        $this->postJson('/api/conversations/bulk-read', [
            'matching' => ['view' => 'inbox', 'channel_ids' => (string) $this->channel->id],
            'excluded_ids' => [$inbox[0]->id],
            'read' => false,
        ])->assertOk()->assertExactJson(['updated' => 2, 'failed' => 0, 'read' => false]);

        $this->assertSame(
            [$inbox[1]->id, $inbox[2]->id],
            Conversation::where('manual_unread', true)->orderBy('id')->pluck('id')->all(),
        );
        $this->assertFalse($archived->fresh()->manual_unread);
        $this->assertFalse($otherChannel->fresh()->manual_unread);
    }

    public function test_matching_only_reaches_chats_the_user_sees(): void
    {
        $support = $this->channel('Soporte');
        $visible = $this->conversation();
        $hidden = $this->conversation(channel: $support);
        $seller = $this->addMember($this->tenant, 'Member');
        $this->channel->users()->attach($seller->id);
        Sanctum::actingAs($seller);

        $this->postJson('/api/conversations/bulk-read', ['matching' => ['view' => 'inbox'], 'read' => false])
            ->assertOk()
            ->assertJson(['updated' => 1, 'failed' => 0]);

        $this->assertTrue($visible->fresh()->manual_unread);
        $this->assertFalse($hidden->fresh()->manual_unread);
    }

    public function test_matching_requires_the_view_and_excludes_ids_mode(): void
    {
        $conversation = $this->conversation();

        $this->postJson('/api/conversations/bulk-archive', ['matching' => ['term' => 'x'], 'archived' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('matching.view');
        $this->postJson('/api/conversations/bulk-archive', [
            'ids' => [$conversation->id],
            'matching' => ['view' => 'inbox'],
            'archived' => true,
        ])->assertUnprocessable();
    }

    public function test_deleting_all_matching_asks_again_when_the_count_changed(): void
    {
        $conversations = $this->conversations(3);

        $this->postJson('/api/conversations/bulk-delete', ['matching' => ['view' => 'inbox'], 'expected_count' => 2])
            ->assertStatus(409)
            ->assertJsonPath('count', 3);
        $this->assertSame(3, Conversation::count());

        $this->postJson('/api/conversations/bulk-delete', ['matching' => ['view' => 'inbox']])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_count');

        $this->postJson('/api/conversations/bulk-delete', ['matching' => ['view' => 'inbox'], 'expected_count' => 3])
            ->assertOk()
            ->assertJson(['deleted' => 3, 'failed' => 0]);
        $this->assertSame(0, Conversation::whereIn('id', $conversations->pluck('id'))->count());
    }

    public function test_more_chats_than_the_sync_limit_go_to_a_job_one_at_a_time(): void
    {
        Queue::fake();
        $this->conversations(ConversationBulkRunner::SYNC_LIMIT + 1);

        $operation = $this->postJson('/api/conversations/bulk-archive', ['matching' => ['view' => 'inbox'], 'archived' => true])
            ->assertStatus(202)
            ->assertJsonPath('operation.status', 'queued')
            ->assertJsonPath('operation.total', ConversationBulkRunner::SYNC_LIMIT + 1)
            ->json('operation');

        Queue::assertPushed(ProcessConversationBulkOperationJob::class, fn ($job) => $job->operationId === $operation['id']);
        $this->assertSame(0, Conversation::whereNotNull('archived_at')->count());

        // Una segunda acción grande espera a que termine la primera.
        $this->postJson('/api/conversations/bulk-read', ['matching' => ['view' => 'inbox'], 'read' => true])
            ->assertStatus(409);
        $this->getJson('/api/conversations/bulk-operations/active')->assertOk()->assertJsonPath('data.id', $operation['id']);
    }

    public function test_the_job_applies_the_action_and_reports_progress_and_result(): void
    {
        Event::fake([ConversationBulkOperationUpdated::class]);
        // Uno queda destildado y aun así superan el límite.
        $total = ConversationBulkRunner::SYNC_LIMIT + 2;
        $conversations = $this->conversations($total);

        // La cola es síncrona en los tests: el job corre dentro del pedido.
        $operation = $this->postJson('/api/conversations/bulk-archive', [
            'matching' => ['view' => 'inbox'],
            'excluded_ids' => [$conversations[0]->id],
            'archived' => true,
        ])->assertStatus(202)->json('operation');

        $this->assertSame('completed', $operation['status']);
        $this->assertSame(['updated' => $total - 1, 'failed' => 0, 'archived' => true], $operation['result']);
        $this->assertSame($total - 1, Conversation::whereNotNull('archived_at')->count());
        $this->assertNull($conversations[0]->fresh()->archived_at);

        Event::assertDispatched(ConversationBulkOperationUpdated::class, fn ($event) => $event->operation->id === $operation['id']
            && $event->operation->status === 'completed');
        $this->getJson("/api/conversations/bulk-operations/{$operation['id']}")
            ->assertOk()
            ->assertJsonPath('data.processed', $total - 1);
        $this->getJson('/api/conversations/bulk-operations/active')->assertOk()->assertJsonPath('data', null);
    }

    public function test_the_job_keeps_all_matching_inside_the_operation_workspace(): void
    {
        Queue::fake();
        // Antes que los propios: ids más bajos, dentro del tope de "todos".
        $foreign = $this->foreignWorkspaceChats();
        $total = ConversationBulkRunner::SYNC_LIMIT + 1;
        $this->conversations($total);

        $operation = $this->postJson('/api/conversations/bulk-archive', ['matching' => ['view' => 'inbox'], 'archived' => true])
            ->assertStatus(202)
            ->json('operation');
        $finished = $this->runJobLikeAWorker($operation['id']);

        $this->assertSame(['updated' => $total, 'failed' => 0, 'archived' => true], $finished->result);
        $this->assertSame($total, Conversation::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->whereNotNull('archived_at')->count());
        $this->assertSame(0, Conversation::withoutGlobalScopes()->whereIn('id', $foreign->pluck('id'))->whereNotNull('archived_at')->count());
    }

    public function test_the_job_ignores_ticked_ids_from_another_workspace(): void
    {
        Queue::fake();
        $foreign = $this->foreignWorkspaceChats();
        $own = $this->conversations(ConversationBulkRunner::SYNC_LIMIT + 1);

        $operation = $this->postJson('/api/conversations/bulk-archive', [
            'ids' => [...$own->pluck('id'), ...$foreign->pluck('id')],
            'archived' => true,
        ])->assertStatus(202)->json('operation');
        $finished = $this->runJobLikeAWorker($operation['id']);

        $this->assertSame(['updated' => $own->count(), 'failed' => $foreign->count(), 'archived' => true], $finished->result);
        $this->assertSame(0, Conversation::withoutGlobalScopes()->whereIn('id', $foreign->pluck('id'))->whereNotNull('archived_at')->count());
    }

    public function test_chats_created_after_confirming_all_matching_are_left_out(): void
    {
        Queue::fake();
        $total = ConversationBulkRunner::SYNC_LIMIT + 1;
        $this->conversations($total);

        $operation = $this->postJson('/api/conversations/bulk-delete', [
            'matching' => ['view' => 'inbox'],
            'expected_count' => $total,
        ])->assertStatus(202)->json('operation');

        // Llega un chat nuevo mientras la acción espera en la cola: nadie confirmó eliminarlo.
        $late = $this->conversation();
        app()->call([new ProcessConversationBulkOperationJob($operation['id']), 'handle']);

        $finished = ConversationBulkOperation::findOrFail($operation['id']);
        $this->assertSame('completed', $finished->status);
        $this->assertSame(['deleted' => $total, 'failed' => 0], $finished->result);
        $this->assertSame($total, $finished->processed);
        $this->assertSame([$late->id], Conversation::pluck('id')->all());
    }

    public function test_an_operation_that_could_not_be_queued_does_not_block_the_user(): void
    {
        Bus::shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('Redis no responde'));
        $this->conversations(ConversationBulkRunner::SYNC_LIMIT + 1);

        $this->postJson('/api/conversations/bulk-archive', ['matching' => ['view' => 'inbox'], 'archived' => true])
            ->assertStatus(500);

        $this->assertSame('failed', ConversationBulkOperation::sole()->status);
        $this->getJson('/api/conversations/bulk-operations/active')->assertOk()->assertJsonPath('data', null);
    }

    public function test_a_stalled_operation_stops_blocking_and_a_late_job_skips_it(): void
    {
        Queue::fake();
        $this->conversations(ConversationBulkRunner::SYNC_LIMIT + 1);
        $stalled = $this->travelTo(now()->subMinutes(ConversationBulkOperation::STALE_AFTER_MINUTES + 1), fn () => ConversationBulkOperation::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'action' => 'archive',
            'params' => ['archived' => true],
            'target' => ConversationBulkTarget::fromValidated(['matching' => ['view' => 'inbox']])->toArray(),
            'status' => 'queued',
            'total' => ConversationBulkRunner::SYNC_LIMIT + 1,
            'state' => app(ConversationBulkRunner::class)->initialState(),
        ]));

        $this->getJson('/api/conversations/bulk-operations/active')->assertOk()->assertJsonPath('data', null);
        $this->assertSame('failed', $stalled->fresh()->status);

        $this->postJson('/api/conversations/bulk-read', ['matching' => ['view' => 'inbox'], 'read' => true])
            ->assertStatus(202);

        // El job perdido aparece tarde: la operación ya no está activa y no toca nada.
        app()->call([new ProcessConversationBulkOperationJob($stalled->id), 'handle']);
        $this->assertSame('failed', $stalled->fresh()->status);
        $this->assertSame(0, Conversation::whereNotNull('archived_at')->count());
    }

    public function test_an_unreachable_websocket_server_does_not_stop_the_job(): void
    {
        // Lo que pasó con Reverb caído: el aviso de avance tiraba la acción a mitad de camino.
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb' => [
                'driver' => 'reverb',
                'key' => 'key',
                'secret' => 'secret',
                'app_id' => 'app',
                'options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false],
            ],
        ]);
        $total = ConversationBulkRunner::SYNC_LIMIT + 1;
        $this->conversations($total);

        $operation = $this->postJson('/api/conversations/bulk-archive', ['matching' => ['view' => 'inbox'], 'archived' => true])
            ->assertStatus(202)
            ->json('operation');

        $this->assertSame('completed', $operation['status']);
        $this->assertSame($total, Conversation::whereNotNull('archived_at')->count());
    }

    public function test_a_run_cut_by_its_time_budget_resumes_where_it_stopped(): void
    {
        $conversations = $this->conversations(201);
        $runner = app(ConversationBulkRunner::class);
        $target = ConversationBulkTarget::fromValidated(['matching' => ['view' => 'inbox']]);
        $action = app(ConversationBulkActions::class)->make('archive');
        $state = $runner->initialState();

        // Archivar los saca de la bandeja: el cursor por id evita saltearse chats igual.
        $this->assertFalse($runner->run($this->owner, $target, $action, ['archived' => true], $state, deadline: microtime(true)));
        $this->assertSame(200, Conversation::whereNotNull('archived_at')->count());

        $this->assertTrue($runner->run($this->owner, $target, $action, ['archived' => true], $state, deadline: microtime(true)));
        $this->assertSame(['updated' => 201, 'failed' => 0, 'archived' => true], $runner->summary($target, $action, ['archived' => true], $state));
        $this->assertNotNull($conversations->last()->fresh()->archived_at);
    }

    public function test_an_operation_is_only_visible_to_who_requested_it(): void
    {
        $operation = ConversationBulkOperation::create([
            'tenant_id' => $this->tenant->id, 'user_id' => $this->owner->id, 'action' => 'archive',
            'params' => ['archived' => true], 'target' => ['ids' => [1], 'matching' => null, 'excluded_ids' => []],
            'status' => 'processing', 'total' => 600, 'state' => [],
        ]);
        Sanctum::actingAs($this->addMember($this->tenant, 'Admin'));

        $this->getJson("/api/conversations/bulk-operations/{$operation->id}")->assertNotFound();
        $this->getJson('/api/conversations/bulk-operations/active')->assertOk()->assertJsonPath('data', null);
    }

    public function test_broadcast_to_all_matching_needs_a_single_whatsapp_number(): void
    {
        Queue::fake();
        $config = $this->whatsAppConfig('pn-1');
        $this->channel->update(['whatsapp_config_id' => $config->id]);
        $template = WhatsAppTemplate::create([
            'tenant_id' => $this->tenant->id, 'whatsapp_config_id' => $config->id, 'external_id' => 'ext-1',
            'name' => 'promo', 'language' => 'es_AR', 'category' => TemplateCategory::Marketing,
            'status' => TemplateStatus::Approved, 'components' => [['type' => 'BODY', 'text' => 'Hola']], 'synced_at' => now(),
        ]);
        $this->conversations(2);
        $blocked = $this->conversation();
        $blocked->contact->forceFill(['blocked_at' => now()])->save();

        $this->postJson('/api/conversations/bulk-broadcast', [
            'matching' => ['view' => 'inbox', 'channel_ids' => (string) $this->channel->id],
            'template_id' => $template->id,
        ])->assertOk()->assertJson(['queued' => 2, 'failed' => 1]);
        Queue::assertPushed(SendBroadcastMessageJob::class, 2);

        $this->conversation(channel: $this->channel('Soporte', $this->whatsAppConfig('pn-2')->id));

        $this->postJson('/api/conversations/bulk-broadcast', ['matching' => ['view' => 'inbox'], 'template_id' => $template->id])
            ->assertUnprocessable();
        Queue::assertPushed(SendBroadcastMessageJob::class, 2);
    }

    public function test_broadcast_only_considers_chats_the_user_can_send_to(): void
    {
        Queue::fake();
        $config = $this->whatsAppConfig('pn-1');
        $this->channel->update(['whatsapp_config_id' => $config->id]);
        $template = WhatsAppTemplate::create([
            'tenant_id' => $this->tenant->id, 'whatsapp_config_id' => $config->id, 'external_id' => 'ext-1',
            'name' => 'promo', 'language' => 'es_AR', 'category' => TemplateCategory::Marketing,
            'status' => TemplateStatus::Approved, 'components' => [['type' => 'BODY', 'text' => 'Hola']], 'synced_at' => now(),
        ]);
        $sendable = $this->conversation();
        // Otro número, en un canal que el vendedor no ve: no cuenta para "un solo número".
        $hidden = $this->conversation(channel: $this->channel('Soporte', $this->whatsAppConfig('pn-2')->id));
        $seller = $this->addMember($this->tenant, 'Member');
        $seller->channels()->attach($this->channel->id);
        Sanctum::actingAs($seller);

        $this->postJson('/api/conversations/bulk-broadcast', ['ids' => [$sendable->id, $hidden->id], 'template_id' => $template->id])
            ->assertOk()
            ->assertJson(['queued' => 1, 'failed' => 1]);
        Queue::assertPushed(SendBroadcastMessageJob::class, fn ($job) => $job->conversationId === $sendable->id);

        $this->revokeFromRole('Member', 'conversations.send_message');

        $this->postJson('/api/conversations/bulk-broadcast', ['ids' => [$sendable->id], 'template_id' => $template->id])
            ->assertUnprocessable();
        $this->postJson('/api/conversations/bulk-broadcast', ['matching' => ['view' => 'inbox'], 'template_id' => $template->id])
            ->assertUnprocessable();
        Queue::assertPushed(SendBroadcastMessageJob::class, 1);
    }

    /** El mismo usuario es miembro de otro workspace, con chats en su bandeja. */
    private function foreignWorkspaceChats()
    {
        $other = $this->createWorkspace();
        TenantMembership::create(['tenant_id' => $other->id, 'user_id' => $this->owner->id, 'joined_at' => now()]);
        $channel = Channel::create([
            'tenant_id' => $other->id, 'user_id' => $this->owner->id, 'type' => ChannelType::WHATSAPP,
            'name' => 'Ventas', 'status' => 'active',
        ]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->tenant->id);

        return collect(range(1, 3))->map(fn () => Conversation::create([
            'tenant_id' => $other->id,
            'channel_id' => $channel->id,
            'contact_id' => Contact::create(['tenant_id' => $other->id, 'name' => 'Otro', 'phone' => '+549'.random_int(1000000000, 9999999999), 'source' => 'whatsapp'])->id,
            'status' => 'open',
        ]));
    }

    /**
     * Como en un worker: sin usuario autenticado ni equipo de permisos, y con
     * el workspace guardado del usuario apuntando al otro.
     */
    private function runJobLikeAWorker(int $operationId): ConversationBulkOperation
    {
        $foreignTenantId = TenantMembership::query()->where('user_id', $this->owner->id)->where('tenant_id', '!=', $this->tenant->id)->value('tenant_id');
        $this->owner->forceFill(['tenant_id' => $foreignTenantId])->save();
        $this->app['auth']->forgetGuards();
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
        $this->assertFalse(Auth::check());

        app()->call([new ProcessConversationBulkOperationJob($operationId), 'handle']);

        // No deja al usuario del job autenticado para el próximo.
        $this->assertFalse(Auth::check());
        $operation = ConversationBulkOperation::withoutGlobalScopes()->findOrFail($operationId);
        $this->assertSame('completed', $operation->status);

        return $operation;
    }

    private function revokeFromRole(string $role, string $permission): void
    {
        Role::query()->where('tenant_id', $this->tenant->id)->where('name', $role)->firstOrFail()->revokePermissionTo($permission);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function whatsAppConfig(string $phoneNumberId): WhatsAppConfig
    {
        return WhatsAppConfig::create([
            'phone_number_id' => $phoneNumberId,
            'display_phone_number' => '+54 9 223 511-2208',
            'waba_id' => 'waba-'.$phoneNumberId,
            'bussines_token' => Crypt::encryptString('test-token'),
        ]);
    }

    private function channel(string $name, ?int $whatsappConfigId = null): Channel
    {
        return Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->owner->id,
            'type' => ChannelType::WHATSAPP,
            'name' => $name,
            'status' => 'active',
            'whatsapp_config_id' => $whatsappConfigId,
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, Conversation> */
    private function conversations(int $count)
    {
        return collect(range(1, $count))->map(fn () => $this->conversation());
    }

    /** @param  array<string, mixed>  $attributes */
    private function conversation(array $attributes = [], ?Channel $channel = null): Conversation
    {
        $contact = Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Contacto '.uniqid(),
            'phone' => '+549'.random_int(1000000000, 9999999999),
            'source' => 'whatsapp',
        ]);

        return Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => ($channel ?? $this->channel)->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            ...$attributes,
        ]);
    }
}

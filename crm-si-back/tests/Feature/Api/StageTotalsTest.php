<?php

namespace Tests\Feature\Api;

use App\Enums\ChannelType;
use App\Enums\MessageDirection;
use App\Enums\MessageType;
use App\Enums\SenderType;
use App\Models\AdReferral;
use App\Models\Channel;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\Tenant;
use App\Models\User;
use App\Support\PermissionCatalog;
use App\Support\RoleProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Los totales por etapa del tablero y de la bandeja salen de la base, no de lo cargado. */
class StageTotalsTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private User $user;

    private Channel $channel;

    protected function setUp(): void
    {
        parent::setUp();

        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId(null);
        foreach (PermissionCatalog::all() as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
        $registrar->forgetCachedPermissions();

        $this->tenant = Tenant::create(['name' => 'Acme '.uniqid()]);
        app(RoleProvisioner::class)->provisionDefaultRoles($this->tenant);
        $registrar->setPermissionsTeamId($this->tenant->id);

        $this->user = User::factory()->create(['tenant_id' => $this->tenant->id]);
        $this->user->assignRole('Owner');
        Sanctum::actingAs($this->user);

        $this->channel = Channel::create([
            'tenant_id' => $this->tenant->id,
            'user_id' => $this->user->id,
            'type' => ChannelType::WHATSAPP,
            'name' => 'Main channel',
            'status' => 'active',
        ]);
    }

    public function test_board_counts_every_opportunity_of_a_column_beyond_the_first_page(): void
    {
        [$first, $second] = $this->stages();
        foreach (range(1, 4) as $_) {
            $this->opportunity($first, value: 100);
        }
        $this->opportunity($second, value: 50, status: 'won');

        $board = $this->getJson("/api/opportunities/board?pipeline_id={$this->pipeline()->id}&per_column=2")
            ->assertOk()
            ->json('data');

        $column = $this->column($board, $first->id);
        $this->assertSame(4, $column['total']);
        $this->assertEquals(400, $column['value_sum']);
        $this->assertCount(2, $column['opportunities']);
        $this->assertSame(1, $this->column($board, $second->id)['won_count']);
        $this->assertSame(5, $board['summary']['total']);

        $loaded = collect($column['opportunities'])->pluck('id');
        $next = $this->getJson("/api/opportunities/board/column?pipeline_id={$this->pipeline()->id}&per_column=2&stage_id={$first->id}&offset=2")
            ->assertOk()
            ->json('data');
        $this->assertCount(2, $next);
        $this->assertEmpty($loaded->intersect(collect($next)->pluck('id')));
    }

    public function test_board_filters_change_the_totals_and_hide_archived_by_default(): void
    {
        [$first] = $this->stages();
        $this->opportunity($first, value: 5_000, contactName: 'José Pérez');
        $this->opportunity($first, value: 20_000, contactName: 'Ana Gómez');
        $this->opportunity($first, value: 20_000, status: 'archived');

        $pipelineId = $this->pipeline()->id;
        $this->assertSame(2, $this->column($this->getJson("/api/opportunities/board?pipeline_id={$pipelineId}")->json('data'), $first->id)['total']);
        $this->assertSame(1, $this->column($this->getJson("/api/opportunities/board?pipeline_id={$pipelineId}&value=medium")->json('data'), $first->id)['total']);
        $this->assertSame(1, $this->column($this->getJson("/api/opportunities/board?pipeline_id={$pipelineId}&search=ana")->json('data'), $first->id)['total']);
        $this->assertSame(1, $this->column($this->getJson("/api/opportunities/board?pipeline_id={$pipelineId}&status=archived")->json('data'), $first->id)['total']);
    }

    public function test_chat_stage_counts_come_from_listed_opportunities_of_all_chats(): void
    {
        [$first, $second] = $this->stages();
        $both = $this->conversation();
        $this->opportunity($first, conversation: $both);
        $this->opportunity($second, conversation: $both);
        $twice = $this->conversation();
        $this->opportunity($first, conversation: $twice);
        $this->opportunity($first, conversation: $twice);
        $archivedOnly = $this->conversation();
        $this->opportunity($first, conversation: $archivedOnly, status: 'archived');
        $this->conversation();

        $counts = $this->getJson('/api/conversations/counts?view=inbox')->assertOk()->json('data.stages');

        $this->assertSame(2, $counts[$first->id]);
        $this->assertSame(1, $counts[$second->id]);
        $this->assertSame(2, $counts['none']);
    }

    public function test_view_and_ad_counts_cover_all_chats_and_ignore_only_their_own_filter(): void
    {
        [$first] = $this->stages();
        $unread = $this->conversation(['manual_unread' => true]);
        $this->opportunity($first, conversation: $unread);
        $archived = $this->conversation(['archived_at' => now()]);
        $this->opportunity($first, conversation: $archived);
        $fromAd = $this->conversation();
        $this->opportunity($first, conversation: $fromAd);
        $this->adReferral($fromAd, 'ad-1');
        $this->conversation();

        $all = $this->getJson('/api/conversations/counts?view=inbox')->assertOk()->json('data');
        $this->assertSame(['inbox' => 3, 'unread' => 1, 'waiting' => 0, 'priority' => 0, 'delayed' => 0, 'archived' => 1], $all['views']);
        $this->assertSame(['ad-1' => 1, 'any' => 1], $all['ads']);

        // Con etapa y anuncio elegidos, cada grupo cuenta con los demás filtros pero no con el suyo.
        $filtered = $this->getJson("/api/conversations/counts?view=inbox&stages={$first->id}&ads=any")->assertOk()->json('data');
        $this->assertSame(['inbox' => 1, 'unread' => 0, 'waiting' => 0, 'priority' => 0, 'delayed' => 0, 'archived' => 0], $filtered['views']);
        $this->assertSame(['ad-1' => 1, 'any' => 1], $filtered['ads']);
        $this->assertSame(1, $filtered['stages'][$first->id]);
    }

    public function test_chat_list_filters_by_stage_on_the_server(): void
    {
        [$first, $second] = $this->stages();
        $inFirst = $this->conversation();
        $this->opportunity($first, conversation: $inFirst);
        $inSecond = $this->conversation();
        $this->opportunity($second, conversation: $inSecond);
        $withoutStage = $this->conversation();

        $ids = fn (string $stages) => collect($this->getJson("/api/conversations?stages={$stages}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$inFirst->id], $ids((string) $first->id));
        $this->assertSame([$inSecond->id, $withoutStage->id], $ids("{$second->id},none"));
    }

    public function test_search_runs_on_the_server_and_the_counts_follow_it(): void
    {
        $maria = $this->conversationWith('María López', '+5491155550000', 'hola');
        $pedro = $this->conversationWith('Pedro', '+5491100000000', 'hablé con María');
        $carla = $this->conversationWith('Carla', '+5491111111111', 'ok');
        Message::create([
            'tenant_id' => $this->tenant->id, 'conversation_id' => $carla->id, 'sender_type' => SenderType::CONTACT,
            'sender_id' => $carla->contact_id, 'content' => 'pregunté por María', 'message_type' => MessageType::Text,
            'direction' => MessageDirection::INBOUND, 'delivered_at' => now()->subDay(),
        ]);
        // El mensaje queda en el historial pero no como último: sólo la búsqueda en mensajes lo encuentra.
        Conversation::whereKey($carla->id)->update(['last_message_content' => 'ok']);

        $ids = fn (string $query) => collect($this->getJson("/api/conversations?{$query}")->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

        $this->assertSame([$maria->id, $pedro->id], $ids('term=María'));
        $this->assertSame([$maria->id], $ids('term='.urlencode('11 5555')));
        $this->assertSame(2, $this->getJson('/api/conversations/counts?view=inbox&term=María')->json('data.views.inbox'));
        // La búsqueda en mensajes trae sólo lo que la lista no encontró.
        $this->assertSame([$carla->id], $ids('search=María&exclude_term=María'));
    }

    private function conversationWith(string $name, string $phone, string $lastMessage): Conversation
    {
        $contact = Contact::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'phone' => $phone, 'source' => 'whatsapp']);

        return Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $contact->id,
            'status' => 'open',
            'last_message_content' => $lastMessage,
        ]);
    }

    private function pipeline(): Pipeline
    {
        return Pipeline::defaultFor($this->tenant->id);
    }

    /** @return Collection<int, PipelineStage> Etapas en curso (sin resultado), en orden. */
    private function stages(): Collection
    {
        return $this->pipeline()->stages()->whereNull('outcome')->orderBy('sort_order')->get();
    }

    private function column(array $board, int $stageId): array
    {
        return collect($board['columns'])->firstWhere('stage_id', $stageId);
    }

    private function conversation(array $attributes = []): Conversation
    {
        return Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $this->contact()->id,
            'status' => 'open',
            ...$attributes,
        ]);
    }

    private function adReferral(Conversation $conversation, string $adId): void
    {
        AdReferral::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->channel->id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'platform' => 'whatsapp',
            'source_type' => 'ad',
            'ad_id' => $adId,
            'dedupe_key' => uniqid('ref-', true),
            'referred_at' => now(),
        ]);
    }

    private function contact(string $name = 'Juan'): Contact
    {
        return Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'phone' => '+549'.fake()->numerify('##########'),
            'source' => 'whatsapp',
        ]);
    }

    private function opportunity(
        PipelineStage $stage,
        float $value = 0,
        string $status = 'open',
        ?Conversation $conversation = null,
        string $contactName = 'Juan',
    ): Opportunity {
        $opportunity = Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $conversation?->contact_id ?? $this->contact($contactName)->id,
            'conversation_id' => $conversation?->id,
            'pipeline_stage_id' => $stage->id,
            'title' => 'Venta',
            'value' => $value,
        ]);
        // El estado lo deriva la etapa al guardar; se fija después para armar cada caso.
        $opportunity->forceFill(['status' => $status])->save();

        return $opportunity;
    }
}

<?php

namespace Tests\Feature\Api;

use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsNotificationWorkspace;
use Tests\TestCase;

/**
 * Selector de Períodos (V5.28) en Contactos (por alta o por último mensaje) y
 * en Chats (por último mensaje): se filtra en el back, así funciona con la
 * paginación, los conteos y "Saltar a".
 */
class PeriodListFiltersTest extends TestCase
{
    use BuildsNotificationWorkspace, RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private Conversation $base;

    protected function setUp(): void
    {
        parent::setUp();
        // Miércoles 23/12/2026 11:00 en Buenos Aires.
        $this->travelTo(CarbonImmutable::parse('2026-12-23 11:00:00'));

        $this->tenant = $this->createWorkspace();
        $this->owner = $this->addMember($this->tenant, 'Owner');
        // "Jane Doe": alta ahora, chat creado ahora y sin mensajes.
        $this->base = $this->createConversation($this->tenant, $this->owner);
    }

    private function contact(string $name, string $createdAt): Contact
    {
        $contact = Contact::create(['tenant_id' => $this->tenant->id, 'name' => $name, 'source' => 'manual', 'custom_data' => []]);
        $contact->forceFill(['created_at' => $createdAt])->saveQuietly();

        return $contact;
    }

    private function chat(Contact $contact, string $lastMessageAt): Conversation
    {
        $conversation = Conversation::create([
            'tenant_id' => $this->tenant->id,
            'channel_id' => $this->base->channel_id,
            'contact_id' => $contact->id,
            'status' => 'open',
        ]);
        $conversation->forceFill(['last_message_at' => $lastMessageAt, 'created_at' => '2026-01-01 10:00:00'])->saveQuietly();

        return $conversation;
    }

    private function seedPeople(): array
    {
        $newToday = $this->contact('Alta hoy', '2026-12-23 09:00:00');
        $lastMonth = $this->contact('Alta mes pasado', '2026-11-15 10:00:00');
        $this->chat($lastMonth, '2026-12-23 08:00:00');
        $old = $this->contact('Viejo', '2025-01-01 10:00:00');
        $this->chat($old, '2026-12-01 10:00:00');
        $this->chat($old, '2026-12-22 18:00:00');

        return [$newToday, $lastMonth, $old];
    }

    /** @return list<string> */
    private function contactNames(string $query): array
    {
        return collect($this->getJson('/api/contacts?per_page=50'.$query)->assertOk()->json('data'))->pluck('name')->sort()->values()->all();
    }

    public function test_contacts_filter_by_creation_or_last_message(): void
    {
        $this->seedPeople();
        Sanctum::actingAs($this->owner);

        $this->assertSame(['Alta hoy', 'Alta mes pasado', 'Jane Doe', 'Viejo'], $this->contactNames(''));
        $this->assertSame(['Alta hoy', 'Alta mes pasado', 'Jane Doe', 'Viejo'], $this->contactNames('&periodo=historico'));
        $this->assertSame(['Alta hoy', 'Jane Doe'], $this->contactNames('&periodo=hoy'));
        $this->assertSame(['Alta hoy', 'Jane Doe'], $this->contactNames('&periodo=hoy&fecha=alta'));
        $this->assertSame(['Alta mes pasado'], $this->contactNames('&periodo=mes-pasado'));
        // Último mensaje: el más reciente de todos sus chats; sin mensajes no entra.
        $this->assertSame(['Alta mes pasado'], $this->contactNames('&periodo=hoy&fecha=mensaje'));
        $this->assertSame(['Viejo'], $this->contactNames('&periodo=ayer&fecha=mensaje'));
        $this->assertSame([], $this->contactNames('&periodo=quincena-anterior&fecha=mensaje'));
        $this->assertSame(['Alta mes pasado', 'Viejo'], $this->contactNames('&periodo=esta-semana&fecha=mensaje'));
        $this->assertSame(['Alta hoy', 'Jane Doe'], $this->contactNames('&periodo=personalizado&desde=2026-12-23'));

        $this->getJson('/api/contacts?periodo=hoy&fecha=otra')->assertUnprocessable();
        $this->getJson('/api/contacts?periodo=manana')->assertUnprocessable();
        $this->getJson('/api/contacts?periodo=personalizado&desde=23/12/2026')->assertUnprocessable();
    }

    public function test_contacts_pagination_counts_and_jump_to_use_the_same_period(): void
    {
        $this->seedPeople();
        Sanctum::actingAs($this->owner);

        $this->getJson('/api/contacts?per_page=1&page=2&periodo=hoy&sort_by=name&sort_dir=asc')
            ->assertOk()
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.name', 'Jane Doe');

        $this->getJson('/api/contacts/locate?per_page=1&periodo=hoy&sort_by=name&sort_dir=asc&letter=j')
            ->assertOk()
            ->assertJsonPath('data.total', 2)
            ->assertJsonPath('data.page', 2)
            ->assertJsonPath('data.exact', true);

        $this->getJson('/api/contacts/stage-counts?periodo=hoy')->assertOk()->assertJsonPath('data.none', 2);
    }

    public function test_chats_filter_by_last_message_in_list_counts_and_bulk_selection(): void
    {
        [, $lastMonth, $old] = $this->seedPeople();
        Sanctum::actingAs($this->owner);
        $ids = fn (string $query) => collect($this->getJson('/api/conversations?per_page=50'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
        $chatOf = fn (Contact $contact) => Conversation::where('contact_id', $contact->id)->orderByDesc('last_message_at')->value('id');

        $this->assertCount(4, $ids(''));
        $this->assertCount(4, $ids('&periodo=historico'));
        // Sin mensajes cuenta desde que se creó el chat (mismo orden que la bandeja).
        $this->assertSame(collect([$this->base->id, $chatOf($lastMonth)])->sort()->values()->all(), $ids('&periodo=hoy'));
        $this->assertSame([$chatOf($old)], $ids('&periodo=ayer'));
        $this->assertCount(4, $ids('&periodo=este-mes'));
        $this->assertCount(4, $ids('&periodo=este-mes&cursor_mode=1'));

        $this->getJson('/api/conversations/counts?view=inbox&periodo=ayer')->assertOk()->assertJsonPath('data.views.inbox', 1);
        $this->getJson('/api/conversations?periodo=semana')->assertUnprocessable();
    }
}

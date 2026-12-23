<?php

namespace Tests\Feature;

use App\Enums\NotificationType;
use App\Enums\ScheduledMessageStatus;
use App\Enums\TaskStatus;
use App\Jobs\ReleaseAwaitingRepliesJob;
use App\Jobs\SendScheduledMessageJob;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Pipeline;
use App\Models\PipelineStage;
use App\Models\ScheduledMessage;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\Notifications\DomainNotifier;
use App\Services\OutsideWindowService;
use App\Support\Birthdays;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsNotificationWorkspace;
use Tests\TestCase;

class MyDayTest extends TestCase
{
    use BuildsNotificationWorkspace, RefreshDatabase;

    private Tenant $tenant;

    private User $owner;

    private User $seller;

    private User $otherSeller;

    private Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 11:00:00'));

        $this->tenant = $this->createWorkspace();
        $this->owner = $this->addMember($this->tenant, 'Owner');
        $this->seller = $this->addMember($this->tenant, 'Member');
        $this->otherSeller = $this->addMember($this->tenant, 'Member');
        $this->conversation = $this->createConversation($this->tenant, $this->owner);
        $this->seller->channels()->attach($this->conversation->channel_id);
        $this->otherSeller->channels()->attach($this->conversation->channel_id);
    }

    private function task(User $assignee, string $name, $deadline, TaskStatus $status = TaskStatus::NEW): Task
    {
        return Task::create([
            'tenant_id' => $this->tenant->id,
            'assigned_to' => $assignee->id,
            'name' => $name,
            'status' => $status->value,
            'deadline' => $deadline,
        ]);
    }

    private function contact(string $name, ?string $birthday): Contact
    {
        return Contact::create([
            'tenant_id' => $this->tenant->id,
            'name' => $name,
            'source' => 'manual',
            'custom_data' => $birthday === null ? [] : ['cumpleanos' => $birthday],
        ]);
    }

    private function opportunity(User $assignee, Contact $contact, $lastActivity): Opportunity
    {
        $stage = PipelineStage::withoutGlobalScopes()
            ->where('pipeline_id', Pipeline::defaultFor($this->tenant->id)->id)
            ->orderBy('sort_order')
            ->first();

        return Opportunity::create([
            'tenant_id' => $this->tenant->id,
            'contact_id' => $contact->id,
            'pipeline_stage_id' => $stage->id,
            'assigned_to' => $assignee->id,
            'title' => 'Op '.$contact->name,
            'status' => 'open',
            'source_type' => 'manual',
            'value' => 1000,
            'last_activity_at' => $lastActivity,
        ]);
    }

    public function test_seller_sees_only_their_own_day(): void
    {
        $this->task($this->seller, 'Llamar ayer', now()->subDay());
        $this->task($this->seller, 'Mandar presupuesto', now()->addHours(3));
        $this->task($this->seller, 'Mañana', now()->addDay());
        $this->task($this->seller, 'Hecha', now()->subHour(), TaskStatus::DONE);
        $this->task($this->otherSeller, 'De otro', now()->subDay());

        $this->conversation->forceFill([
            'assigned_to' => $this->seller->id,
            'awaiting_reply_since' => now()->subMinutes(30),
        ])->save();

        $mine = $this->contact('Lucía', '1990-12-25');
        $this->contact('Sin vínculo', '1985-12-23');
        $this->opportunity($this->seller, $mine, now()->subDays(20));
        $this->opportunity($this->otherSeller, $this->contact('Pedro', null), now()->subDays(20));

        Sanctum::actingAs($this->seller);
        $response = $this->getJson('/api/my-day?owner='.$this->otherSeller->id)->assertOk();

        $response->assertJsonPath('scope.team', false)
            ->assertJsonPath('scope.owner_id', $this->seller->id)
            ->assertJsonCount(0, 'sellers')
            ->assertJsonPath('tasks.overdue_count', 1)
            ->assertJsonPath('tasks.overdue.0.name', 'Llamar ayer')
            ->assertJsonPath('tasks.today_count', 1)
            ->assertJsonPath('tasks.today.0.name', 'Mandar presupuesto')
            ->assertJsonPath('waiting_chats.total', 1)
            ->assertJsonPath('waiting_chats.items.0.conversation_id', $this->conversation->id)
            ->assertJsonPath('stalled_opportunities.total', 1)
            ->assertJsonPath('stalled_opportunities.items.0.contact_name', 'Lucía')
            ->assertJsonPath('stalled_opportunities.stale_after_days', 14)
            ->assertJsonCount(0, 'birthdays.today')
            ->assertJsonPath('birthdays.week.0.name', 'Lucía')
            ->assertJsonPath('birthdays.week.0.date', '2026-12-25')
            ->assertJsonPath('birthdays.week.0.age', 36)
            ->assertJsonPath('funnel.open_count', 1);
    }

    public function test_owner_sees_the_team_and_can_filter_by_seller(): void
    {
        $this->task($this->seller, 'Del vendedor', now()->subDay());
        $this->task($this->otherSeller, 'Del otro', now()->subDay());
        $this->contact('Cumple hoy', '23/12/1980');

        Sanctum::actingAs($this->owner);
        $this->getJson('/api/my-day')
            ->assertOk()
            ->assertJsonPath('scope.team', true)
            ->assertJsonPath('scope.owner_id', null)
            ->assertJsonCount(3, 'sellers')
            ->assertJsonPath('tasks.overdue_count', 2)
            ->assertJsonPath('birthdays.today.0.name', 'Cumple hoy');

        $this->getJson('/api/my-day?owner='.$this->otherSeller->id)
            ->assertJsonPath('scope.owner_id', $this->otherSeller->id)
            ->assertJsonPath('tasks.overdue_count', 1)
            ->assertJsonPath('tasks.overdue.0.name', 'Del otro');
    }

    public function test_period_changes_the_tasks_and_birthdays_looked_at(): void
    {
        // Miércoles 23/12/2026 11:00: la semana va del lunes 21 al domingo 27.
        $this->task($this->seller, 'Vieja', '2026-12-10 10:00:00');
        $this->task($this->seller, 'Ayer', '2026-12-22 10:00:00');
        $this->task($this->seller, 'Hoy tarde', '2026-12-23 15:00:00');
        $this->task($this->seller, 'Mañana', '2026-12-24 10:00:00');
        $this->task($this->seller, 'Viernes', '2026-12-25 10:00:00');
        $this->task($this->seller, 'Próxima semana', '2026-12-29 10:00:00');
        $this->task($this->seller, 'Hecha mañana', '2026-12-24 12:00:00', TaskStatus::DONE);
        $this->contact('Cumple ayer', '1990-12-22');
        $this->contact('Cumple hoy', '23/12/1980');
        $this->contact('Cumple el 30', '1990-12-30');

        Sanctum::actingAs($this->owner);
        $day = fn (string $query = '') => $this->getJson('/api/my-day'.$query)->assertOk();
        $names = fn ($response, string $key) => collect($response->json($key))->pluck('name')->all();

        $today = $day();
        $today->assertJsonPath('period.periodo', 'hoy')
            ->assertJsonPath('tasks.overdue_count', 2)
            ->assertJsonPath('tasks.today_count', 1)
            ->assertJsonPath('tasks.today.0.name', 'Hoy tarde')
            ->assertJsonPath('birthdays.today.0.name', 'Cumple hoy');
        $this->assertSame([], $names($today, 'birthdays.week'));

        $tomorrow = $day('?periodo=manana');
        $tomorrow->assertJsonPath('period.periodo', 'manana')->assertJsonPath('tasks.overdue_count', 2);
        $this->assertSame(['Mañana'], $names($tomorrow, 'tasks.today'));

        $week = $day('?periodo=esta-semana');
        $this->assertSame(['Hoy tarde', 'Mañana', 'Viernes'], $names($week, 'tasks.today'));
        $this->assertSame(['Cumple ayer'], $names($week, 'birthdays.week'));

        $next = $day('?periodo=proxima-semana');
        $this->assertSame(['Próxima semana'], $names($next, 'tasks.today'));
        $this->assertSame(['Cumple el 30'], $names($next, 'birthdays.week'));
        $this->assertSame([], $names($next, 'birthdays.today'));

        // Un período que ya terminó: sólo lo que quedó vencido de ese período.
        $yesterday = $day('?periodo=ayer');
        $yesterday->assertJsonPath('tasks.today_count', 0)->assertJsonPath('tasks.overdue_count', 1);
        $this->assertSame(['Ayer'], $names($yesterday, 'tasks.overdue'));
        $this->assertSame(['Cumple ayer'], $names($yesterday, 'birthdays.week'));

        $day('?periodo=vencidas')->assertJsonPath('tasks.overdue_count', 2)->assertJsonPath('tasks.today_count', 0);
        $day('?periodo=historico')->assertJsonPath('tasks.overdue_count', 2)->assertJsonPath('tasks.today_count', 4);
        $this->assertSame(['Mañana', 'Viernes'], $names($day('?periodo=personalizado&desde=2026-12-24&hasta=2026-12-25'), 'tasks.today'));
        $this->getJson('/api/my-day?periodo=pasado-manana')->assertUnprocessable();
    }

    public function test_queued_messages_outside_24h_are_listed_for_their_author(): void
    {
        ScheduledMessage::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'user_id' => $this->seller->id,
            'message_type' => 'text',
            'content' => 'Hola, ¿pudiste ver la propuesta?',
            'status' => ScheduledMessageStatus::AwaitingReply,
        ]);

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/my-day')
            ->assertJsonPath('queued_messages.total', 1)
            ->assertJsonPath('queued_messages.items.0.conversation_id', $this->conversation->id);

        Sanctum::actingAs($this->otherSeller);
        $this->getJson('/api/my-day')->assertJsonPath('queued_messages.total', 0);
    }

    public function test_birthday_helper_parses_both_formats_and_leap_days(): void
    {
        $today = CarbonImmutable::parse('2027-02-28');
        $this->assertSame('2027-02-28', Birthdays::next('2000-02-29', $today)?->toDateString());
        $this->assertSame('2027-03-01', Birthdays::next('01/03/1990', $today)?->toDateString());
        $this->assertSame('2028-01-10', Birthdays::next('1990-01-10', $today)?->toDateString());
        $this->assertNull(Birthdays::next('sin fecha', $today));
        $this->assertSame(37, Birthdays::age('01/03/1990', CarbonImmutable::parse('2027-03-01')));
    }

    public function test_reminders_command_notifies_tasks_and_birthdays_once(): void
    {
        $this->task($this->seller, 'Vence pronto', now()->addMinutes(30));
        $this->task($this->seller, 'Vencida', now()->subHours(2));
        $this->task($this->seller, 'Vieja', now()->subDays(5));
        $birthday = $this->contact('Lucía', '1990-12-23');
        $this->opportunity($this->seller, $birthday, now());
        $this->contact('Huérfano', '1990-12-23');

        $this->artisan('notifications:my-day-reminders')->assertSuccessful();
        $this->artisan('notifications:my-day-reminders')->assertSuccessful();

        $sellerTypes = UserNotification::withoutGlobalScopes()->where('user_id', $this->seller->id)->pluck('type')->sort()->values()->all();
        $this->assertSame([
            NotificationType::CONTACT_BIRTHDAY->value,
            NotificationType::TASK_DUE_SOON->value,
            NotificationType::TASK_OVERDUE->value,
        ], $sellerTypes);

        // El contacto sin vendedor le avisa al owner.
        $this->assertSame(1, UserNotification::withoutGlobalScopes()
            ->where('user_id', $this->owner->id)
            ->where('type', NotificationType::CONTACT_BIRTHDAY->value)
            ->count());

        // Leída, no vuelve a salir.
        UserNotification::withoutGlobalScopes()->update(['read_at' => now()]);
        $this->artisan('notifications:my-day-reminders')->assertSuccessful();
        $this->assertSame(4, UserNotification::withoutGlobalScopes()->count());
    }

    public function test_release_notifies_the_author_when_queued_messages_go_out(): void
    {
        Bus::fake([SendScheduledMessageJob::class]);
        $message = ScheduledMessage::create([
            'tenant_id' => $this->tenant->id,
            'conversation_id' => $this->conversation->id,
            'user_id' => $this->seller->id,
            'message_type' => 'text',
            'content' => 'Te paso el precio',
            'status' => ScheduledMessageStatus::Sent,
        ]);
        $this->mock(OutsideWindowService::class)->shouldReceive('release')->andReturn([$message->id]);

        (new ReleaseAwaitingRepliesJob($this->conversation->id))->handle(app(OutsideWindowService::class), app(DomainNotifier::class));

        $notification = UserNotification::withoutGlobalScopes()->where('user_id', $this->seller->id)->sole();
        $this->assertSame(NotificationType::SCHEDULED_MESSAGE_RELEASED->value, $notification->type);
        $this->assertSame('/chats?chat='.$this->conversation->id, $notification->data['url']);
        $this->assertSame('Jane Doe', $notification->data['contact_name']);
    }

    public function test_notifications_index_filters_by_type_and_period(): void
    {
        $make = fn (string $type, $at) => tap(UserNotification::withoutGlobalScopes()->create([
            'user_id' => $this->seller->id,
            'tenant_id' => $this->tenant->id,
            'type' => $type,
            'data' => [],
        ]))->forceFill(['created_at' => $at, 'updated_at' => $at])->save();

        $make('task.overdue', now());
        $make('contact.birthday', now());
        $make('task.overdue', now()->subMonths(2));

        Sanctum::actingAs($this->seller);
        $this->getJson('/api/notifications?types[]=task.overdue')->assertJsonCount(2, 'data');
        $this->getJson('/api/notifications?types[]=task.overdue&periodo=este-mes')->assertJsonCount(1, 'data');
        $this->getJson('/api/notifications?periodo=mes&mes=2026-10')->assertJsonCount(1, 'data');
        $this->getJson('/api/notifications?types[]=nope')->assertUnprocessable();
    }
}

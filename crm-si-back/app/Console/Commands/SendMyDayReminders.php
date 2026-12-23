<?php

namespace App\Console\Commands;

use App\Enums\TaskStatus;
use App\Models\Contact;
use App\Models\Task;
use App\Models\Tenant;
use App\Services\Notifications\DomainNotifier;
use App\Support\Birthdays;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Avisos de la campana que salen de "Mi día": tareas por vencer y vencidas, y
 * cumpleaños de hoy. Corre seguido; cada aviso sale una sola vez por usuario
 * (NotificationService::notifyOnce con un group_key por vencimiento o por día).
 */
class SendMyDayReminders extends Command
{
    protected $signature = 'notifications:my-day-reminders';

    protected $description = 'Avisa tareas por vencer y vencidas, y cumpleaños de contactos del día';

    /** "Por vencer": vence dentro de este margen. */
    public const DUE_SOON_MINUTES = 60;

    /** Vencidas: sólo las que vencieron hace poco, para no inundar con atrasos viejos al activar el aviso. */
    public const OVERDUE_LOOKBACK_HOURS = 24;

    /** Hora local desde la que sale el aviso de cumpleaños (no a la medianoche). */
    public const BIRTHDAY_HOUR = 8;

    public function handle(DomainNotifier $notifier): int
    {
        $now = CarbonImmutable::now();
        $tasks = $this->tasks($notifier, $now);
        $birthdays = $now->hour >= self::BIRTHDAY_HOUR ? $this->birthdays($notifier, $now) : 0;

        $this->info("Recordatorios: {$tasks} tareas, {$birthdays} cumpleaños");

        return self::SUCCESS;
    }

    private function tasks(DomainNotifier $notifier, CarbonImmutable $now): int
    {
        $count = 0;
        Task::withoutGlobalScopes()
            ->whereNotNull('assigned_to')
            ->whereNotNull('deadline')
            ->whereNotIn('status', [TaskStatus::DONE->value, TaskStatus::CANCELED->value])
            ->whereBetween('deadline', [$now->subHours(self::OVERDUE_LOOKBACK_HOURS), $now->addMinutes(self::DUE_SOON_MINUTES)])
            ->orderBy('id')
            ->chunkById(200, function ($chunk) use ($notifier, $now, &$count): void {
                foreach ($chunk as $task) {
                    try {
                        $notifier->taskDeadlineReminder($task, $task->deadline->lte($now));
                        $count++;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }

    private function birthdays(DomainNotifier $notifier, CarbonImmutable $now): int
    {
        $count = 0;
        $date = $now->toDateString();
        $tenantIds = Tenant::query()->where('status', 'active')->pluck('id');

        Birthdays::onDays(Contact::withoutGlobalScopes()->whereIn('tenant_id', $tenantIds), [$now])
            ->orderBy('id')
            ->chunkById(200, function ($chunk) use ($notifier, $date, &$count): void {
                $ids = $chunk->pluck('id')->all();
                $conversations = DB::table('conversations')
                    ->whereIn('contact_id', $ids)
                    ->whereNull('archived_at')
                    ->orderByDesc('last_message_at')
                    ->get(['id', 'contact_id', 'assigned_to']);
                $opportunityOwners = DB::table('opportunities')
                    ->whereIn('contact_id', $ids)
                    ->where('status', 'open')
                    ->whereNotNull('assigned_to')
                    ->get(['contact_id', 'assigned_to']);

                foreach ($chunk as $contact) {
                    $own = $conversations->where('contact_id', $contact->id);
                    $userIds = $own->pluck('assigned_to')
                        ->merge($opportunityOwners->where('contact_id', $contact->id)->pluck('assigned_to'))
                        ->filter()
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->values()
                        ->all();

                    try {
                        $notifier->contactBirthday(
                            (int) $contact->tenant_id,
                            (int) $contact->id,
                            (string) ($contact->name ?: $contact->phone ?: '—'),
                            $own->first()?->id,
                            $userIds,
                            $date,
                        );
                        $count++;
                    } catch (Throwable $e) {
                        report($e);
                    }
                }
            });

        return $count;
    }
}

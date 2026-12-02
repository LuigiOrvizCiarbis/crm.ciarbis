<?php

namespace App\Console\Commands;

use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\PipelineStage;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Pasa al modelo "la etapa es de la oportunidad": cada chat con etapa y sin
 * oportunidad recibe una en esa etapa si tuvo actividad reciente; al resto (y a
 * los grupos) se le quita la etapa. Sin eventos: no avisa a Meta ni dispara
 * automatizaciones. Cada cambio queda en opportunity_backfill_entries para
 * poder deshacerlo con --rollback. Se puede correr varias veces.
 */
class MigrateConversationPipelineToOpportunities extends Command
{
    private const CREATED = 'created';

    private const STAGE_CLEARED = 'stage_cleared';

    protected $signature = 'opportunities:migrate-conversation-pipeline
        {--active-days=30 : Chats con actividad en estos días reciben oportunidad; al resto se le quita la etapa}
        {--tenant= : Sólo este tenant}
        {--dry-run : Muestra qué haría, por tenant, sin escribir}
        {--rollback : Deshace lo registrado en opportunity_backfill_entries}';

    protected $description = 'Convierte la etapa de los chats sin oportunidad en oportunidades';

    /** @var array<int, array{created: int, cleared: int}> */
    private array $summary = [];

    public function handle(): int
    {
        return $this->option('rollback') ? $this->rollback() : $this->migrate();
    }

    private function migrate(): int
    {
        $activeSince = now()->subDays((int) $this->option('active-days'));
        $dryRun = (bool) $this->option('dry-run');
        $stages = PipelineStage::withoutGlobalScopes()->get(['id', 'pipeline_id', 'outcome'])->keyBy('id');

        Conversation::withoutGlobalScopes()
            ->with(['contact' => fn ($query) => $query->withoutGlobalScopes()->select('id', 'name')])
            ->whereNotNull('pipeline_stage_id')
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('opportunities')
                ->whereColumn('opportunities.conversation_id', 'conversations.id'))
            ->when($this->option('tenant'), fn ($query, $tenantId) => $query->where('tenant_id', (int) $tenantId))
            ->chunkById(500, function (Collection $conversations) use ($activeSince, $dryRun, $stages): void {
                [$toCreate, $toClear] = $conversations->partition(
                    fn (Conversation $conversation) => $this->keepsStage($conversation, $activeSince)
                );

                if (! $dryRun) {
                    DB::transaction(fn () => Opportunity::withoutEvents(function () use ($toCreate, $toClear, $stages): void {
                        $toCreate->each(fn (Conversation $conversation) => $this->createOpportunity($conversation, $stages));
                        $this->clearStages($toClear);
                    }));
                }

                $toCreate->each(fn (Conversation $conversation) => $this->count($conversation->tenant_id, 'created'));
                $toClear->each(fn (Conversation $conversation) => $this->count($conversation->tenant_id, 'cleared'));
            });

        $this->report($dryRun ? 'Simulación: no se escribió nada.' : 'Migración aplicada.');

        return self::SUCCESS;
    }

    /** Un chat individual con actividad reciente conserva su etapa en una oportunidad. */
    private function keepsStage(Conversation $conversation, CarbonInterface $activeSince): bool
    {
        return ! $conversation->isGroup()
            && $conversation->contact_id !== null
            && $this->lastActivity($conversation)->gte($activeSince);
    }

    private function lastActivity(Conversation $conversation): CarbonInterface
    {
        return $conversation->last_message_at ?? $conversation->created_at;
    }

    private function createOpportunity(Conversation $conversation, Collection $stages): void
    {
        $stage = $stages->get($conversation->pipeline_stage_id);
        $activity = $this->lastActivity($conversation);
        $status = $stage?->outcome ?? ($conversation->archived_at ? 'archived' : 'open');

        $opportunity = (new Opportunity)->forceFill([
            'tenant_id' => $conversation->tenant_id,
            'branch_id' => $conversation->branch_id,
            'contact_id' => $conversation->contact_id,
            'conversation_id' => $conversation->id,
            'pipeline_id' => $stage?->pipeline_id,
            'pipeline_stage_id' => $conversation->pipeline_stage_id,
            'assigned_to' => $conversation->assigned_to,
            'title' => 'Oportunidad - '.($conversation->contact?->name ?? 'Sin nombre'),
            'status' => $status,
            'source_type' => 'conversation',
            'last_activity_at' => $activity,
            'closed_at' => in_array($status, ['won', 'lost'], true) ? $activity : null,
            'created_at' => $conversation->created_at,
            'updated_at' => $activity,
        ]);
        $opportunity->save();

        $this->record($conversation, self::CREATED, $opportunity->id);
    }

    /** Update masivo a propósito: quitar la etapa no debe disparar automatizaciones. */
    private function clearStages(Collection $conversations): void
    {
        if ($conversations->isEmpty()) {
            return;
        }

        $conversations->each(fn (Conversation $conversation) => $this->record($conversation, self::STAGE_CLEARED));
        DB::table('conversations')->whereIn('id', $conversations->modelKeys())->update(['pipeline_stage_id' => null]);
    }

    private function record(Conversation $conversation, string $action, ?int $opportunityId = null): void
    {
        DB::table('opportunity_backfill_entries')->insert([
            'tenant_id' => $conversation->tenant_id,
            'conversation_id' => $conversation->id,
            'action' => $action,
            'opportunity_id' => $opportunityId,
            'previous_stage_id' => $action === self::STAGE_CLEARED ? $conversation->pipeline_stage_id : null,
            'created_at' => now(),
        ]);
    }

    /**
     * Borra las oportunidades creadas (con sus etiquetas: la base no las borra
     * en cascada) y devuelve la etapa a los chats que siguen sin una.
     */
    private function rollback(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        DB::table('opportunity_backfill_entries')
            ->when($this->option('tenant'), fn ($query, $tenantId) => $query->where('tenant_id', (int) $tenantId))
            ->orderBy('id')
            ->chunkById(500, function ($entries) use ($dryRun): void {
                $entries->each(fn ($entry) => $this->count($entry->tenant_id, $entry->action === self::CREATED ? 'created' : 'cleared'));
                if (! $dryRun) {
                    DB::transaction(fn () => $this->undo($entries));
                }
            });

        $this->report($dryRun ? 'Simulación del rollback: no se escribió nada.' : 'Rollback aplicado.');

        return self::SUCCESS;
    }

    private function undo($entries): void
    {
        $opportunityIds = $entries->where('action', self::CREATED)->pluck('opportunity_id')->all();
        DB::table('taggables')
            ->where('taggable_type', (new Opportunity)->getMorphClass())
            ->whereIn('taggable_id', $opportunityIds)
            ->delete();
        DB::table('opportunities')->whereIn('id', $opportunityIds)->delete();

        $entries->where('action', self::STAGE_CLEARED)->groupBy('previous_stage_id')
            ->each(fn ($cleared, $stageId) => DB::table('conversations')
                ->whereIn('id', $cleared->pluck('conversation_id'))
                ->whereNull('pipeline_stage_id')
                ->update(['pipeline_stage_id' => $stageId]));

        DB::table('opportunity_backfill_entries')->whereIn('id', $entries->pluck('id'))->delete();
    }

    private function count(int $tenantId, string $key): void
    {
        $this->summary[$tenantId] ??= ['created' => 0, 'cleared' => 0];
        $this->summary[$tenantId][$key]++;
    }

    private function report(string $headline): void
    {
        ksort($this->summary);
        $this->info($headline);
        $this->table(
            ['Tenant', 'Oportunidades', 'Chats sin etapa'],
            array_map(fn ($tenantId, $row) => [$tenantId, $row['created'], $row['cleared']], array_keys($this->summary), $this->summary),
        );
    }
}

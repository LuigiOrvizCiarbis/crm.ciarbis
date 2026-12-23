<?php

namespace App\Console\Commands;

use App\Models\Contact;
use App\Models\ContactField;
use App\Models\Conversation;
use App\Models\Opportunity;
use App\Models\Tenant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Achica una cuenta demo: deja `--keep` contactos y borra el resto con sus
 * chats, mensajes, oportunidades, tareas, notas y etiquetas, sin huérfanos.
 *
 * Se conservan primero los que tienen facturas (no se pueden borrar), después
 * los que tienen oportunidades, después los que tienen un chat reciente
 * (--recent-days) y por último los de actividad más reciente. Entre iguales decide un orden pseudoazar fijo
 * (--seed), así la simulación y el borrado eligen los mismos contactos.
 *
 * Sin --apply es una simulación. Con --apply hay que confirmar el nombre
 * exacto del tenant con --confirm, para no borrar la cuenta equivocada.
 * Volver a correrlo con el mismo --keep no borra nada más.
 */
class PruneDemoContacts extends Command
{
    protected $signature = 'contacts:prune-demo
        {tenant : id del tenant}
        {--keep=1000 : contactos que quedan}
        {--recent-days=90 : un chat con actividad en estos días cuenta como reciente}
        {--seed=demo : semilla del orden entre contactos con la misma actividad}
        {--dry-run : simulación (es lo que hace sin --apply)}
        {--apply : borrar de verdad}
        {--confirm= : nombre exacto del tenant, obligatorio con --apply}';

    protected $description = 'Deja N contactos en una cuenta demo y borra el resto con sus chats, mensajes, oportunidades y tareas (simulación salvo --apply)';

    private const CHUNK = 500;

    public function handle(): int
    {
        $tenant = Tenant::find((int) $this->argument('tenant'));
        $keep = max(0, (int) $this->option('keep'));
        $apply = (bool) $this->option('apply') && ! $this->option('dry-run');

        if (! $tenant) {
            $this->error('No existe ese tenant.');

            return self::FAILURE;
        }
        if ($apply && $this->option('confirm') !== $tenant->name) {
            $this->error("Para borrar hay que confirmar el nombre exacto: --confirm=\"{$tenant->name}\"");

            return self::FAILURE;
        }

        $ranked = $this->rank($tenant->id);
        $kept = $ranked->take($keep);
        $doomed = $ranked->slice($keep)->filter(fn (array $c) => ! $c['invoices'])->pluck('id')->values();

        $this->info("Tenant {$tenant->id} \"{$tenant->name}\": {$ranked->count()} contactos; quedan {$kept->count()}, se borran {$doomed->count()}.");
        $this->line(sprintf(
            'Entre los que quedan: %d con facturas, %d con oportunidades, %d con chat reciente, %d con algún chat.',
            $kept->where('invoices', true)->count(),
            $kept->where('opportunities', '>', 0)->count(),
            $kept->where('recent_chat', true)->count(),
            $kept->whereNotNull('last_chat')->count(),
        ));

        $totals = $this->impact($tenant->id, $doomed);
        $this->table(['Se borran', 'Cantidad'], collect($totals)->map(fn ($n, $what) => [$what, $n])->values()->all());

        if (! $apply) {
            $this->comment('Simulación: no se borró nada. Para borrar: --apply --confirm="'.$tenant->name.'".');

            return self::SUCCESS;
        }

        foreach ($doomed->chunk(self::CHUNK) as $ids) {
            DB::transaction(fn () => $this->deleteChunk($tenant->id, $ids->values()->all()));
        }
        ContactField::clearTenantCache($tenant->id);

        $this->info("Listo: quedan {$this->countContacts($tenant->id)} contactos.");

        return self::SUCCESS;
    }

    /**
     * Contactos del tenant del más valioso para la demo al menos valioso.
     *
     * @return Collection<int, array{id: int, invoices: bool, opportunities: int, last_chat: string|null, recent_chat: bool, activity: string|null, tie: int}>
     */
    private function rank(int $tenantId): Collection
    {
        $lastChat = DB::table('conversations')->where('tenant_id', $tenantId)
            ->groupBy('contact_id')->selectRaw('contact_id, MAX(COALESCE(last_message_at, updated_at)) AS at')
            ->pluck('at', 'contact_id');
        $opportunities = DB::table('opportunities')->where('tenant_id', $tenantId)
            ->groupBy('contact_id')->selectRaw('contact_id, COUNT(*) AS n')->pluck('n', 'contact_id');
        $withInvoices = collect(['invoices', 'invoice_recurrences'])
            ->filter(fn (string $table) => Schema::hasTable($table))
            ->flatMap(fn (string $table) => DB::table($table)->where('tenant_id', $tenantId)->whereNotNull('contact_id')->distinct()->pluck('contact_id'))
            ->flip();
        $seed = (string) $this->option('seed');
        $recentSince = now()->subDays(max(0, (int) $this->option('recent-days')))->toDateTimeString();

        return DB::table('contacts')->where('tenant_id', $tenantId)->get(['id', 'updated_at'])
            ->map(fn ($c) => [
                'id' => (int) $c->id,
                'invoices' => $withInvoices->has($c->id),
                'opportunities' => (int) ($opportunities[$c->id] ?? 0),
                'last_chat' => $lastChat[$c->id] ?? null,
                'recent_chat' => isset($lastChat[$c->id]) && (string) $lastChat[$c->id] >= $recentSince,
                'activity' => max((string) ($lastChat[$c->id] ?? ''), (string) $c->updated_at) ?: null,
                'tie' => crc32($seed.':'.$c->id),
            ])
            ->sort(fn (array $a, array $b) => [$b['invoices'], $b['opportunities'] > 0, $b['recent_chat'], (string) $b['activity'], $a['tie']]
                <=> [$a['invoices'], $a['opportunities'] > 0, $a['recent_chat'], (string) $a['activity'], $b['tie']])
            ->values();
    }

    /**
     * @param  Collection<int, int>  $contactIds
     * @return array<string, int>
     */
    private function impact(int $tenantId, Collection $contactIds): array
    {
        $totals = ['contactos' => $contactIds->count(), 'chats' => 0, 'mensajes' => 0, 'oportunidades' => 0, 'tareas' => 0, 'notas' => 0, 'etiquetas asignadas' => 0];

        foreach ($contactIds->chunk(self::CHUNK) as $ids) {
            [$conversations, $opportunities] = $this->related($tenantId, $ids->values()->all());
            $totals['chats'] += count($conversations);
            $totals['oportunidades'] += count($opportunities);
            $totals['mensajes'] += DB::table('messages')->whereIn('conversation_id', $conversations)->count();
            $totals['tareas'] += $this->tasks($tenantId, $ids->values()->all(), $conversations, $opportunities)->count();
            if (Schema::hasTable('notes')) {
                $totals['notas'] += $this->notes($ids->values()->all(), $conversations)->count();
            }
            if (Schema::hasTable('taggables')) {
                $totals['etiquetas asignadas'] += $this->taggables($ids->values()->all(), $conversations, $opportunities)->count();
            }
        }

        return $totals;
    }

    /**
     * Borra un lote: primero lo que con un SET NULL quedaría huérfano (tareas,
     * notas, mensajes, etiquetas), después oportunidades, chats y contactos.
     * El resto (reacciones, traducciones, cambios de etapa…) cae en cascada.
     *
     * @param  list<int>  $contactIds
     */
    private function deleteChunk(int $tenantId, array $contactIds): void
    {
        [$conversations, $opportunities] = $this->related($tenantId, $contactIds);

        $this->tasks($tenantId, $contactIds, $conversations, $opportunities)->delete();
        if (Schema::hasTable('notes')) {
            $this->notes($contactIds, $conversations)->delete();
        }
        // Llamadas, reuniones y videollamadas: mismas relaciones que las notas, más la oportunidad.
        if (Schema::hasTable('activities')) {
            DB::table('activities')->where(fn ($q) => $q->whereIn('contact_id', $contactIds)->orWhereIn('conversation_id', $conversations)->orWhereIn('opportunity_id', $opportunities))->delete();
        }
        if (Schema::hasTable('taggables')) {
            $this->taggables($contactIds, $conversations, $opportunities)->delete();
        }
        if (Schema::hasTable('opportunity_backfill_entries')) {
            DB::table('opportunity_backfill_entries')
                ->where(fn ($q) => $q->whereIn('conversation_id', $conversations)->orWhereIn('opportunity_id', $opportunities))
                ->delete();
        }
        // messages.conversation_id es SET NULL: sin esto quedarían mensajes sueltos.
        DB::table('messages')->whereIn('conversation_id', $conversations)->delete();
        DB::table('opportunities')->whereIn('id', $opportunities)->delete();
        DB::table('conversations')->whereIn('id', $conversations)->delete();
        DB::table('contacts')->where('tenant_id', $tenantId)->whereIn('id', $contactIds)->delete();
    }

    /**
     * @param  list<int>  $contactIds
     * @return array{0: list<int>, 1: list<int>}
     */
    private function related(int $tenantId, array $contactIds): array
    {
        return [
            DB::table('conversations')->where('tenant_id', $tenantId)->whereIn('contact_id', $contactIds)->pluck('id')->map(fn ($id) => (int) $id)->all(),
            DB::table('opportunities')->where('tenant_id', $tenantId)->whereIn('contact_id', $contactIds)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ];
    }

    private function tasks(int $tenantId, array $contactIds, array $conversations, array $opportunities)
    {
        return DB::table('tasks')->where('tenant_id', $tenantId)->where(fn ($q) => $q
            ->whereIn('contact_id', $contactIds)
            ->orWhereIn('conversation_id', $conversations)
            ->orWhereIn('opportunity_id', $opportunities));
    }

    private function notes(array $contactIds, array $conversations)
    {
        return DB::table('notes')->where(fn ($q) => $q->whereIn('contact_id', $contactIds)->orWhereIn('conversation_id', $conversations));
    }

    private function taggables(array $contactIds, array $conversations, array $opportunities)
    {
        return DB::table('taggables')->where(fn ($q) => $q
            ->where(fn ($w) => $w->where('taggable_type', (new Contact)->getMorphClass())->whereIn('taggable_id', $contactIds))
            ->orWhere(fn ($w) => $w->where('taggable_type', (new Conversation)->getMorphClass())->whereIn('taggable_id', $conversations))
            ->orWhere(fn ($w) => $w->where('taggable_type', (new Opportunity)->getMorphClass())->whereIn('taggable_id', $opportunities)));
    }

    private function countContacts(int $tenantId): int
    {
        return DB::table('contacts')->where('tenant_id', $tenantId)->count();
    }
}

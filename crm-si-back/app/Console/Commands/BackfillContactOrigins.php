<?php

namespace App\Console\Commands;

use App\Enums\ChannelType;
use App\Models\ContactOrigin;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Llena el Origen de los contactos existentes (idempotente):
 *  - Con chat: el canal de su primera conversación.
 *  - De la agenda de WhatsApp (source whatsapp, sin chat): el número que la
 *    sincronizó si se puede saber sin dudas: el único WhatsApp del tenant, el
 *    único que sincronizó agenda, o el único cuya primera hora de
 *    sincronización contiene el alta del contacto. Si no, "Agenda de WhatsApp
 *    (número sin identificar)".
 *  - Cargados a mano (source manual, sin chat): "Importado" si nacieron en
 *    lote (20 o más contactos creados en el mismo segundo); si no, "Manual".
 * No pisa un canal ni un origen propio ya elegido. Sólo pasa de Manual a
 * Importado a los que nacieron en lote, porque la migración de V5.15 les puso
 * Manual a todos.
 */
class BackfillContactOrigins extends Command
{
    protected $signature = 'contacts:backfill-origins
        {--tenant=* : Ids de tenant (por defecto, todos)}
        {--dry-run : Muestra los conteos sin cambiar nada}';

    protected $description = 'Llena el Origen de los contactos existentes con el canal de su primera conversación, la agenda de WhatsApp, Importado o Manual';

    /** Contactos creados en el mismo segundo a partir de los cuales se considera una importación. */
    public const BATCH_SIZE = 20;

    /** Ventana de la importación inicial de la agenda de un número. */
    private const AGENDA_BEFORE_MINUTES = 2;

    private const AGENDA_AFTER_MINUTES = 60;

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tenantIds = array_map('intval', (array) $this->option('tenant'));
        $tenants = DB::table('tenants')
            ->when($tenantIds !== [], fn ($q) => $q->whereIn('id', $tenantIds))
            ->orderBy('id')
            ->get(['id', 'name']);

        if ($tenants->isEmpty()) {
            $this->error('No hay tenants con esos ids.');

            return self::FAILURE;
        }

        $summary = [];
        foreach ($tenants as $tenant) {
            $summary[] = $this->backfillTenant((int) $tenant->id, (string) $tenant->name, $dryRun);
        }

        $this->newLine();
        $this->info($dryRun ? 'RESUMEN (simulación: no se cambió nada)' : 'RESUMEN');
        $this->table(
            ['Tenant', 'Contactos', 'Por 1er chat', 'Por agenda', 'Agenda sin número', 'Importado', 'Manual', 'Ya tenían', 'Sin dato', 'Con chat en varios canales'],
            $summary,
        );

        return self::SUCCESS;
    }

    /** @return list<int|string> */
    private function backfillTenant(int $tenantId, string $name, bool $dryRun): array
    {
        $manualId = DB::table('contact_origins')->where('tenant_id', $tenantId)->where('kind', ContactOrigin::KIND_MANUAL)->orderBy('id')->value('id');
        $manualId = $manualId !== null ? (int) $manualId : null;

        $channels = DB::table('channels')->where('tenant_id', $tenantId)->get(['id', 'name', 'type'])->keyBy('id');
        $firstChat = $this->firstChatChannels($tenantId);
        $chatChannelCounts = DB::table('conversations')->where('tenant_id', $tenantId)->whereNotNull('channel_id')->whereNotNull('contact_id')
            ->groupBy('contact_id')->havingRaw('COUNT(DISTINCT channel_id) > 1')->select('contact_id')->get()->count();
        $batchSeconds = DB::table('contacts')->where('tenant_id', $tenantId)->groupBy('created_at')
            ->havingRaw('COUNT(*) >= ?', [self::BATCH_SIZE])->pluck('created_at')->map(fn ($at) => (string) $at)->flip();
        $agenda = $this->agendaResolver($tenantId);

        /** @var array<string, list<int>> $plan  "c:<canal>" | "imported" | "manual" | "agenda" => ids */
        $plan = [];
        $stats = ['total' => 0, 'chat' => 0, 'agenda_channel' => 0, 'agenda_unknown' => 0, 'imported' => 0, 'manual' => 0, 'kept' => 0, 'nodata' => 0];
        /** @var array<string, int> $final  etiqueta → contactos después del backfill */
        $final = [];
        /** @var array<string, int> $byChannel  etiqueta → contactos que se le asignan */
        $assigned = [];

        $originNames = DB::table('contact_origins')->where('tenant_id', $tenantId)->pluck('name', 'id');
        $channelLabel = fn (int $id) => isset($channels[$id])
            ? sprintf('%s "%s" (#%d)', ChannelType::tryFrom((int) $channels[$id]->type)?->name ?? 'Canal', $channels[$id]->name, $id)
            : "Canal #{$id}";

        DB::table('contacts')->where('tenant_id', $tenantId)
            ->select(['id', 'source', 'created_at', 'origin_channel_id', 'contact_origin_id'])
            ->orderBy('id')
            ->chunk(2000, function ($contacts) use (&$plan, &$stats, &$final, &$assigned, $manualId, $firstChat, $batchSeconds, $agenda, $channelLabel, $originNames) {
                foreach ($contacts as $contact) {
                    $stats['total']++;
                    $id = (int) $contact->id;
                    $hasChat = isset($firstChat[$id]);
                    $currentOrigin = $contact->contact_origin_id !== null ? (int) $contact->contact_origin_id : null;

                    $target = null;
                    $bucket = null;
                    if ($contact->origin_channel_id !== null) {
                        $bucket = 'kept';
                    } elseif ($currentOrigin !== null && $currentOrigin !== $manualId) {
                        $bucket = 'kept';
                    } elseif ($currentOrigin === $manualId && $currentOrigin !== null) {
                        // Manual: sólo pasa a Importado si no tiene chat y nació en lote.
                        if (! $hasChat && $contact->source === 'manual' && $batchSeconds->has((string) $contact->created_at)) {
                            [$target, $bucket] = ['imported', 'imported'];
                        } else {
                            $bucket = 'kept';
                        }
                    } elseif ($hasChat) {
                        [$target, $bucket] = ['c:'.$firstChat[$id], 'chat'];
                    } elseif ($contact->source === 'whatsapp') {
                        $channelId = $agenda((string) $contact->created_at);
                        [$target, $bucket] = $channelId !== null ? ['c:'.$channelId, 'agenda_channel'] : ['agenda', 'agenda_unknown'];
                    } elseif ($contact->source === 'manual' || $contact->source === null || $contact->source === '') {
                        $target = $batchSeconds->has((string) $contact->created_at) ? 'imported' : 'manual';
                        $bucket = $target;
                    } else {
                        $bucket = 'nodata';
                    }

                    $stats[$bucket]++;
                    if ($target !== null) {
                        $plan[$target][] = $id;
                    }

                    // Cómo queda: el destino nuevo o lo que ya tenía.
                    $label = match (true) {
                        $target !== null && str_starts_with($target, 'c:') => $channelLabel((int) substr($target, 2)),
                        $target === 'imported' => 'Importado',
                        $target === 'manual' => 'Manual',
                        $target === 'agenda' => 'Agenda de WhatsApp (número sin identificar)',
                        $contact->origin_channel_id !== null => $channelLabel((int) $contact->origin_channel_id),
                        $currentOrigin !== null => (string) ($originNames[$currentOrigin] ?? "Origen #{$currentOrigin}"),
                        default => 'Sin origen',
                    };
                    $final[$label] = ($final[$label] ?? 0) + 1;
                    if ($target !== null) {
                        $assigned[$label] = ($assigned[$label] ?? 0) + 1;
                    }
                }
            });

        $this->newLine();
        $this->info("Tenant {$tenantId} \"{$name}\": {$stats['total']} contactos.");
        arsort($assigned);
        arsort($final);
        $this->table(['Se asigna', 'Contactos'], collect($assigned)->map(fn ($n, $label) => [$label, $n])->values()->all());
        $this->table(['Origen después del backfill', 'Contactos'], collect($final)->map(fn ($n, $label) => [$label, $n])->values()->all());

        if (! $dryRun) {
            $this->apply($tenantId, $plan, $manualId);
        }

        return [
            $tenantId, $stats['total'], $stats['chat'], $stats['agenda_channel'], $stats['agenda_unknown'],
            $stats['imported'], $stats['manual'], $stats['kept'], $stats['nodata'], $chatChannelCounts,
        ];
    }

    /** @param  array<string, list<int>>  $plan */
    private function apply(int $tenantId, array $plan, ?int $manualId): void
    {
        $ids = [
            'imported' => fn () => ContactOrigin::importedIdFor($tenantId),
            'manual' => fn () => ContactOrigin::manualIdFor($tenantId),
            'agenda' => fn () => ContactOrigin::systemIdFor($tenantId, ContactOrigin::KIND_WHATSAPP_AGENDA),
        ];

        foreach ($plan as $target => $contactIds) {
            foreach (array_chunk($contactIds, 1000) as $chunk) {
                // DB::table: no mueve updated_at ("Últ. contacto"). Las guardas hacen que repetirlo no cambie nada.
                $query = DB::table('contacts')->where('tenant_id', $tenantId)->whereIn('id', $chunk)->whereNull('origin_channel_id');
                if (str_starts_with($target, 'c:')) {
                    $query->where(fn ($q) => $q->whereNull('contact_origin_id')->when($manualId !== null, fn ($q) => $q->orWhere('contact_origin_id', $manualId)))
                        ->update(['origin_channel_id' => (int) substr($target, 2), 'contact_origin_id' => null]);

                    continue;
                }

                $originId = $ids[$target]();
                $query->where(fn ($q) => $q->whereNull('contact_origin_id')->when($manualId !== null && $target === 'imported', fn ($q) => $q->orWhere('contact_origin_id', $manualId)))
                    ->update(['contact_origin_id' => $originId]);
            }
        }

        $this->info('Listo: orígenes actualizados.');
    }

    /**
     * Canal de la primera conversación de cada contacto del tenant.
     *
     * @return array<int, int>
     */
    private function firstChatChannels(int $tenantId): array
    {
        $first = [];
        DB::table('conversations')->where('tenant_id', $tenantId)->whereNotNull('contact_id')->whereNotNull('channel_id')
            ->orderBy('created_at')->orderBy('id')
            ->select(['contact_id', 'channel_id'])
            ->get()
            ->each(function ($row) use (&$first) {
                $first[(int) $row->contact_id] ??= (int) $row->channel_id;
            });

        return $first;
    }

    /**
     * Número de WhatsApp de un contacto de agenda según su fecha de alta, o
     * null si no se puede saber sin dudas.
     *
     * @return callable(string): ?int
     */
    private function agendaResolver(int $tenantId): callable
    {
        $whatsapp = DB::table('channels')
            ->leftJoin('whatsapp_configs', 'whatsapp_configs.id', '=', 'channels.whatsapp_config_id')
            ->where('channels.tenant_id', $tenantId)
            ->where('channels.type', ChannelType::WHATSAPP->value)
            ->orderBy('channels.id')
            ->get(['channels.id', 'whatsapp_configs.contact_sync_first_webhook_at as synced_at']);

        if ($whatsapp->count() === 1) {
            $only = (int) $whatsapp->first()->id;

            return fn (string $createdAt) => $only;
        }

        $synced = $whatsapp->filter(fn ($channel) => $channel->synced_at !== null)->values();
        if ($synced->count() === 1) {
            $only = (int) $synced->first()->id;

            return fn (string $createdAt) => $only;
        }

        $windows = $synced->map(fn ($channel) => [
            'id' => (int) $channel->id,
            'from' => CarbonImmutable::parse($channel->synced_at)->subMinutes(self::AGENDA_BEFORE_MINUTES),
            'to' => CarbonImmutable::parse($channel->synced_at)->addMinutes(self::AGENDA_AFTER_MINUTES),
        ]);

        return function (string $createdAt) use ($windows): ?int {
            $at = CarbonImmutable::parse($createdAt);
            $hits = $windows->filter(fn ($window) => $at->betweenIncluded($window['from'], $window['to']));

            return $hits->count() === 1 ? $hits->first()['id'] : null;
        };
    }
}

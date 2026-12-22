<?php

namespace App\Console\Commands;

use App\Models\ContactField;
use App\Support\ContactFieldRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pasa los valores de un campo propio de un tenant al campo fijo equivalente
 * (p. ej. "tipo_de_client" → "tipo_cliente"). No pisa valores que el fijo ya
 * tenga, y sin --apply sólo muestra qué haría. El campo viejo se archiva
 * (soft delete) recién con --apply; sus datos siguen en custom_data.
 *
 * Se corre a mano, tenant por tenant, cuando Luigi decide cada caso.
 */
class MergeContactFieldIntoFixed extends Command
{
    protected $signature = 'contacts:merge-field-into-fixed
        {tenant : id del tenant}
        {from : clave del campo propio}
        {to : clave del campo fijo}
        {--apply : aplicar (sin esto es una simulación)}';

    protected $description = 'Mueve los valores de un campo propio al campo fijo equivalente (simulación salvo --apply)';

    public function handle(): int
    {
        $tenantId = (int) $this->argument('tenant');
        $from = (string) $this->argument('from');
        $to = (string) $this->argument('to');
        $apply = (bool) $this->option('apply');

        if (! in_array($to, ContactFieldRegistry::fixedKeys(), true)) {
            $this->error("\"{$to}\" no es un campo fijo (".implode(', ', ContactFieldRegistry::fixedKeys()).').');

            return self::FAILURE;
        }

        $source = ContactField::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('key', $from)->first();
        $target = ContactField::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('key', $to)->first();
        if (! $source || ! $target) {
            $this->error('No existe alguno de los dos campos en ese tenant.');

            return self::FAILURE;
        }

        $base = DB::table('contacts')->where('tenant_id', $tenantId)
            ->whereRaw('custom_data ->> ? IS NOT NULL', [$from])
            ->whereRaw("CAST(custom_data ->> ? AS TEXT) <> ''", [$from]);
        $total = (clone $base)->count();
        $movable = (clone $base)->where(fn ($q) => $q->whereRaw('custom_data ->> ? IS NULL', [$to])
            ->orWhereRaw("CAST(custom_data ->> ? AS TEXT) = ''", [$to]))->count();

        $this->info("Tenant {$tenantId}: {$total} contactos con \"{$from}\"; se copian {$movable} (los demás ya tienen \"{$to}\").");
        $this->line("Tipo origen: {$source->type->value} · tipo fijo: {$target->type->value}");

        if (in_array($target->type->value, ['select', 'multi_select'], true)) {
            $values = (clone $base)->selectRaw('custom_data ->> ? AS v', [$from])->distinct()->pluck('v')->all();
            $choices = (array) ($target->options['choices'] ?? []);
            $missing = array_values(array_diff($values, $choices));
            if ($missing !== []) {
                $this->warn('Valores que no están en las opciones del fijo (se agregan): '.implode(' | ', array_slice($missing, 0, 30)));
            }
        }

        if (! $apply) {
            $this->comment('Simulación: no se cambió nada. Repetir con --apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($base, $from, $to, $source, $target) {
            if (in_array($target->type->value, ['select', 'multi_select'], true)) {
                $values = (clone $base)->selectRaw('custom_data ->> ? AS v', [$from])->distinct()->pluck('v')->all();
                $options = $target->options ?? [];
                $options['choices'] = array_values(array_unique([...(array) ($options['choices'] ?? []), ...$values]));
                $target->options = $options;
                $target->save();
            }

            (clone $base)->orderBy('id')->select(['id', 'custom_data'])->chunkById(500, function ($rows) use ($from, $to) {
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->custom_data, true) ?: [];
                    if (($data[$to] ?? null) !== null && $data[$to] !== '') {
                        continue;
                    }
                    $data[$to] = $data[$from];
                    DB::table('contacts')->where('id', $row->id)->update(['custom_data' => json_encode($data)]);
                }
            });

            $source->delete();
        });

        $this->info("Listo: \"{$from}\" quedó archivado y sus valores están en \"{$to}\".");

        return self::SUCCESS;
    }
}

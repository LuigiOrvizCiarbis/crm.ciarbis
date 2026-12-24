<?php

namespace App\Console\Commands;

use App\Enums\ContactFieldType;
use App\Models\ContactField;
use App\Support\ContactFieldRegistry;
use App\Support\FixedFieldChoices;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Pasa los valores de un campo propio de un tenant al campo fijo equivalente
 * (p. ej. "tipo_de_client" → "tipo_cliente"). Sin --apply sólo muestra qué
 * haría: el mapeo de cada valor viejo al nuevo y cuántos contactos tiene.
 *
 * - No pisa valores que el fijo ya tenga.
 * - Fijo de opciones: cada valor va a la opción que coincide sin distinguir
 *   mayúsculas (si es de fábrica y estaba desactivada, se activa); si no hay,
 *   se suma como opción del tenant, con el color que tenía en el campo viejo.
 *   Las opciones del campo viejo sin contactos también se suman, para no
 *   perder ninguna.
 * - --map="Viejo=>Nuevo" (repetible) corrige valores antes de mapear (typos).
 * - Con --apply el campo viejo se archiva (soft delete); sus datos siguen en
 *   custom_data. Volver a correrlo no cambia nada.
 *
 * Se corre a mano, tenant por tenant, cuando Luigi decide cada caso.
 */
class MergeContactFieldIntoFixed extends Command
{
    protected $signature = 'contacts:merge-field-into-fixed
        {tenant : id del tenant}
        {from : clave del campo propio}
        {to : clave del campo fijo}
        {--map=* : corrección de un valor, "Viejo=>Nuevo" (repetible)}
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

        $fixes = [];
        foreach ((array) $this->option('map') as $pair) {
            if (! str_contains((string) $pair, '=>')) {
                $this->error("--map tiene que ser \"Viejo=>Nuevo\": {$pair}");

                return self::FAILURE;
            }
            [$old, $new] = array_map('trim', explode('=>', (string) $pair, 2));
            $fixes[$old] = $new;
        }

        $target = ContactField::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('key', $to)->whereNull('deleted_at')->first();
        $source = ContactField::withoutGlobalScopes()->where('tenant_id', $tenantId)->where('key', $from)->whereNull('deleted_at')->first();
        if (! $target) {
            $this->error("El tenant {$tenantId} no tiene el campo fijo \"{$to}\".");

            return self::FAILURE;
        }
        if (! $source) {
            $archived = ContactField::withTrashed()->withoutGlobalScopes()->where('tenant_id', $tenantId)->where('key', $from)->exists();
            $archived
                ? $this->info("\"{$from}\" ya está archivado: no hay nada que hacer.")
                : $this->error("El tenant {$tenantId} no tiene el campo \"{$from}\".");

            return $archived ? self::SUCCESS : self::FAILURE;
        }

        $toChoices = in_array($target->type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true);
        $base = DB::table('contacts')->where('tenant_id', $tenantId)
            ->whereRaw('custom_data ->> ? IS NOT NULL', [$from])
            ->whereRaw("CAST(custom_data ->> ? AS TEXT) <> ''", [$from]);

        // Valor viejo → cantidad de contactos, y cuántos se copian (los que no tienen ya el fijo).
        $counts = (clone $base)
            ->selectRaw('custom_data ->> ? AS v', [$from])
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw("SUM(CASE WHEN custom_data ->> ? IS NULL OR CAST(custom_data ->> ? AS TEXT) = '' THEN 1 ELSE 0 END) AS movable", [$to, $to])
            ->groupBy('v')
            ->orderByDesc('total')
            ->get();

        $options = $target->options ?? [];
        $choices = array_values((array) ($options['choices'] ?? []));
        $disabled = array_values((array) ($options['disabled_choices'] ?? []));
        $sourceColors = (array) ($source->options['choice_colors'] ?? []);
        $added = [];
        $enabled = [];

        // Resuelve un valor viejo a la opción del fijo (o al texto, si el fijo no es de opciones).
        $resolve = function (string $value) use ($fixes, $toChoices, &$choices, &$disabled, &$added, &$enabled, &$options, $sourceColors): string {
            $fixed = trim($fixes[$value] ?? $value);
            if (! $toChoices) {
                return $fixed;
            }
            foreach ($choices as $choice) {
                if (FixedFieldChoices::key((string) $choice) === FixedFieldChoices::key($fixed)) {
                    if (in_array($choice, $disabled, true)) {
                        $disabled = array_values(array_diff($disabled, [$choice]));
                        $enabled[] = $choice;
                    }

                    return (string) $choice;
                }
            }
            $choices[] = $fixed;
            $added[] = $fixed;
            if (isset($sourceColors[$value]) && ! isset($options['choice_colors'][$fixed])) {
                $options['choice_colors'][$fixed] = $sourceColors[$value];
            }

            return $fixed;
        };

        $rows = [];
        $mapping = [];
        foreach ($counts as $row) {
            $mapping[(string) $row->v] = $resolve((string) $row->v);
            $rows[] = [$row->v, $mapping[(string) $row->v], (int) $row->total, (int) $row->movable];
        }
        // Opciones del campo viejo que ningún contacto usa: igual se conservan.
        foreach ((array) ($source->options['choices'] ?? []) as $choice) {
            if ($toChoices && ! array_key_exists((string) $choice, $mapping)) {
                $mapping[(string) $choice] = $resolve((string) $choice);
                $rows[] = [$choice, $mapping[(string) $choice], 0, 0];
            }
        }

        $this->info("Tenant {$tenantId}: \"{$from}\" ({$source->type->value}) → \"{$to}\" ({$target->type->value}).");
        $this->table(['Valor viejo', 'Valor nuevo', 'Contactos', 'Se copian'], $rows);
        $this->line('Contactos que se actualizan: '.array_sum(array_column($rows, 3)).' de '.array_sum(array_column($rows, 2)).' (los demás ya tienen "'.$to.'" y no se pisan).');
        if ($added !== []) {
            $this->line('Opciones nuevas del tenant en "'.$to.'": '.implode(' | ', array_unique($added)));
        }
        if ($enabled !== []) {
            $this->line('Opciones de fábrica que se activan: '.implode(' | ', array_unique($enabled)));
        }

        if (! $apply) {
            $this->comment('Simulación: no se cambió nada. Repetir con --apply.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($base, $from, $to, $source, $target, $toChoices, $choices, $disabled, $options, $mapping) {
            if ($toChoices) {
                $options['choices'] = array_values(array_unique($choices));
                $options['disabled_choices'] = $disabled;
                $target->options = $options;
                $target->save();
            }

            (clone $base)->orderBy('id')->select(['id', 'custom_data'])->chunkById(500, function ($rows) use ($from, $to, $mapping) {
                foreach ($rows as $row) {
                    $data = json_decode((string) $row->custom_data, true) ?: [];
                    if (($data[$to] ?? null) !== null && $data[$to] !== '') {
                        continue;
                    }
                    $old = $data[$from];
                    $data[$to] = is_array($old)
                        ? array_map(fn ($value) => $mapping[(string) $value] ?? $value, $old)
                        : ($mapping[(string) $old] ?? $old);
                    DB::table('contacts')->where('id', $row->id)->update(['custom_data' => json_encode($data)]);
                }
            });

            $source->delete();
            ContactField::clearTenantCache((int) $target->tenant_id);
        });

        $this->info("Listo: \"{$from}\" quedó archivado y sus valores están en \"{$to}\".");

        return self::SUCCESS;
    }
}

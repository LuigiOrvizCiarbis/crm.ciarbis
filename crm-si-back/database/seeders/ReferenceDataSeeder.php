<?php

namespace Database\Seeders;

use App\Enums\ContactFieldType;
use App\Models\Locality;
use App\Models\Neighborhood;
use App\Models\SuggestedContactField;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Carga los datos de referencia globales desde database/data:
 * localidades con sus barrios y los campos sugeridos por rubro.
 *
 * Idempotente: se puede correr en cada deploy. Lo que está en los archivos
 * de datos manda; lo que se sacó de ahí se borra de la tabla. No toca los
 * campos que cada tenant ya sumó a su CRM (esos son ContactField propios).
 */
class ReferenceDataSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function (): void {
            $this->seedLocalities(require database_path('data/localities.php'));
            $this->seedSuggestedFields(require database_path('data/suggested_contact_fields.php'));
        });
    }

    /**
     * @param  list<array{name: string, province?: string|null, population?: int|null, source_url?: string|null, neighborhoods?: list<string>}>  $localities
     */
    private function seedLocalities(array $localities): void
    {
        $keptSlugs = [];

        foreach (array_values($localities) as $index => $row) {
            $slug = Str::slug($row['name']);
            $keptSlugs[] = $slug;

            $locality = Locality::updateOrCreate(['slug' => $slug], [
                'name' => $row['name'],
                'province' => $row['province'] ?? null,
                'country' => $row['country'] ?? 'AR',
                'population' => $row['population'] ?? null,
                'source_url' => $row['source_url'] ?? null,
                'display_order' => $index,
            ]);

            $names = array_values(array_unique($row['neighborhoods'] ?? []));
            $now = now();

            if ($names !== []) {
                Neighborhood::upsert(
                    array_map(fn (string $name, int $i): array => [
                        'locality_id' => $locality->id,
                        'name' => $name,
                        'display_order' => $i,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $names, array_keys($names)),
                    ['locality_id', 'name'],
                    ['display_order', 'updated_at'],
                );
            }

            Neighborhood::where('locality_id', $locality->id)
                ->when($names !== [], fn ($q) => $q->whereNotIn('name', $names))
                ->delete();
        }

        Locality::whereNotIn('slug', $keptSlugs)->delete();
    }

    /**
     * @param  list<array{key: string, label: string, fields: list<array<string, mixed>>}>  $industries
     */
    private function seedSuggestedFields(array $industries): void
    {
        $keptKeys = [];

        foreach (array_values($industries) as $industryOrder => $industry) {
            foreach (array_values($industry['fields']) as $order => $field) {
                // Falla ruidoso si alguien carga un tipo que no existe.
                $type = ContactFieldType::from($field['type']);
                $keptKeys[] = $field['key'];

                SuggestedContactField::updateOrCreate(['key' => $field['key']], [
                    'industry_key' => $industry['key'],
                    'industry_label' => $industry['label'],
                    'industry_order' => $industryOrder,
                    'label' => $field['label'],
                    'type' => $type,
                    'options' => $field['options'] ?? null,
                    'description' => $field['description'] ?? null,
                    'display_order' => $order,
                ]);
            }
        }

        SuggestedContactField::whereNotIn('key', $keptKeys)->delete();
    }
}

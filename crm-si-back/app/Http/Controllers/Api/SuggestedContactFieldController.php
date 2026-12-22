<?php

namespace App\Http\Controllers\Api;

use App\Enums\ContactFieldType;
use App\Http\Controllers\Controller;
use App\Models\ContactField;
use App\Models\SuggestedContactField;
use App\Support\ContactFieldRegistry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Ajustes › Campos › Sugeridos: plantillas de campos por rubro que el owner
 * suma a su CRM con un clic. El campo creado es un ContactField común, así
 * que después se renombra, se le sacan o suman opciones, se reordena o se
 * borra como cualquier otro.
 */
class SuggestedContactFieldController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user?->can('contact_fields.view') && ! $user?->can('contact_fields.manage')) {
            abort(403);
        }

        $tenantKeys = ContactField::query()->pluck('id', 'key')->all();
        $fixedFields = ContactField::query()->where('is_system', true)->get()->keyBy('key');

        $industries = SuggestedContactField::query()
            ->orderBy('industry_order')
            ->orderBy('display_order')
            ->orderBy('id')
            ->get()
            ->groupBy('industry_key')
            ->map(fn ($fields, string $industryKey): array => [
                'key' => $industryKey,
                'label' => $fields->first()->industry_label,
                'fields' => $fields->map(fn (SuggestedContactField $s): array => [
                    'id' => $s->id,
                    'key' => $s->key,
                    'label' => $s->label,
                    'type' => $s->type->value,
                    'options' => $s->options,
                    'description' => $s->description,
                    'added_field_id' => $fixedFields->has($s->key)
                        ? ($this->missingChoices($s, $fixedFields->get($s->key)) === [] ? $fixedFields->get($s->key)->id : null)
                        : $this->addedFieldId($s->key, $tenantKeys),
                ])->values()->all(),
            ])
            ->values()
            ->all();

        return response()->json(['data' => $industries]);
    }

    public function apply(Request $request, SuggestedContactField $suggestedContactField): JsonResponse
    {
        if (! $request->user()?->can('contact_fields.manage')) {
            abort(403);
        }

        $tenantId = (int) $request->user()->tenant_id;

        // Sugerido con la clave de un campo fijo (ej. tipo_cliente): no se crea
        // otro campo, sus opciones se suman a las del fijo, sin repetir.
        $fixed = ContactField::query()->where('is_system', true)->where('key', $suggestedContactField->key)->first();
        if ($fixed !== null) {
            $missing = $this->missingChoices($suggestedContactField, $fixed);
            if ($missing !== []) {
                $fixed->options = [...($fixed->options ?? []), 'choices' => [...($fixed->options['choices'] ?? []), ...$missing]];
                $fixed->save();
                ContactField::clearTenantCache($tenantId);
            }

            return response()->json(['data' => $this->payload($fixed)]);
        }

        $tenantKeys = ContactField::query()->pluck('id', 'key')->all();

        $existingId = $this->addedFieldId($suggestedContactField->key, $tenantKeys);
        if ($existingId !== null) {
            return response()->json([
                'message' => 'Ese campo ya está en tu CRM.',
                'data' => ['id' => $existingId],
            ], 409);
        }

        $field = DB::transaction(function () use ($suggestedContactField, $tenantId): ContactField {
            $field = ContactField::create([
                'tenant_id' => $tenantId,
                'key' => $this->freeKey($suggestedContactField->key, $tenantId),
                'label' => $suggestedContactField->label,
                'type' => $suggestedContactField->type,
                'options' => $suggestedContactField->options,
                'is_required' => false,
                'is_unique' => false,
                'display_order' => (int) ContactField::query()->max('display_order') + 1,
            ]);

            ContactField::clearTenantCache($tenantId);

            return $field;
        });

        return response()->json(['data' => $this->payload($field)], 201);
    }

    /** @return array<string, mixed> */
    private function payload(ContactField $field): array
    {
        return [
            'id' => $field->id,
            'key' => $field->key,
            'label' => $field->label,
            'type' => $field->type->value,
            'options' => $field->options,
            'is_required' => $field->is_required,
            'is_unique' => $field->is_unique,
            'is_system' => (bool) $field->is_system,
            'display_order' => $field->display_order,
        ];
    }

    /**
     * Opciones del sugerido que el campo fijo todavía no tiene (sin distinguir
     * mayúsculas). Vacío si alguno de los dos no es de opciones.
     *
     * @return list<string>
     */
    private function missingChoices(SuggestedContactField $suggestion, ContactField $fixed): array
    {
        $choices = $suggestion->options['choices'] ?? null;
        if (! is_array($choices) || ! in_array($fixed->type, [ContactFieldType::Select, ContactFieldType::MultiSelect], true)) {
            return [];
        }

        $current = array_map(fn ($choice) => mb_strtolower(trim((string) $choice)), $fixed->options['choices'] ?? []);

        return array_values(array_filter(
            array_map(fn ($choice) => trim((string) $choice), $choices),
            fn (string $choice) => $choice !== '' && ! in_array(mb_strtolower($choice), $current, true),
        ));
    }

    /**
     * Un sugerido cuenta como "ya agregado" si el tenant tiene un campo activo
     * con su key, o con su key + sufijo (lo que queda si lo borró y lo volvió
     * a sumar). Se mira la key y no el nombre: el owner puede renombrarlo.
     *
     * @param  array<string, int>  $tenantKeys
     */
    private function addedFieldId(string $key, array $tenantKeys): ?int
    {
        if (isset($tenantKeys[$key])) {
            return (int) $tenantKeys[$key];
        }

        foreach ($tenantKeys as $tenantKey => $id) {
            if (preg_match('/^'.preg_quote($key, '/').'_\d+$/', (string) $tenantKey) === 1) {
                return (int) $id;
            }
        }

        return null;
    }

    /**
     * La key queda tomada también por campos borrados (soft delete): los
     * valores viejos de custom_data siguen colgando de esa key.
     */
    private function freeKey(string $base, int $tenantId): string
    {
        $reserved = ContactFieldRegistry::reservedKeys();
        $candidate = $base;
        $suffix = 1;

        while (
            in_array($candidate, $reserved, true)
            || ContactField::withTrashed()->where('tenant_id', $tenantId)->where('key', $candidate)->exists()
        ) {
            $suffix++;
            $candidate = $base.'_'.$suffix;
        }

        return $candidate;
    }
}

<?php

namespace App\Http\Controllers\Api;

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
                    'added_field_id' => $this->addedFieldId($s->key, $tenantKeys),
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

        return response()->json(['data' => [
            'id' => $field->id,
            'key' => $field->key,
            'label' => $field->label,
            'type' => $field->type->value,
            'options' => $field->options,
            'is_required' => $field->is_required,
            'is_unique' => $field->is_unique,
            'is_system' => false,
            'display_order' => $field->display_order,
        ]], 201);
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

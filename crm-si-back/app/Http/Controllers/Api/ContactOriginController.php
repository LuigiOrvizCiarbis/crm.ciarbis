<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\ContactOrigin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * Ajustes › Orígenes de contacto. Los canales se listan pero no se editan
 * (son los canales conectados); "Manual" sólo se renombra; el resto se edita,
 * se borra y se agregan nuevos (Importado y la agenda de WhatsApp, igual que Manual). Quien ve Contactos puede leer la lista (la usa
 * el filtro); editar pide contact_fields.manage.
 */
class ContactOriginController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('contacts.view_any') || $user->can('contacts.view_assigned'), 403);

        ContactOrigin::ensureDefaultsFor($user->tenant_id);

        $channels = Channel::query()
            ->orderBy('type')
            ->orderBy('id')
            ->get(['id', 'name', 'type'])
            ->map(fn (Channel $channel) => [
                'id' => $channel->id,
                'name' => $channel->name,
                'channel_type' => $channel->type instanceof \BackedEnum ? $channel->type->value : $channel->type,
            ])
            ->values();

        return response()->json([
            'data' => $this->origins(),
            'channels' => $channels,
            'can_manage' => $user->can('contact_fields.manage'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $tenantId = $request->user()->tenant_id;
        $validated = $request->validate(['name' => ['required', 'string', 'max:80', $this->uniqueName($tenantId)]]);

        $origin = ContactOrigin::create([
            'tenant_id' => $tenantId,
            'name' => trim($validated['name']),
            'kind' => ContactOrigin::KIND_CUSTOM,
            'position' => (int) ContactOrigin::query()->max('position') + 1,
        ]);

        return response()->json(['data' => $this->serialize($origin)], 201);
    }

    public function update(Request $request, ContactOrigin $contactOrigin): JsonResponse
    {
        $this->authorizeManage($request);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80', $this->uniqueName($contactOrigin->tenant_id, $contactOrigin->id)],
        ]);

        $contactOrigin->update(['name' => trim($validated['name'])]);

        return response()->json(['data' => $this->serialize($contactOrigin)]);
    }

    public function destroy(Request $request, ContactOrigin $contactOrigin): JsonResponse
    {
        $this->authorizeManage($request);
        abort_if($contactOrigin->isSystem(), 422, "El origen \"{$contactOrigin->name}\" es del sistema: no se puede borrar; sí se puede renombrar.");

        DB::transaction(function () use ($contactOrigin) {
            // Sus contactos pasan a Manual en vez de quedar sin origen.
            $manualId = ContactOrigin::manualIdFor($contactOrigin->tenant_id);
            DB::table('contacts')->where('contact_origin_id', $contactOrigin->id)->update(['contact_origin_id' => $manualId]);
            $contactOrigin->delete();
        });

        return response()->json(['message' => 'Origen eliminado.']);
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->can('contact_fields.manage'), 403);
    }

    private function uniqueName(int $tenantId, ?int $ignoreId = null): Unique
    {
        $rule = Rule::unique('contact_origins', 'name')->where('tenant_id', $tenantId);

        return $ignoreId !== null ? $rule->ignore($ignoreId) : $rule;
    }

    /** @return list<array<string, mixed>> */
    private function origins(): array
    {
        return ContactOrigin::query()
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->map(fn (ContactOrigin $origin) => $this->serialize($origin))
            ->all();
    }

    /** @return array<string, mixed> */
    private function serialize(ContactOrigin $origin): array
    {
        return [
            'id' => $origin->id,
            'name' => $origin->name,
            'kind' => $origin->kind,
            'position' => $origin->position,
        ];
    }
}

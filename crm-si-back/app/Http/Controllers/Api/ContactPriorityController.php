<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contact;
use App\Models\ContactPriority;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Prioridades del cliente (por tenant), el X de "Demorados" y la prioridad
 * de cada contacto. Gestionar prioridades y el X usa el mismo permiso que
 * las etiquetas (tags.manage); ponerle prioridad a un contacto es editarlo.
 */
class ContactPriorityController extends Controller
{
    private const COLOR_RULE = ['string', 'regex:/^#[0-9a-fA-F]{6}$/'];

    public function index(Request $request): JsonResponse
    {
        $tenant = $request->user()->tenant;
        ContactPriority::ensureDefaultsFor($tenant->id);

        return response()->json([
            'data' => ContactPriority::query()->ordered()->get(),
            'meta' => ['delay_minutes' => $tenant->chatDelayMinutes()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeManage($request);
        $tenantId = $request->user()->tenant_id;
        ContactPriority::ensureDefaultsFor($tenantId);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:40'],
            'color' => ['sometimes', ...self::COLOR_RULE],
            'goes_to_priority' => ['sometimes', 'boolean'],
        ]);
        $name = $this->uniqueName($validated['name']);

        $priority = ContactPriority::create([
            'tenant_id' => $tenantId,
            'system_key' => null,
            'name' => $name,
            'color' => $validated['color'] ?? '#64748b',
            'sort_order' => ((int) ContactPriority::query()->max('sort_order')) + 10,
            // Las nuevas van a Prioritarios salvo que se diga lo contrario.
            'goes_to_priority' => $validated['goes_to_priority'] ?? true,
        ]);

        return response()->json(['data' => $priority->refresh()], 201);
    }

    public function update(Request $request, ContactPriority $contactPriority): JsonResponse
    {
        $this->authorizeManage($request);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:40'],
            'color' => ['sometimes', ...self::COLOR_RULE],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:65000'],
            'goes_to_priority' => ['sometimes', 'boolean'],
        ]);

        if ($contactPriority->is_system) {
            if (array_key_exists('name', $validated) && trim($validated['name']) !== $contactPriority->name) {
                throw ValidationException::withMessages(['name' => 'Las prioridades del sistema no se pueden renombrar.']);
            }
            if (array_key_exists('goes_to_priority', $validated) && (bool) $validated['goes_to_priority'] !== $contactPriority->goes_to_priority) {
                throw ValidationException::withMessages(['goes_to_priority' => 'Las prioridades del sistema no cambian si van a Prioritarios.']);
            }
            unset($validated['name'], $validated['goes_to_priority']);
        } elseif (array_key_exists('name', $validated)) {
            $validated['name'] = $this->uniqueName($validated['name'], $contactPriority);
        }

        $contactPriority->update($validated);

        return response()->json(['data' => $contactPriority->refresh()]);
    }

    public function destroy(Request $request, ContactPriority $contactPriority): JsonResponse
    {
        $this->authorizeManage($request);

        if ($contactPriority->is_system) {
            return response()->json(['message' => 'Las prioridades del sistema no se pueden borrar.'], 422);
        }

        // contacts.priority_id es nullOnDelete: sus contactos quedan sin prioridad (= baja).
        // Sin scopes de sucursal: todos los contactos del tenant, no sólo los que ve este usuario.
        Contact::withoutGlobalScopes()
            ->where('tenant_id', $contactPriority->tenant_id)
            ->where('priority_id', $contactPriority->id)
            ->update(['priority_id' => null]);
        $contactPriority->delete();

        return response()->json(null, 204);
    }

    public function updateDelay(Request $request): JsonResponse
    {
        $this->authorizeManage($request);

        $validated = $request->validate([
            'delay_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
        ]);

        $tenant = $request->user()->tenant;
        $tenant->update(['chat_delay_minutes' => $validated['delay_minutes']]);

        return response()->json(['data' => ['delay_minutes' => $tenant->chatDelayMinutes()]]);
    }

    public function setContactPriority(Request $request, Contact $contact): JsonResponse
    {
        $this->authorize('update', $contact);

        $validated = $request->validate([
            'priority_id' => [
                'present',
                'nullable',
                'integer',
                Rule::exists('contact_priorities', 'id')->where('tenant_id', $request->user()->tenant_id),
            ],
        ]);

        $contact->forceFill(['priority_id' => $validated['priority_id']])->save();
        $contact->load('priority');

        return response()->json(['data' => [
            'contact_id' => $contact->id,
            'priority_id' => $contact->priority_id,
            'priority' => $contact->priority,
        ]]);
    }

    private function authorizeManage(Request $request): void
    {
        abort_unless($request->user()?->can('tags.manage'), 403, 'No tenés permiso para gestionar prioridades.');
    }

    private function uniqueName(string $name, ?ContactPriority $ignore = null): string
    {
        $name = trim($name);
        if ($name === '') {
            throw ValidationException::withMessages(['name' => 'El nombre no puede estar vacío.']);
        }

        $taken = ContactPriority::query()
            ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->id))
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages(['name' => 'Ya existe una prioridad con ese nombre.']);
        }

        return $name;
    }
}

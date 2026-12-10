<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiConfig;
use App\Models\Channel;
use App\Services\Channels\ChannelDisconnector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ChannelController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Channel::class);

        $user = $request->user();

        $channels = Channel::query()
            ->with('whatsappConfig', 'instagramConfig', 'facebookConfig', 'mailConfig', 'user', 'users')
            ->withCount(['conversations as conversations_count' => fn (Builder $query) => $query->visibleTo($user)])
            ->visibleTo($user)
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $channels, 'meta' => ['ai_status' => $this->aiStatus($user->tenant_id)]]);
    }

    /**
     * Estado de la IA del tenant para los switches de IA de los canales:
     * `unconfigured` (sin config o sin API key propia, se ocultan), `paused`
     * (apagada en Configuración, se deshabilitan) o `active`. Viaja con los
     * canales porque /api/ai-config exige permisos de IA que un empleado no tiene.
     */
    private function aiStatus(int $tenantId): string
    {
        $config = AiConfig::withoutGlobalScopes()->where('tenant_id', $tenantId)->first();
        if (! $config?->getDecryptedApiKey()) {
            return 'unconfigured';
        }

        return $config->enabled ? 'active' : 'paused';
    }

    public function users(Request $request, $id)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('view', $channel);

        $channel->load('users:id,name,email');

        return response()->json([
            'data' => $channel->users,
            'owner' => $channel->user,
        ]);
    }

    public function addUser(Request $request, $id)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('manageUsers', $channel);

        $request->validate([
            'user_id' => 'required|exists:users,id',
        ]);

        $channel->users()->syncWithoutDetaching([$request->user_id]);

        return response()->json([
            'message' => 'Usuario agregado al canal',
            'users' => $channel->users()->get(['id', 'name', 'email']),
        ]);
    }

    public function removeUser(Request $request, $id, $userId)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('manageUsers', $channel);

        if ($channel->user_id == $userId) {
            return response()->json([
                'message' => 'No se puede remover al dueño principal del canal',
            ], 422);
        }

        $channel->users()->detach($userId);

        return response()->json([
            'message' => 'Usuario removido del canal',
            'users' => $channel->users()->get(['id', 'name', 'email']),
        ]);
    }

    public function update(Request $request, $id)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('update', $channel);

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'handoff_responsible_user_id' => ['sometimes', 'nullable', 'integer'],
            'handoff_whatsapp_alert_enabled' => ['sometimes', 'boolean'],
            'ai_enabled' => ['sometimes', 'boolean'],
        ]);

        // El responsable de derivaciones tiene que poder atender el canal: su
        // dueño o alguien asignado a él.
        $responsibleId = $validated['handoff_responsible_user_id'] ?? null;
        if ($responsibleId !== null) {
            $isChannelUser = (int) $channel->user_id === (int) $responsibleId
                || $channel->users()->whereKey($responsibleId)->exists();
            if (! $isChannelUser) {
                return response()->json([
                    'message' => 'El responsable debe pertenecer al canal.',
                    'errors' => ['handoff_responsible_user_id' => ['El responsable debe pertenecer al canal.']],
                ], 422);
            }
        }
        $channel->update($validated);

        return response()->json(['data' => $channel->refresh()]);
    }

    public function assignBranch(Request $request, $id)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('update', $channel);

        $tenantId = $request->user()->tenant_id;

        if (! $request->user()->can('branches.manage')) {
            abort(403, 'No tienes permiso para asignar sucursales.');
        }

        $validated = $request->validate([
            'branch_id' => [
                'nullable',
                'integer',
                Rule::exists('branches', 'id')->where(fn ($q) => $q->where('tenant_id', $tenantId)),
            ],
        ]);

        $channel->update(['branch_id' => $validated['branch_id'] ?? null]);

        return response()->json(['data' => $channel->refresh()]);
    }

    public function syncUsers(Request $request, $id)
    {
        $channel = Channel::findOrFail($id);
        $this->authorize('manageUsers', $channel);

        $request->validate([
            'user_ids' => 'required|array',
            'user_ids.*' => 'exists:users,id',
        ]);

        $channel->users()->sync($request->user_ids);

        return response()->json([
            'message' => 'Usuarios sincronizados',
            'users' => $channel->users()->get(['id', 'name', 'email']),
        ]);
    }

    /**
     * Desconexión "blanda": revoca la suscripción de webhooks en Meta
     * (best-effort) y purga las credenciales, pero conserva conversaciones,
     * mensajes y difusiones. El canal se puede reconectar por el wizard.
     */
    public function disconnect(Request $request, ChannelDisconnector $disconnector, $id)
    {
        $channel = Channel::query()
            ->with(['whatsappConfig', 'instagramConfig', 'facebookConfig', 'mailConfig'])
            ->findOrFail($id);

        $this->authorize('disconnect', $channel);

        if ($channel->isDisconnected()) {
            return response()->json([
                'message' => 'El canal ya estaba desconectado.',
                'data' => $channel,
                'warnings' => [],
            ]);
        }

        $result = $disconnector->disconnect($channel, $request->user());

        return response()->json([
            'message' => 'Canal desconectado.',
            'data' => $channel->refresh(),
            'warnings' => $result->warnings,
        ]);
    }
}
